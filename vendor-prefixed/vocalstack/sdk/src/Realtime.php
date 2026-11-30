<?php

declare(strict_types=1);

namespace VocalStack\WP\Vendor\VocalStack;

use VocalStack\WP\Vendor\VocalStack\Http\Transport;
use VocalStack\WP\Vendor\VocalStack\Resources\Group;

final class Realtime extends Group
{
    public function __construct(Transport $t, private readonly float $readyDeadline)
    {
        parent::__construct($t);
    }

    public function createSession(array $options = [], ?string $idempotencyKey = null): array
    {
        return $this->t->json('POST', '/v1/realtime/sessions', json: self::body($options), idempotencyKey: $idempotencyKey);
    }

    public function connect(
        array $options = [],
        ?float $readyDeadline = null,
        ?callable $onFrame = null,
        float $resendBufferS = RealtimeSession::RESEND_BUFFER_S,
        ?int $resendBufferBytes = null,
        ?callable $onAudioLost = null,
        bool $refile = false,
        bool $heartbeat = true,
    ): RealtimeSession {
        Http\WebSocket::requireLibrary();
        $opus = ($options['audio']['encoding'] ?? null) === 'opus';
        try {
            $created = $this->createSession($options);
        } catch (VocalStackException $e) {
            if (!$opus || $e->errorCode !== 'invalid_options') {
                throw $e;
            }
            unset($options['audio']);
            $opus = false;
            $created = $this->createSession($options);
        }
        return RealtimeSession::connect(
            (string) $created['sessionId'],
            (string) $created['streamUrl'],
            readyDeadline: $readyDeadline ?: $this->readyDeadline,
            onFrame: $onFrame,
            resendBufferBytes: $resendBufferBytes ?? RealtimeSession::resendBytes($options, $resendBufferS),
            bytesPerSecond: RealtimeSession::bytesPerSecond($options),
            onAudioLost: $onAudioLost,
            inputKind: is_string($options['input']['kind'] ?? null) ? $options['input']['kind'] : null,
            refile: $refile,
            heartbeat: $heartbeat,
            opus: $opus,
        );
    }

    public function takesOpus(): bool
    {
        try {
            return in_array('opus', $this->capabilities()['audio']['codecs'] ?? [], true);
        } catch (VocalStackException) {
            return false;
        }
    }

    public function capabilities(): array
    {
        return $this->t->json('GET', '/v1/realtime/capabilities');
    }

    public function warm(string $clientKind, bool $canStart, ?string $spokenLanguage = null): void
    {
        $body = ['clientKind' => $clientKind, 'canStart' => $canStart];
        if ($spokenLanguage !== null) {
            $body['spokenLanguage'] = $spokenLanguage;
        }
        $this->t->json('POST', '/v1/realtime/warm', json: $body);
    }

    public function transcribeFile(
        mixed $source,
        array $options = [],
        ?callable $onProgress = null,
        ?callable $onCommit = null,
        ?float $readyDeadline = null,
    ): RealtimeTranscript {
        $source = Upload::from($source);
        $session = $this->connect(['input' => ['kind' => 'file']] + $options, $readyDeadline, refile: $source->stamp() !== null);
        try {
            $session->sendFile($source);
            return self::collect($session, $onProgress, $onCommit);
        } finally {
            $session->close();
        }
    }

    public function transcribeUrl(
        string $url,
        array $options = [],
        ?callable $onProgress = null,
        ?callable $onCommit = null,
        ?float $readyDeadline = null,
    ): RealtimeTranscript {
        $session = $this->connect(['input' => ['kind' => 'url', 'url' => $url]] + $options, $readyDeadline, refile: true);
        try {
            return self::collect($session, $onProgress, $onCommit);
        } finally {
            $session->close();
        }
    }

    private static function collect(RealtimeSession $session, ?callable $onProgress, ?callable $onCommit): RealtimeTranscript
    {
        $segments = [];
        $run = 0;
        $reruns = \Closure::bind(fn (): int => $this->reruns, $session, RealtimeSession::class);
        foreach ($session->events() as $event) {
            if ($reruns() !== $run) {
                $run = $reruns();
                $segments = [];
            }
            if ($event['type'] === 'transcript.committed') {
                $at = count($segments);
                foreach ($segments as $i => $held) {
                    if (isset($held['seq'], $event['segment']['seq']) && $held['seq'] === $event['segment']['seq']) {
                        $at = $i;
                        break;
                    }
                }
                $segments[$at] = $event['segment'];
                if ($onCommit !== null) {
                    $onCommit($event['segment']);
                }
            } elseif ($event['type'] === 'transcript.progress' && $onProgress !== null) {
                $onProgress($event);
            }
        }
        return new RealtimeTranscript($segments, $session->doneReason, $session->stats);
    }
}
