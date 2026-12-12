<?php

declare(strict_types = 1);

namespace Modules\Core\Application\Services;

use Modules\Core\Domain\Contracts\HomepageSection;
use Modules\Core\Infrastructure\Attributes\AsHomepageSection;
use Modules\Core\Infrastructure\Paths\AppPaths;

/**
 * HomepageSectionRegistry — which module fills which band of the landing.
 *
 * Discovery is the same text-first scan the other registries use
 * (`HomepageSurfaceRegistry`, `ShellContextProviderRegistry`,
 * `MiddlewareRegistry`): a file under an installed module's `Interfaces/HTTP/`
 * whose name ends in `Section.php`, marked with `#[AsHomepageSection]`. A
 * module joins by existing and leaves by being removed; there is no list to
 * edit.
 *
 * Names are owned by the surface that renders them. The landing's hero is
 * `hero`, and `hero()` is the one place this landscape spells it; a module
 * claims the name in its attribute, which is a claim and not a second
 * definition. `first()` answers one section per name: priority first, class
 * name second, so two claims on one name answer the same on every filesystem.
 *
 * No section means null, and null means the surface renders its own band.
 */
final class HomepageSectionRegistry
{
    /**
     * Every discovered section, sorted by priority then class name.
     *
     * @var list<array{name: string, priority: int, section: HomepageSection}>|null
     */
    private static ?array $sections = null;

    /** The section that claims a name, or null when nothing does. */
    public static function first(string $name): ?HomepageSection
    {
        foreach (self::all() as $row) {
            if ($row['name'] === $name) {
                return $row['section'];
            }
        }

        return null;
    }

    /** The landing's opening band; the surface keeps its own when this is null. */
    public static function hero(): ?HomepageSection
    {
        return self::first('hero');
    }

    /**
     * Every discovered section with its name and priority.
     *
     * @return list<array{name: string, priority: int, section: HomepageSection}>
     */
    public static function all(): array
    {
        if (null !== self::$sections) {
            return self::$sections;
        }

        $found = [];

        foreach (self::files() as $file) {
            $row = self::load($file);

            if (null !== $row) {
                $found[] = $row;
            }
        }

        usort($found, static fn (array $a, array $b): int => $a['priority'] <=> $b['priority']
            ?: $a['section']::class <=> $b['section']::class);

        return self::$sections = $found;
    }

    /** Reset the cached scan (test isolation). */
    public static function reset(): void
    {
        self::$sections = null;
    }

    /**
     * Candidate files, one glob. A section's class name ends in `Section`, and
     * a file whose name does not is not one this registry loads.
     *
     * @return list<string>
     */
    private static function files(): array
    {
        $files = glob(AppPaths::instance()->src('Modules') . '/*/Interfaces/HTTP/*Section.php');

        return is_array($files) ? $files : [];
    }

    /**
     * @return array{name: string, priority: int, section: HomepageSection}|null
     */
    private static function load(string $file): ?array
    {
        $content = file_get_contents($file);

        if (!is_string($content) || !str_contains($content, 'AsHomepageSection')) {
            return null;
        }

        $fqcn = self::resolveFqcn($content);

        if (null === $fqcn) {
            return null;
        }

        if (!class_exists($fqcn)) {
            require_once $file;
        }

        if (!class_exists($fqcn)) {
            return null;
        }

        $reflection = new \ReflectionClass($fqcn);

        if (!$reflection->implementsInterface(HomepageSection::class)) {
            return null;
        }

        $attributes = $reflection->getAttributes(AsHomepageSection::class);

        if ([] === $attributes) {
            return null;
        }

        if ($reflection->getConstructor()?->getNumberOfRequiredParameters() > 0) {
            return null;
        }

        $attribute = $attributes[0]->newInstance();
        $name = trim($attribute->name);

        if ('' === $name) {
            return null;
        }

        /** @var HomepageSection $instance */
        $instance = $reflection->newInstance();

        return ['name' => $name, 'priority' => $attribute->priority, 'section' => $instance];
    }

    /**
     * Extract the FQCN from a file body: its namespace declaration and its type
     * declaration, and nothing else. A declaration starts a LINE, after optional
     * whitespace and the modifiers PHP allows on a type, so prose is not a
     * declaration. `TextFirstFqcnTest` pins this shape for every registry that
     * carries a copy of it.
     */
    private static function resolveFqcn(string $content): ?string
    {
        $namespace = '';
        $className = '';

        if (preg_match('/(?:^|;)\s*namespace\s+([\w\\\\]+)\s*;/m', $content, $namespaceMatch)) {
            $namespace = $namespaceMatch[1];
        }

        if (preg_match('/(?:^|;)\s*(?:(?:final|abstract|readonly)\s+)*class\s+(\w+)/m', $content, $classNameMatch)) {
            $className = $classNameMatch[1];
        }

        if ('' === $className) {
            return null;
        }

        return '' !== $namespace ? $namespace . '\\' . $className : $className;
    }
}
