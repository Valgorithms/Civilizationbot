<?php

declare(strict_types=1);

namespace Civ13\Tests\Unit\Config;

use Civ13\Config\BadwordsConfig;
use Civ13\Config\BotConfigBuilder;
use Civ13\Core\Civ13Config;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use React\EventLoop\StreamSelectLoop;
use React\Http\Browser;
use React\Socket\Connector;

final class BotConfigBuilderTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/civ13-config-test-' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function testBadwordsConfigDefaultsIncludeExpectedCategoriesAndScripts(): void
    {
        $defaults = BadwordsConfig::defaults();
        self::assertNotEmpty($defaults);

        $categories = [];
        $methods = [];
        foreach ($defaults as $rule) {
            self::assertArrayHasKey('word', $rule);
            self::assertArrayHasKey('duration', $rule);
            self::assertArrayHasKey('reason', $rule);
            self::assertArrayHasKey('category', $rule);
            self::assertArrayHasKey('method', $rule);
            self::assertArrayHasKey('warnings', $rule);
            $categories[$rule['category']] = true;
            $methods[$rule['method']] = true;
        }

        self::assertArrayHasKey('racism/discrimination', $categories);
        self::assertArrayHasKey('toxic', $categories);
        self::assertArrayHasKey('erp', $categories);
        self::assertArrayHasKey('advertisement', $categories);
        self::assertArrayHasKey('language', $categories);
        self::assertArrayHasKey('russian', $methods);
        self::assertArrayHasKey('chinese', $methods);
        self::assertArrayHasKey('korean', $methods);
    }

    public function testBaseOptionsDefaultsAndValidationWithCiv13Config(): void
    {
        $customBadwords = [['word' => 'testbad', 'duration' => '1 minute', 'reason' => 'test', 'category' => 'toxic', 'method' => 'exact', 'warnings' => 1]];
        $options = BotConfigBuilder::baseOptions($customBadwords);

        self::assertSame('@Civilizationbot', $options['command_symbol']);
        self::assertSame('468979034571931648', $options['civ13_guild_id']);
        self::assertSame($customBadwords, $options['ooc_badwords']);
        self::assertSame($customBadwords, $options['ic_badwords']);
        self::assertArrayHasKey('Fortress', $options['role_ids']);
        self::assertSame('1583982461757554769', $options['role_ids']['Fortress']);
        self::assertArrayHasKey('staff_bot', $options['channel_ids']);

        $logger = new Logger('test', [new NullHandler()]);
        $loop = new StreamSelectLoop();
        $resolved = Civ13Config::resolve(
            $options + [
                'logger' => $logger,
                'loop' => $loop,
                'browser' => new Browser(new Connector(['dns' => '127.0.0.1'], $loop), $loop),
                'discover_external_ip' => false,
                'filecache_path' => $this->tempDir,
            ],
            $logger,
        );

        self::assertSame('@Civilizationbot', $resolved['options']['command_symbol']);
        self::assertSame('1583982461757554769', $resolved['options']['role_ids']['Fortress']);
    }

    public function testProductionServersWithoutAndWithShardGroupConfigs(): void
    {
        $standalone = BotConfigBuilder::productionServers('10.0.0.1', '10.0.0.2', '', '');
        self::assertSame(['tdm', 'nomads', 'pers'], array_keys($standalone));
        self::assertSame('tdm', $standalone['tdm']['key']);
        self::assertSame('10.0.0.1', $standalone['tdm']['ip']);
        self::assertSame('10.0.0.2', $standalone['pers']['ip']);
        self::assertArrayHasKey('systemd', $standalone['tdm']);

        $tdmGroup = $this->tempDir . '/tdm.json';
        $fortressGroup = $this->tempDir . '/fortress.json';
        file_put_contents($tdmGroup, json_encode([
            'repository' => '/opt/civ13',
            'root' => $this->tempDir . '/tdm',
            'mainland' => 'barracks',
            'regions' => [['id' => 'barracks', 'kind' => 'BARRACKS'], ['id' => 'battle']],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($fortressGroup, json_encode([
            'game' => 'ps13',
            'root' => $this->tempDir . '/fortress',
            'mainland' => 'lobby',
            'regions' => [['id' => 'lobby', 'kind' => 'PS13_LOBBY']],
        ], JSON_THROW_ON_ERROR));

        $grouped = BotConfigBuilder::productionServers('10.0.0.1', '10.0.0.2', $tdmGroup, $fortressGroup);
        self::assertSame(['tdm', 'nomads', 'pers', 'tdmbattle', 'fortress'], array_keys($grouped));
        self::assertArrayNotHasKey('systemd', $grouped['tdm']);
        self::assertSame('/opt/civ13/scripts/shard-group/shard_group.py', $grouped['tdm']['shard_group']['script']);
        self::assertSame('TDM', $grouped['tdmbattle']['role_name']);
        self::assertSame('tdm', $grouped['tdmbattle']['shard_of']);
        self::assertArrayNotHasKey('region_group', $grouped['tdmbattle']);
        self::assertSame('1583982461757554769', $grouped['fortress']['role_id']);
        self::assertSame('ps13', $grouped['fortress']['game']);
        self::assertSame($fortressGroup, $grouped['fortress']['ipc_group']);
        self::assertArrayNotHasKey('alternate_group', $grouped['fortress']);
    }

    public function testCiv14ServersReturnsExpectedDefinition(): void
    {
        $servers = BotConfigBuilder::civ14Servers('192.0.2.10');
        self::assertSame(['civ14'], array_keys($servers));
        self::assertSame('civ14', $servers['civ14']['key']);
        self::assertSame('http', $servers['civ14']['protocol']);
        self::assertSame('192.0.2.10', $servers['civ14']['ip']);
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
