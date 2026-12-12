<?php

declare(strict_types = 1);

namespace Modules\Core\Application\Services;

use FilesystemIterator;
use Modules\Core\Domain\Contracts\ContributorAttribute;
use Modules\Core\Infrastructure\Paths\AppPaths;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Throwable;

/**
 * AttributeContributorScan — the one scanner the contributor registries share.
 *
 * `/sitemap.xml` and the agent manifest both ask the installed modules for
 * rows, and both answer the same three questions: which files under an
 * installed slice's `Application` and `Interfaces` trees carry the marker,
 * which class does each file declare, and does that class implement the port
 * and carry the attribute. The answers were the sitemap registry's private
 * methods until the manifest needed them too; a second copy of that walk would
 * be a second place for the "a docblock sentence is not a declaration" fix to
 * be forgotten.
 *
 * The scan is lazy and request-scoped: it runs only when the surface that needs
 * it is requested. A file that cannot be loaded, does not implement the port or
 * throws is skipped with a bounded log line, so one module's broken
 * contributor never takes the kernel's surface down. The scanner knows no
 * module class by name.
 */
final class AttributeContributorScan
{
    /**
     * @template T of object
     *
     * @param class-string<T>  $contract  the port a contributor must implement
     * @param class-string     $attribute the marker a contributor must carry
     * @param non-empty-string $suffix    the file-name ending that may hold one
     * @param non-empty-string $label     the log prefix, e.g. `seo`
     *
     * @return list<array{int, T}> priority and instance, highest priority first
     */
    public static function discover(string $contract, string $attribute, string $suffix, string $label): array
    {
        /** @var list<array{int, T}> $found */
        $found = [];

        foreach (self::files($suffix) as $file) {
            try {
                $contributor = self::load($file, $contract, $attribute);
            } catch (Throwable $exception) {
                self::logSkipped($label, $file, $exception->getMessage());

                continue;
            }

            if (null !== $contributor) {
                $found[] = $contributor;
            }
        }

        usort(
            $found,
            static fn (array $a, array $b): int => [$b[0], $a[1]::class] <=> [$a[0], $b[1]::class],
        );

        return $found;
    }

    /**
     * Candidate files under every installed module's `Application` and
     * `Interfaces` trees. The filename is the filter; no other file is loaded.
     *
     * @param non-empty-string $suffix
     *
     * @return list<string>
     */
    private static function files(string $suffix): array
    {
        $root = AppPaths::instance()->src('Modules');
        $files = [];

        foreach (['Application', 'Interfaces'] as $layer) {
            $directories = glob($root . '/*/' . $layer, GLOB_ONLYDIR);

            if (!is_array($directories)) {
                continue;
            }

            foreach ($directories as $directory) {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                );

                foreach ($iterator as $file) {
                    if ($file instanceof SplFileInfo
                        && $file->isFile()
                        && str_ends_with($file->getFilename(), $suffix)
                    ) {
                        $files[] = $file->getPathname();
                    }
                }
            }
        }

        sort($files);

        return $files;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $contract
     * @param class-string    $attribute
     *
     * @return array{int, T}|null
     */
    private static function load(string $file, string $contract, string $attribute): ?array
    {
        $content = file_get_contents($file);

        if (!is_string($content) || !str_contains($content, self::shortName($attribute))) {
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

        $reflection = new ReflectionClass($fqcn);

        if (!$reflection->implementsInterface($contract)) {
            return null;
        }

        $attributes = $reflection->getAttributes($attribute);

        if ([] === $attributes) {
            return null;
        }

        if ($reflection->getConstructor()?->getNumberOfRequiredParameters() > 0) {
            return null;
        }

        $marker = $attributes[0]->newInstance();
        $priority = $marker instanceof ContributorAttribute ? $marker->priority : 0;

        /** @var T $instance */
        $instance = $reflection->newInstance();

        return [$priority, $instance];
    }

    private static function shortName(string $attribute): string
    {
        $separator = strrpos($attribute, '\\');

        return false === $separator ? $attribute : substr($attribute, $separator + 1);
    }

    /**
     * Extract the FQCN from a file body, never from prose. The pattern is the
     * same one the shell registry uses: a declaration starts a line or a
     * statement, and a docblock sentence is not a declaration.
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

        if ('' === $namespace || '' === $className) {
            return null;
        }

        return $namespace . '\\' . $className;
    }

    private static function logSkipped(string $label, string $class, string $reason): void
    {
        error_log(sprintf('[%s] contributor skipped: %s: %s', $label, $class, $reason));
    }
}
