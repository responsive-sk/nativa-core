<?php

declare(strict_types = 1);

namespace Modules\Core\Domain\Contracts;

/**
 * ContributorAttribute — what a discovery marker owes the scan that reads it.
 *
 * `AttributeContributorScan` sorts contributors by the priority their marker
 * carries, and it must do that without knowing which markers exist: a scanner
 * with the two attribute class names spelled in it would need an edit, and a
 * second owner of the ordering rule, every time a surface gains a port. The
 * interface is the one place the contract lives, and an attribute satisfies it
 * by publishing its promoted `$priority`.
 */
interface ContributorAttribute
{
    public int $priority { get; }
}
