<?php

declare(strict_types = 1);

namespace Modules\Navigation\Infrastructure;

use Modules\Navigation\Domain\NavItem;

/**
 * NavTreeBuilder — one flat-to-tree build for every nav surface.
 *
 * The panel and the public menu both hand over flat items in
 * input order (both sources arrive sorted) and get the nested
 * tree back. The rules that used to live twice:
 *
 * - children attach to parents by id, input order preserved;
 * - a cycle never loops, and its members stay out of the tree
 *   because no member is reachable from a root (the answer
 *   both builders gave before this class existed);
 * - an item whose parent is absent renders at the top level;
 * - `maxDepth` trims deeper levels, null means unbounded.
 *
 * Active resolution stays with the consumer, which hands over
 * the resolved `activeId`; the builder marks that item
 * current and every ancestor expanded, plus the active item
 * itself when it is a group.
 */
final class NavTreeBuilder
{
    /**
     * @param list<NavItem> $flat
     *
     * @return list<NavItem>
     */
    public static function build(array $flat, ?string $activeId = null, ?int $maxDepth = null): array
    {
        /** @var array<string, NavItem> $byId */
        $byId = [];
        foreach ($flat as $item) {
            $byId[$item->id] = $item;
        }

        /** @var array<string, list<string>> $childrenByParent */
        $childrenByParent = [];
        foreach ($flat as $item) {
            if (null !== $item->parentId && isset($byId[$item->parentId])) {
                $childrenByParent[$item->parentId][] = $item->id;
            }
        }

        $expanded = self::expandedIds($byId, $childrenByParent, $activeId);

        $build = function (string $id, int $depth, array $seen) use (&$build, $byId, $childrenByParent, $activeId, $expanded, $maxDepth): NavItem {
            $item = $byId[$id];
            $seen[$id] = true;

            $children = [];
            if (null === $maxDepth || $depth < $maxDepth) {
                foreach ($childrenByParent[$id] ?? [] as $childId) {
                    if (isset($seen[$childId])) {
                        continue;
                    }

                    $children[] = $build($childId, $depth + 1, $seen);
                }
            }

            return new NavItem(
                id: $item->id,
                label: $item->label,
                href: $item->href,
                parentId: $item->parentId,
                children: $children,
                isCurrent: null !== $activeId && '' !== $activeId && $item->id === $activeId,
                isExpanded: isset($expanded[$item->id]),
            );
        };

        $tree = [];
        foreach ($flat as $item) {
            if (null === $item->parentId || !isset($byId[$item->parentId])) {
                $tree[] = $build($item->id, 1, []);
            }
        }

        return $tree;
    }

    /**
     * The ids that render expanded: every ancestor of the
     * active item, plus the active item itself when it is a
     * group.
     *
     * @param array<string, NavItem>        $byId
     * @param array<string, list<string>>   $childrenByParent
     *
     * @return array<string, true>
     */
    private static function expandedIds(array $byId, array $childrenByParent, ?string $activeId): array
    {
        if (null === $activeId || '' === $activeId || !isset($byId[$activeId])) {
            return [];
        }

        $expanded = [];
        $current = $activeId;
        $guard = [];

        while (isset($byId[$current]) && !isset($guard[$current])) {
            $guard[$current] = true;
            $parent = $byId[$current]->parentId;

            if (null === $parent || !isset($byId[$parent])) {
                break;
            }

            $expanded[$parent] = true;
            $current = $parent;
        }

        if ([] !== ($childrenByParent[$activeId] ?? [])) {
            $expanded[$activeId] = true;
        }

        return $expanded;
    }
}
