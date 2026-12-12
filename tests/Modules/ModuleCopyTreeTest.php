<?php

declare(strict_types = 1);

namespace Tests\Modules;

use Modules\Tooling\ModuleInstaller;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * `copyTree()` is the one copy every install and reinstall goes through, so
 * this pins the two properties a plain `copy()` loop gets wrong: a file keeps
 * its mode, and a symlink is moved as a link instead of being followed.
 *
 * Every fixture lives under the system temp directory: none of these tests
 * touches the install's module tree or its storage.
 */
final class ModuleCopyTreeTest extends TestCase
{
    private string $work;

    protected function setUp(): void
    {
        parent::setUp();

        $this->work = sys_get_temp_dir() . '/module-copy-' . bin2hex(random_bytes(6));

        if (!mkdir($this->work . '/src', 0o775, true) && !is_dir($this->work . '/src')) {
            throw new RuntimeException('Cannot create the copy fixture: ' . $this->work);
        }
    }

    protected function tearDown(): void
    {
        if (is_dir($this->work)) {
            ModuleInstaller::deleteTree($this->work);
        }

        parent::tearDown();
    }

    #[Test]
    public function aFileKeepsItsExecutableMode(): void
    {
        if ('\\' === DIRECTORY_SEPARATOR) {
            self::markTestSkipped('Windows does not carry a POSIX mode through chmod.');
        }

        $source = $this->work . '/src/tool.sh';
        file_put_contents($source, "#!/bin/sh\necho hi\n");

        if (!chmod($source, 0o755)) {
            throw new RuntimeException('Cannot set the fixture mode: ' . $source);
        }

        ModuleInstaller::copyTree($this->work . '/src', $this->work . '/out');

        $installed = $this->work . '/out/tool.sh';

        $this->assertFileExists($installed);
        $this->assertSame(0o755, fileperms($installed) & 0o777, 'copyTree must not lose the executable bit to the umask.');
    }

    #[Test]
    public function anInternalDirectorySymlinkIsCopiedAsALink(): void
    {
        if (!mkdir($this->work . '/src/assets', 0o775, true)) {
            throw new RuntimeException('Cannot create the asset fixture.');
        }

        file_put_contents($this->work . '/src/assets/site.css', "body {}\n");

        if (!@symlink('assets', $this->work . '/src/styles')) {
            self::markTestSkipped('This platform cannot create symlinks.');
        }

        ModuleInstaller::copyTree($this->work . '/src', $this->work . '/out');

        $this->assertTrue(is_link($this->work . '/out/styles'), 'The link must survive as a link.');
        $this->assertSame('assets', readlink($this->work . '/out/styles'));
        $this->assertSame("body {}\n", (string) file_get_contents($this->work . '/out/styles/site.css'));
    }

    #[Test]
    public function anAbsoluteSymlinkIsRefused(): void
    {
        if (!mkdir($this->work . '/outside', 0o775, true)) {
            throw new RuntimeException('Cannot create the outside fixture.');
        }

        file_put_contents($this->work . '/outside/secret.txt', "outside\n");

        if (!@symlink($this->work . '/outside/secret.txt', $this->work . '/src/absolute.txt')) {
            self::markTestSkipped('This platform cannot create symlinks.');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('absolute symlink');

        ModuleInstaller::copyTree($this->work . '/src', $this->work . '/out');
    }

    #[Test]
    public function aSymlinkOutsideTheSliceIsRefused(): void
    {
        if (!mkdir($this->work . '/outside', 0o775, true)) {
            throw new RuntimeException('Cannot create the outside fixture.');
        }

        file_put_contents($this->work . '/outside/secret.txt', "outside\n");

        if (!@symlink('../outside/secret.txt', $this->work . '/src/escape.txt')) {
            self::markTestSkipped('This platform cannot create symlinks.');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('outside the slice');

        ModuleInstaller::copyTree($this->work . '/src', $this->work . '/out');
    }

    #[Test]
    public function aDanglingSymlinkIsRefused(): void
    {
        if (!@symlink('../missing/Target.php', $this->work . '/src/broken.php')) {
            self::markTestSkipped('This platform cannot create symlinks.');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('dangling symlink');

        ModuleInstaller::copyTree($this->work . '/src', $this->work . '/out');
    }
}
