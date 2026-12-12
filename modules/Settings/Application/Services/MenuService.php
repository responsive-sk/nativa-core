<?php

declare(strict_types = 1);

namespace Modules\Settings\Application\Services;

use Modules\Navigation\Domain\NavItem;
use Modules\Navigation\Infrastructure\NavTreeBuilder;
use Modules\Settings\Application\DTOs\MenuItemDTO;
use Modules\Settings\Infrastructure\Persistence\Repositories\MenuRepository;

/**
 * MenuService — builds nested navigation trees consumed by layouts.
 */
final readonly class MenuService
{
    public function __construct(private MenuRepository $repository)
    {
    }

    /**
     * Top-level items for a location (with nested children).
     *
     * @return list<MenuItemDTO>
     */
    public function menu(string $location, string $currentPath = '/'): array
    {
        $rows = $this->repository->findByLocation($location);

        $flat = [];
        $byId = [];
        foreach ($rows as $row) {
            $parent = is_string($row['parent_item_id']) && '' !== $row['parent_item_id']
                ? (string) $row['parent_item_id']
                : null;
            $flat[] = new NavItem(
                id: $row['id'],
                label: $row['label'],
                href: $row['href'],
                parentId: $parent,
            );
            $byId[$row['id']] = $row;
        }

        $tree = NavTreeBuilder::build($flat, maxDepth: 3);

        return $this->toDtos($tree, $byId, $currentPath);
    }

    /**
     * The builder's tree onto the public DTO shape.
     *
     * The active answer stays the href prefix rule the
     * service owned before the tree moved: an item is
     * current when the request path is its href or below it.
     *
     * @param list<NavItem>                                                                                        $nodes
     * @param array<string, array{id: string, label: string, label_key?: string, href: string, parent_item_id: ?string, sort_order: string, location: string, external: string, target: ?string, is_active: string, created_at: string, updated_at: string}> $byId
     *
     * @return list<MenuItemDTO>
     */
    private function toDtos(array $nodes, array $byId, string $currentPath): array
    {
        $dtos = [];

        foreach ($nodes as $node) {
            $row = $byId[$node->id];
            $href = $node->href;

            $dtos[] = new MenuItemDTO(
                label: $node->label,
                href: $href,
                active: $href === $currentPath || ('/' !== $href && str_starts_with($currentPath, $href)),
                children: $this->toDtos($node->children, $byId, $currentPath),
                external: '1' === $row['external'],
                labelKey: is_string($row['label_key'] ?? null) ? trim($row['label_key']) : '',
            );
        }

        return $dtos;
    }
}
