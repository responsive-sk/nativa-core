<?php

declare(strict_types = 1);

namespace Modules\Cardboard\Domain\Contracts;

/**
 * FieldChoices — a module offering the choices of one admin form field.
 *
 * The editor that renders a field does not own the records the field names.
 * A page names a form definition, and the definitions live in the Forms
 * module, which already imports Pages (it resolves a return target and a
 * page's view action). An import from Pages back to Forms would close that
 * cycle, so the direction is inverted here: the editor asks Cardboard for the
 * choices of a field name, and whichever module defines them answers.
 *
 * `field()` is the field name the editor asks for. It is the editor's word,
 * claimed here by the module that fills it, the same way a homepage section
 * claims a band name.
 */
interface FieldChoices
{
    /** The admin field this source fills, e.g. `form`. */
    public function field(): string;

    /**
     * The choices for one locale, in the order an editor should read them.
     *
     * @return list<array{value: string, label: string}>
     */
    public function choices(string $locale): array;
}
