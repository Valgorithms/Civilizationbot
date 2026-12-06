<?php
declare(strict_types=1);

// Shared doubles for the discordbot bridge tests: a loopback socket that
// answers each framed world/Topic request with the reply the test chose for
// that port. No network, game server or Discord.

use Evenement\EventEmitter;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\ConnectorInterface;
use React\Stream\WritableStreamInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

function check(bool $ok, string $label): void { if (! $ok) { throw new RuntimeException("FAIL $label"); } }
function text(object $reply): string { return json_encode(json_decode(json_encode($reply->toMessage()), true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
function settle(PromiseInterface $promise): mixed
{
    $done = false; $out = null; $error = null;
    $promise->then(function ($v) use (&$out, &$done) { $out = $v; $done = true; }, function ($e) use (&$error, &$done) { $error = $e; $done = true; });
    if (! $done) { Loop::run(); }
    if ($error) { throw $error; }
    if (! $done) { throw new LogicException('promise is still pending'); }
    return $out;
}
function rejected(PromiseInterface $promise): ?Throwable
{
    try { settle($promise); } catch (Throwable $e) { return $e; }
    return null;
}
function packet(string $text): string { $body = "\x06".$text."\x00"; return "\x00\x83".pack('n', strlen($body)).$body; }

/** A loopback socket double: answers each request with the reply the test chose for that port. */
final class FakeConnection extends EventEmitter implements ConnectionInterface
{
    public function __construct(private Closure $answer) {}
    public function write($data): bool { $reply = ($this->answer)($data); if ($reply === null) { return true; } // a land that never answers
        Loop::futureTick(function () use ($reply) { foreach (str_split($reply, 7) as $chunk) { $this->emit('data', [$chunk]); } }); return true; }
    public function close(): void {}
    public function end($data = null): void {}
    public function isReadable(): bool { return true; }
    public function isWritable(): bool { return true; }
    public function pause(): void {}
    public function resume(): void {}
    public function pipe(WritableStreamInterface $dest, array $options = []) { return $dest; }
    public function getRemoteAddress(): ?string { return null; }
    public function getLocalAddress(): ?string { return null; }
}
final class FakeConnector implements ConnectorInterface
{
    public array $requests = [];
    /** @var array<int, Closure(array): string> port => reply for the decoded query */
    public array $ports = [];
    public function connect($uri): PromiseInterface
    {
        if (! preg_match('#^tcp://127\.0\.0\.1:(\d+)$#', $uri, $m) || ! isset($this->ports[(int) $m[1]])) {
            return reject(new RuntimeException('refused'));
        }
        $port = (int) $m[1];
        return resolve(new FakeConnection(function (string $data) use ($port) {
            check(str_starts_with($data, "\x00\x83") && unpack('n', substr($data, 2, 2))[1] === strlen($data) - 4 && str_ends_with($data, "\x00"), 'request is a framed world/Topic packet');
            parse_str(substr($data, 10, -1), $query);
            $query['args'] = json_decode($query['args'] ?? 'null', true);
            $this->requests[] = ['port' => $port] + $query;
            $reply = ($this->ports[$port])($query);
            return $reply === null ? null : packet($reply);
        }));
    }
}

