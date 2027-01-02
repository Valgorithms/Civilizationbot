<?php

declare(strict_types=1);

namespace Civ13\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;

final class SingleHttpServerListenTest extends TestCase
{
    public function testBotBootstrapDoesNotDuplicateHttpServerListen(): void
    {
        $root = dirname(__DIR__, 3);
        $botSource = file_get_contents($root . '/bot.php');
        $managerSource = file_get_contents($root . '/src/Civ13/HttpServiceManager.php');

        self::assertIsString($botSource);
        self::assertIsString($managerSource);
        self::assertSame(
            0,
            preg_match_all('/\$webapi->listen\s*\(/', $botSource),
            'bot.php must not call $webapi->listen($socket) directly because HttpServiceManager attaches it once on Discord init.'
        );
        self::assertSame(
            1,
            preg_match_all('/\$this->webapi->listen\s*\(\s*\$this->socket\s*\)/', $managerSource),
            'HttpServiceManager must attach $this->webapi->listen($this->socket) exactly once.'
        );
    }
}
