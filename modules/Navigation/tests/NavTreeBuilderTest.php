<?php

declare(strict_types = 1);

namespace Modules\Navigation\Tests;

use Modules\Navigation\Domain\NavItem;
use Modules\Navigation\Infrastructure\NavTreeBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * NavTreeBuilderTest — the one tree both nav surfaces build from.
 *
 * The builder owns parent linking, the cycle guard, the depth
 * cap and current/expanded marking. Active resolution stays
 * with the consumer, which hands over the resolved id.
 */
final class NavTreeBuilderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!is_dir(APP_BASE_PATH . '/src/Modules/Navigation')) {
            $this->markTestSkipped('Navigation is not installed.');
        }
    }

    #[Test]
    public function aChildAttachesToItsParent(): void
    {
        $tree = NavTreeBuilder::build([
            self::item('blog', null),
            self::item('articles', 'blog'),
            self::item('dashboard', null),
        ]);

        self::assertSame(['blog', 'dashboard'], self::ids($tree));
        self::assertSame(['articles'], self::ids($tree[0]->children));
    }

    #[Test]
    public function aCycleMembersStayOutOfTheTree(): void
    {
        $tree = NavTreeBuilder::build([
            self::item('a', 'b'),
            self::item('b', 'a'),
            self::item('root', null),
        ]);

        self::assertSame(['root'], self::ids($tree));
    }

    #[Test]
    public function anOrphanRendersAtTheTopLevel(): void
    {
        $tree = NavTreeBuilder::build([
            self::item('orphan', 'missing-parent'),
            self::item('root', null),
        ]);

        self::assertSame(['orphan', 'root'], self::ids($tree));
    }

    #[Test]
    public function aDeepActiveItemOpensItsAncestors(): void
    {
        $tree = NavTreeBuilder::build(
            [
                self::item('outer', null),
                self::item('middle', 'outer'),
                self::item('leaf', 'middle'),
            ],
            activeId: 'leaf',
        );

        $outer = $tree[0];
        $middle = $outer->children[0];
        $leaf = $middle->children[0];

        self::assertTrue($outer->isExpanded);
        self::assertTrue($middle->isExpanded);
        self::assertTrue($leaf->isCurrent);
        self::assertFalse($outer->isCurrent);
    }

    #[Test]
    public function theDepthCapTrimsDeeperLevels(): void
    {
        $tree = NavTreeBuilder::build(
            [
                self::item('one', null),
                self::item('two', 'one'),
                self::item('three', 'two'),
                self::item('four', 'three'),
            ],
            maxDepth: 3,
        );

        $three = $tree[0]->children[0]->children[0];

        self::assertSame('three', $three->id);
        self::assertSame([], $three->children);
    }

    #[Test]
    public function inputOrderIsPreserved(): void
    {
        $tree = NavTreeBuilder::build([
            self::item('second', null),
            self::item('first', null),
            self::item('child-b', 'second'),
            self::item('child-a', 'second'),
        ]);

        self::assertSame(['second', 'first'], self::ids($tree));
        self::assertSame(['child-b', 'child-a'], self::ids($tree[0]->children));
    }

    private static function item(string $id, ?string $parentId): NavItem
    {
        return new NavItem(
            id: $id,
            label: ucfirst($id),
            href: '/' . $id,
            parentId: $parentId,
        );
    }

    /**
     * @param list<NavItem> $items
     *
     * @return list<string>
     */
    private static function ids(array $items): array
    {
        return array_map(static fn (NavItem $item): string => $item->id, $items);
    }
}
