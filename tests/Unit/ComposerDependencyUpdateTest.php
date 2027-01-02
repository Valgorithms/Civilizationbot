<?php

declare(strict_types=1);

namespace Tests\Unit;

use Civ13\DefaultBranchGuard;
use PHPUnit\Framework\TestCase;

final class ComposerDependencyUpdateTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().'/civ13-composer-deps-'.bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $entry) {
                @chmod($entry->getPathname(), 0700);
                $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
            }
            @rmdir($this->tempDir);
        }
    }

    public function testParseComposerOperationsDeduplicatesLockAndPackageSections(): void
    {
        $output = <<<'OUT'
Loading composer repositories with package information
Updating dependencies
Lock file operations: 0 installs, 2 updates, 0 removals
  - Upgrading discord-php/http (v10.9.12 => v10.9.13)
  - Upgrading team-reflex/discord-php (dev-master f26644b => dev-master 40c8319)
Installing dependencies from lock file
Package operations: 0 installs, 2 updates, 0 removals
  - Upgrading discord-php/http (v10.9.12 => v10.9.13)
  - Upgrading team-reflex/discord-php (dev-master f26644b => dev-master 40c8319)
OUT;

        $parsed = DefaultBranchGuard::parseComposerOperations($output);
        self::assertSame([
            'discord-php/http (v10.9.12 => v10.9.13)',
            'team-reflex/discord-php (dev-master f26644b => dev-master 40c8319)',
        ], $parsed);
    }

    public function testFindComposerSkipsPosixShellWrapperAndFindsPhar(): void
    {
        $bin = $this->tempDir.'/bin';
        mkdir($bin, 0755, true);
        file_put_contents($bin.'/composer', "#!/bin/sh\nexec php composer.phar \"$@\"\n");
        self::assertNull(DefaultBranchGuard::findComposer($this->tempDir, $bin, true));

        file_put_contents($bin.'/composer.phar', "<?php echo 'ok';\n");
        $found = DefaultBranchGuard::findComposer($this->tempDir, $bin, true);
        self::assertNotNull($found);
        self::assertSame(realpath($bin.'/composer.phar'), realpath($found));
    }

    public function testCheckAndUpdateDependenciesUseLocalComposerScript(): void
    {
        mkdir($this->tempDir.'/vendor', 0755, true);
        file_put_contents($this->tempDir.'/composer.json', '{"name":"fixture/bot"}');
        file_put_contents($this->tempDir.'/vendor/autoload.php', "<?php return true;\n");
        $stateFile = $this->tempDir.'/dep-state.txt';
        file_put_contents($stateFile, 'outdated');

        $fakeComposer = $this->tempDir.'/fake-composer.php';
        file_put_contents($fakeComposer, <<<'PHP'
<?php
$stateFile = dirname(__FILE__).'/dep-state.txt';
$state = trim((string) @file_get_contents($stateFile));
$dryRun = in_array('--dry-run', $argv, true);
if ($state === 'outdated') {
    fwrite(STDERR, "Lock file operations: 0 installs, 1 update, 0 removals\n");
    fwrite(STDERR, "  - Upgrading discord-php/http (v10.9.12 => v10.9.13)\n");
    fwrite(STDERR, "Package operations: 0 installs, 1 update, 0 removals\n");
    fwrite(STDERR, "  - Upgrading discord-php/http (v10.9.12 => v10.9.13)\n");
    if (!$dryRun) {
        file_put_contents($stateFile, 'current');
    }
    exit(0);
}
fwrite(STDERR, "Nothing to install, update or remove\n");
exit(0);
PHP);

        $check = DefaultBranchGuard::checkDependencies($this->tempDir, [PHP_BINARY, $fakeComposer]);
        self::assertTrue($check['checked']);
        self::assertSame(1, $check['count']);
        self::assertSame(['discord-php/http (v10.9.12 => v10.9.13)'], $check['packages']);

        $updated = DefaultBranchGuard::updateDependencies($this->tempDir, [PHP_BINARY, $fakeComposer]);
        self::assertTrue($updated['ok']);
        self::assertTrue($updated['updated']);
        self::assertSame(1, $updated['count']);

        $after = DefaultBranchGuard::checkDependencies($this->tempDir, [PHP_BINARY, $fakeComposer]);
        self::assertTrue($after['checked']);
        self::assertSame(0, $after['count']);
        self::assertSame([], $after['packages']);
    }
}
