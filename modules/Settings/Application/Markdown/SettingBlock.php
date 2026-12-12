<?php

declare(strict_types = 1);

namespace Modules\Settings\Application\Markdown;

use Modules\Markdown\Infrastructure\Attributes\AsMarkdownBlock;
use Modules\Markdown\Interfaces\HTTP\Markdown\MarkdownBlockContext;
use Modules\Markdown\Interfaces\HTTP\Markdown\MarkdownBlockInterface;
use Modules\Settings\Interfaces\HTTP\SettingsServices;

/**
 * SettingBlock — owns `{{setting:<key>}}` and nothing else.
 *
 * The block resolves a small allow-list of keys (`site_name`, `admin_email`)
 * against the settings database at render time, so a page or article can
 * carry the operator's identity without hardcoding it in committed markdown.
 * The allow-list is the security boundary: a published page must never be able
 * to read arbitrary rows, including mail transport credentials.
 *
 * A missing, empty or database-error value renders nothing and logs one line,
 * so a page stays valid even when the settings table is absent on a freshly
 * installed module. An unknown key or a placeholder owned by another block is
 * left byte-identical.
 */
#[AsMarkdownBlock(module: 'settings', priority: 60)]
final readonly class SettingBlock implements MarkdownBlockInterface
{
    /** @var list<string> */
    private const array ALLOWED = ['site_name', 'admin_email'];

    private const string PATTERN = '/\{\{setting:([a-z_][a-z0-9_]*)\}\}/';

    public function name(): string
    {
        return 'settings';
    }

    public function expand(string $html, MarkdownBlockContext $context): string
    {
        if (!str_contains($html, '{{setting:')) {
            return $html;
        }

        return (string) preg_replace_callback(
            self::PATTERN,
            fn (array $match): string => $this->render($match[1]),
            $html,
        );
    }

    /**
     * Text-only variant for attribute values (SEO meta): same allow-list,
     * logging and throw swallowing as `expand()`, but returns the raw
     * (unescaped) stored value. The shell escapes once.
     */
    public function expandText(string $text): string
    {
        if (!str_contains($text, '{{setting:')) {
            return $text;
        }

        return (string) preg_replace_callback(
            self::PATTERN,
            fn (array $match): string => $this->renderRaw($match[1]),
            $text,
        );
    }

    private function renderRaw(string $key): string
    {
        if (!in_array($key, self::ALLOWED, true)) {
            return '{{setting:' . $key . '}}';
        }

        try {
            $value = SettingsServices::settings()->get($key);
        } catch (\Throwable $e) {
            error_log(sprintf('[settings] could not resolve "%s": %s', $key, $e->getMessage()));

            return '';
        }

        if (null === $value) {
            error_log(sprintf('[settings] setting "%s" is missing or empty.', $key));

            return '';
        }

        if (!is_scalar($value)) {
            error_log(sprintf('[settings] setting "%s" is not a scalar value.', $key));

            return '';
        }

        $text = trim((string) $value);

        if ('' === $text) {
            error_log(sprintf('[settings] setting "%s" is missing or empty.', $key));

            return '';
        }

        return $text;
    }

    private function render(string $key): string
    {
        // Unknown keys are not ours: leave the token untouched so a typo is
        // visible instead of silently disappearing, and so another block's
        // placeholder with a similar shape is never consumed.
        if (!in_array($key, self::ALLOWED, true)) {
            return '{{setting:' . $key . '}}';
        }

        try {
            $value = SettingsServices::settings()->get($key);
        } catch (\Throwable $e) {
            error_log(sprintf('[settings] could not resolve "%s": %s', $key, $e->getMessage()));

            return '';
        }

        if (null === $value) {
            error_log(sprintf('[settings] setting "%s" is missing or empty.', $key));

            return '';
        }

        if (!is_scalar($value)) {
            error_log(sprintf('[settings] setting "%s" is not a scalar value.', $key));

            return '';
        }

        $text = trim((string) $value);

        if ('' === $text) {
            error_log(sprintf('[settings] setting "%s" is missing or empty.', $key));

            return '';
        }

        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}