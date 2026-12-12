<?php

declare(strict_types = 1);

namespace Tests\Support;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * OperatorStateTest — the guard reports a write, and reports a clean tree.
 *
 * A gate nobody can watch fail is a gate that will one day stop working in
 * silence, so the three shapes are pinned against a throwaway tree: no change,
 * a changed file and a file the run created or deleted.
 */
final class OperatorStateTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/opstate-' . bin2hex(random_bytes(6));
        mkdir($this->base . '/storage/data', 0o775, true);
        mkdir($this->base . '/storage/uploads', 0o775, true);
        file_put_contents($this->base . '/storage/data/blog.db', 'rows');
    }

    protected function tearDown(): void
    {
        $this->remove($this->base);
    }

    #[Test]
    public function anUntouchedTreeHasNoChanges(): void
    {
        $before = OperatorState::snapshot(['data', 'uploads'], $this->base);
        $after = OperatorState::snapshot(['data', 'uploads'], $this->base);

        self::assertSame([], OperatorState::changes($before, $after));
    }

    #[Test]
    public function aRewrittenFileIsAChange(): void
    {
        $before = OperatorState::snapshot(['data'], $this->base);
        file_put_contents($this->base . '/storage/data/blog.db', 'other rows');
        $after = OperatorState::snapshot(['data'], $this->base);

        self::assertSame(['changed: storage/data/blog.db'], OperatorState::changes($before, $after));
    }

    #[Test]
    public function aCreatedAndADeletedFileAreChanges(): void
    {
        $before = OperatorState::snapshot(['data', 'uploads'], $this->base);
        file_put_contents($this->base . '/storage/uploads/cover.jpg', 'bytes');
        unlink($this->base . '/storage/data/blog.db');
        $after = OperatorState::snapshot(['data', 'uploads'], $this->base);

        self::assertSame(
            ['deleted: storage/data/blog.db', 'created: storage/uploads/cover.jpg'],
            OperatorState::changes($before, $after),
        );
    }

    #[Test]
    public function theLastStartedTestIsRemembered(): void
    {
        OperatorState::running('Tests\\Support\\OperatorStateTest::someTest');

        self::assertSame(
            'Tests\\Support\\OperatorStateTest::someTest',
            OperatorState::current(),
            'A failure has to name the test the runner started last.',
        );
    }

    private function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            if (!$entry instanceof \SplFileInfo) {
                continue;
            }

            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($path);
    }
}
