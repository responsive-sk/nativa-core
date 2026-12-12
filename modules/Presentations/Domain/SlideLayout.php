<?php

declare(strict_types = 1);

namespace Modules\Presentations\Domain;

/**
 * SlideLayout — the closed set of arrangements a slide may carry.
 *
 * The value spells columns first (`2x1` is two columns and one row), because
 * a grid is read across before it is read down. `auto` is not a grid: it is
 * the slide's own split or stack, the markup every slide rendered before this
 * set existed, and a grid's cells left dormant while it is chosen.
 *
 * A backed enum is the shape the ownership ledger asks for: its cases own the
 * tokens `auto`, `2x2` and their siblings without claiming those words for
 * the whole tree, which a constant class would do.
 */
enum SlideLayout: string
{
    case Auto = 'auto';
    case Columns2 = '2x1';
    case Rows2 = '1x2';
    case Grid2x2 = '2x2';
    case Grid3x3 = '3x3';
    case Grid4x4 = '4x4';

    /**
     * The track count of the grid, or zero for the slide's own arrangement.
     */
    public function columns(): int
    {
        return match ($this) {
            self::Auto => 0,
            self::Columns2, self::Grid2x2 => 2,
            self::Rows2 => 1,
            self::Grid3x3 => 3,
            self::Grid4x4 => 4,
        };
    }

    /**
     * The row count of the grid, or zero for the slide's own arrangement.
     */
    public function rows(): int
    {
        return match ($this) {
            self::Auto => 0,
            self::Columns2 => 1,
            self::Rows2, self::Grid2x2 => 2,
            self::Grid3x3 => 3,
            self::Grid4x4 => 4,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Auto => 'Auto',
            self::Columns2 => '2 columns',
            self::Rows2 => '2 rows',
            self::Grid2x2 => '2 x 2',
            self::Grid3x3 => '3 x 3',
            self::Grid4x4 => '4 x 4',
        };
    }

    public function isGrid(): bool
    {
        return self::Auto !== $this;
    }

    /**
     * Whether a 1 based cell belongs to this arrangement.
     */
    public function covers(int $row, int $column): bool
    {
        return $row >= 1
            && $column >= 1
            && $row <= $this->rows()
            && $column <= $this->columns();
    }

    /**
     * Whether a whole 1 based rectangle belongs to this arrangement.
     *
     * A rectangle is covered when both of its opposite corners are: a grid is
     * rectangular, so the start and the end cell are the only bounds a span
     * can leave. A span shorter than one cell is never covered.
     */
    public function coversArea(int $row, int $column, int $rowSpan, int $columnSpan): bool
    {
        return $rowSpan >= 1
            && $columnSpan >= 1
            && $this->covers($row, $column)
            && $this->covers($row + $rowSpan - 1, $column + $columnSpan - 1);
    }
}
