<?php

declare(strict_types=1);

// Bounded loopback 127.0.0.1 HTTP responder with deterministic 50ms delay.
// Usage: php loopback_responder.php <vendor_autoload_path> [delay_ms=50]

$autoload = $argv[1] ?? __DIR__ . '/../../vendor/autoload.php';
$delaySeconds = ((int) ($argv[2] ?? 50)) / 1000.0;
require $autoload;

use React\EventLoop\StreamSelectLoop;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;

$loop = new StreamSelectLoop();
$socket = new SocketServer('127.0.0.1:0', [], $loop);
$address = $socket->getAddress();
$port = (int) parse_url((string) $address, PHP_URL_PORT);

$payload = '[{"ss13":"benchckey","discord":"123456"}]';
$response = "HTTP/1.1 200 OK\r\n"
    . "Content-Type: application/json\r\n"
    . "Content-Length: " . strlen($payload) . "\r\n"
    . "Connection: close\r\n"
    . "\r\n"
    . $payload;

$socket->on('connection', static function (ConnectionInterface $conn) use ($loop, $delaySeconds, $response): void {
    $buffer = '';
    $responded = false;
    $conn->on('data', static function (string $chunk) use ($conn, $loop, $delaySeconds, $response, &$buffer, &$responded): void {
        if ($responded) {
            return;
        }
        $buffer .= $chunk;
        if (str_contains($buffer, "\r\n\r\n")) {
            $responded = true;
            $loop->addTimer($delaySeconds, static function () use ($conn, $response): void {
                if ($conn->isWritable()) {
                    $conn->end($response);
                }
            });
        }
    });
});

// Safety timeout so orphan responder never lingers beyond 15 seconds
$loop->addTimer(15.0, static function () use ($loop, $socket): void {
    $socket->close();
    $loop->stop();
});

// Close cleanly if parent closes stdin
stream_set_blocking(STDIN, false);
$loop->addReadStream(STDIN, static function ($stream) use ($loop, $socket): void {
    $data = fread($stream, 1024);
    if ($data === false || ($data === '' && feof($stream))) {
        $loop->removeReadStream($stream);
        $socket->close();
        $loop->stop();
    }
});

fwrite(STDOUT, "PORT:{$port}\n");
fflush(STDOUT);

$loop->run();
