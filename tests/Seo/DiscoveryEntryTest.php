<?php

declare(strict_types = 1);

namespace Tests\Seo;

use InvalidArgumentException;
use Modules\Core\Domain\DiscoveryEntry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DiscoveryEntryTest extends TestCase
{
    #[Test]
    public function aWellFormedEntryKeepsItsTerms(): void
    {
        $entry = new DiscoveryEntry(
            name: 'llms-txt',
            displayName: 'Site overview',
            type: 'text/markdown',
            path: '/llms.txt',
            description: 'One Markdown file.',
            queries: ['what is this site'],
        );

        self::assertSame('llms-txt', $entry->name);
        self::assertSame('/llms.txt', $entry->path);
        self::assertSame(['what is this site'], $entry->queries);
    }

    #[Test]
    public function anAbsolutePathIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DiscoveryEntry('probe', 'Probe', 'application/json', 'https://example.com/probe');
    }

    #[Test]
    public function aQueryStringIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DiscoveryEntry('probe', 'Probe', 'application/json', '/probe?x=1');
    }

    #[Test]
    public function aNameThatIsNotAUrnSegmentIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DiscoveryEntry('Blog Feed', 'Probe', 'application/json', '/probe');
    }

    #[Test]
    public function aTypeThatIsNotAMediaTypeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DiscoveryEntry('probe', 'Probe', 'JSON', '/probe');
    }

    #[Test]
    public function aMultiLineDisplayNameIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DiscoveryEntry('probe', "Probe\nInjected", 'application/json', '/probe');
    }
}
