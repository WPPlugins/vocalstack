<?php

declare(strict_types=1);

namespace VocalStack\WP\Vendor\VocalStack\Http;

final class CurlHttpClient implements HttpClient
{
    public function __construct(private readonly float $timeout = 300.0)
    {
        if (!extension_loaded('curl')) {
            throw new \RuntimeException(
                'VocalStack: the default HTTP client needs ext-curl; install it, or pass your own '
                . 'VocalStack\Http\HttpClient as new VocalStack(httpClient: ...)'
            );
        }
    }

    public function send(string $method, string $url, array $headers, string|MultipartBody|null $body): HttpResponse
    {
        $ch = curl_init();
        $responseHeaders = [];
        $opts = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_TIMEOUT_MS => (int) round($this->timeout * 1000),
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $len = strlen($line);
                if (preg_match('#^HTTP/\S+\s+\d+#', $line)) {
                    $responseHeaders = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($name))][] = trim($value);
                }
                return $len;
            },
        ];
        if ($method === 'HEAD') {
            $opts[CURLOPT_NOBODY] = true;
        }
        $headers['expect'] = '';
        if ($body instanceof MultipartBody) {
            $length = $body->length();
            if ($length !== null) {
                $opts[CURLOPT_INFILESIZE] = $length;
            }
            $chunks = $body->chunks();
            $buffer = '';
            $started = false;
            $opts[CURLOPT_UPLOAD] = true;
            $opts[CURLOPT_READFUNCTION] = static function ($ch, $fd, int $want) use ($chunks, &$buffer, &$started): string {
                while (strlen($buffer) < $want) {
                    if ($started) {
                        $chunks->next();
                    }
                    $started = true;
                    if (!$chunks->valid()) {
                        break;
                    }
                    $buffer .= $chunks->current();
                }
                $out = substr($buffer, 0, $want);
                $buffer = (string) substr($buffer, $want);
                return $out;
            };
        } elseif ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $value === '' ? "{$name}:" : "{$name}: {$value}";
        }
        $opts[CURLOPT_HTTPHEADER] = $lines;
        curl_setopt_array($ch, $opts);
        $content = curl_exec($ch);
        if ($content === false) {
            $error = curl_error($ch);
            $errno = curl_errno($ch);
            $bare = strtok($url, '?#');
            throw new ConnectionException("{$method} {$bare}: {$error}", $errno);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return new HttpResponse($status, $responseHeaders, is_string($content) ? $content : '');
    }
}
