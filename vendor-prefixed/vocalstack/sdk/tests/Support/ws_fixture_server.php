<?php

declare(strict_types=1);

$scenario = json_decode((string) file_get_contents($argv[1]), true);
$server = isset($scenario['tls'])
    ? stream_socket_server('ssl://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $scenario['tls']]]))
    : stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen: {$errstr}\n");
    exit(1);
}
$name = stream_socket_get_name($server, false);
echo 'LISTENING ' . substr($name, strrpos($name, ':') + 1) . "\n";
fflush(STDOUT);

function send_text($conn, string $text): void
{
    $len = strlen($text);
    if ($len < 126) {
        $h = chr(0x81) . chr($len);
    } elseif ($len < 65536) {
        $h = chr(0x81) . chr(126) . pack('n', $len);
    } else {
        $h = chr(0x81) . chr(127) . pack('J', $len);
    }
    fwrite($conn, $h . $text);
}

function read_frames($conn, string &$buf, bool &$eofSeen, array &$received, float $timeout): bool
{
    $r = [$conn];
    $w = $e = null;
    $sec = (int) floor($timeout);
    if (@stream_select($r, $w, $e, $sec, (int) (($timeout - $sec) * 1e6)) < 1) {
        return true;
    }
    $chunk = fread($conn, 65536);
    if ($chunk === '' || $chunk === false) {
        return false;
    }
    $buf .= $chunk;
    while (strlen($buf) >= 2) {
        $op = ord($buf[0]) & 0x0f;
        $masked = (ord($buf[1]) & 0x80) !== 0;
        $len = ord($buf[1]) & 0x7f;
        $off = 2;
        if ($len === 126) {
            if (strlen($buf) < 4) {
                return true;
            }
            $len = unpack('n', substr($buf, 2, 2))[1];
            $off = 4;
        } elseif ($len === 127) {
            if (strlen($buf) < 10) {
                return true;
            }
            $len = unpack('J', substr($buf, 2, 8))[1];
            $off = 10;
        }
        $mask = '';
        if ($masked) {
            $mask = substr($buf, $off, 4);
            $off += 4;
        }
        if (strlen($buf) < $off + $len) {
            return true;
        }
        $payload = substr($buf, $off, $len);
        if ($masked) {
            for ($i = 0; $i < $len; $i++) {
                $payload[$i] = $payload[$i] ^ $mask[$i % 4];
            }
        }
        $buf = substr($buf, $off + $len);
        $frame = ['op' => $op, 'payload' => $op === 1 ? $payload : strlen($payload), 'conn' => $GLOBALS['ci'] ?? 0];
        if (!empty($GLOBALS['scenario']['detail'])) {
            $frame['late'] = !empty($GLOBALS['late']);
            $frame['at'] = $GLOBALS['bin'] ?? 0;
            if ($op === 2) {
                $frame['data'] = base64_encode($payload);
            }
        }
        if ($op === 2) {
            $GLOBALS['bin'] = ($GLOBALS['bin'] ?? 0) + strlen($payload);
        }
        $received[] = $frame;
        if ($op === 8) {
            return false;
        }
        if ($op === 1 && (json_decode($payload, true)['type'] ?? null) === 'eof') {
            $eofSeen = true;
        }
    }
    return true;
}

function tick($conn, array $scn): void
{
    if (!isset($scn['beatMs'])) {
        return;
    }
    $now = microtime(true);
    $GLOBALS['beatAt'] ??= $now + $scn['beatMs'] / 1000;
    if ($now >= $GLOBALS['beatAt']) {
        $GLOBALS['beatAt'] = $now + $scn['beatMs'] / 1000;
        send_text($conn, '{"type":"session.heartbeat"}');
    }
}

function shown(string $path): string
{
    if (!empty($GLOBALS['scenario']['fullPath'])) {
        return $path;
    }
    return str_replace(['&heartbeat=1', '?heartbeat=1&', '?heartbeat=1'], ['', '?', ''], $path);
}

$received = [];
$held = [];
foreach ($scenario['connections'] ?? [$scenario] as $ci => $scn) {
$closeCode = null;
$closeReason = '';
$bin = 0;
$late = false;
$beatAt = null;
$conn = @stream_socket_accept($server, 30);
if ($conn === false) {
    exit(0);
}
$head = '';
while (!str_contains($head, "\r\n\r\n")) {
    $chunk = fread($conn, 4096);
    if ($chunk === '' || $chunk === false) {
        exit(0);
    }
    $head .= $chunk;
}
$headers = [];
foreach (array_slice(explode("\r\n", substr($head, 0, strpos($head, "\r\n\r\n"))), 1) as $line) {
    if (str_contains($line, ':')) {
        [$k, $v] = explode(':', $line, 2);
        $headers[strtolower(trim($k))] = trim($v);
    }
}
file_put_contents($argv[1] . '.request', json_encode(['head' => $head, 'headers' => $headers]));
if (!empty($scenario['detail'])) {
    $received[] = ['op' => 0, 'payload' => shown(explode(' ', $head)[1] ?? ''), 'conn' => $ci, 'late' => false, 'at' => 0, 't' => microtime(true)];
}

if (isset($scn['rejectUpgrade'])) {
    $status = $scn['rejectUpgrade']['status'];
    $body = array_key_exists('body', $scn['rejectUpgrade'])
        ? (is_string($scn['rejectUpgrade']['body']) ? $scn['rejectUpgrade']['body'] : json_encode($scn['rejectUpgrade']['body']))
        : '';
    $extra = '';
    foreach ($scn['rejectUpgrade']['headers'] ?? [] as $k => $v) {
        $extra .= "{$k}: {$v}\r\n";
    }
    fwrite($conn, "HTTP/1.1 {$status} Rejected\r\n{$extra}content-type: application/json\r\ncontent-length: " . strlen($body) . "\r\nconnection: close\r\n\r\n{$body}");
    fclose($conn);
    if (isset($scenario['connections'])) {
        continue;
    }
    exit(0);
}
if (!empty($scn['cutUpgrade'])) {
    fclose($conn);
    file_put_contents($argv[1] . '.received', json_encode($received));
    if (isset($scenario['connections'])) {
        continue;
    }
    exit(0);
}
if (!empty($scn['hang'])) {
    sleep((int) $scn['hang']);
    exit(0);
}

$accept = base64_encode(sha1($headers['sec-websocket-key'] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
fwrite($conn, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n");

$buf = '';
$eofSeen = false;
$open = true;
foreach ($scn['frames'] ?? [] as $entry) {
    if (!empty($entry['$waitEof'])) {
        $until = microtime(true) + 20;
        while ($open && !$eofSeen && microtime(true) < $until) {
            tick($conn, $scn);
            $open = read_frames($conn, $buf, $eofSeen, $received, 0.05);
        }
        continue;
    }
    if (isset($entry['$waitBytes'])) {
        $until = microtime(true) + 20;
        while ($open && $bin < $entry['$waitBytes'] && microtime(true) < $until) {
            tick($conn, $scn);
            $open = read_frames($conn, $buf, $eofSeen, $received, 0.05);
        }
        continue;
    }
    if (!empty($entry['$freeze'])) {
        $held[] = $conn;
        continue 2;
    }
    if (isset($entry['$idleMs'])) {
        $until = microtime(true) + $entry['$idleMs'] / 1000;
        while (microtime(true) < $until) {
            tick($conn, $scn);
            usleep(20_000);
        }
        continue;
    }
    if (!empty($entry['$late'])) {
        $late = true;
        continue;
    }
    if (!empty($entry['$close'])) {
        $closeCode = is_int($entry['$close']) ? $entry['$close'] : null;
        $closeReason = (string) ($entry['reason'] ?? '');
        break;
    }
    if (!empty($entry['$drop'])) {
        fclose($conn);
        continue 2;
    }
    if (isset($entry['$raw'])) {
        fwrite($conn, base64_decode($entry['$raw']));
        continue;
    }
    if (isset($entry['$split'])) {
        $text = json_encode($entry['$split']);
        $whole = chr(0x81) . chr(strlen($text)) . $text;
        fwrite($conn, substr($whole, 0, $entry['head']));
        $until = microtime(true) + $entry['ms'] / 1000;
        while ($open && microtime(true) < $until) {
            $open = read_frames($conn, $buf, $eofSeen, $received, max(0.0, $until - microtime(true)));
        }
        fwrite($conn, substr($whole, $entry['head']));
        continue;
    }
    if (isset($entry['$delayMs'])) {
        $until = microtime(true) + $entry['$delayMs'] / 1000;
        while ($open && microtime(true) < $until) {
            tick($conn, $scn);
            $open = read_frames($conn, $buf, $eofSeen, $received, min(isset($scn['beatMs']) ? 0.05 : INF, max(0.0, $until - microtime(true))));
        }
        continue;
    }
    send_text($conn, json_encode($entry));
}
@fwrite($conn, $closeCode === null ? chr(0x88) . chr(0) : chr(0x88) . chr(2 + strlen($closeReason)) . pack('n', $closeCode) . $closeReason);
$late = true;
if (!empty($scn['hold'])) {
    $held[] = $conn;
    continue;
}
$until = microtime(true) + 1;
while ($open && microtime(true) < $until) {
    $open = read_frames($conn, $buf, $eofSeen, $received, 0.05);
}
fclose($conn);
}
file_put_contents($argv[1] . '.received', json_encode($received));
if ($held !== []) {
    usleep((int) (1e6 * ($scenario['lingerS'] ?? 0)));
}
