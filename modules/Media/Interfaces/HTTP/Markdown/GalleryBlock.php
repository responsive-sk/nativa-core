<?php

declare(strict_types = 1);

namespace Modules\Media\Interfaces\HTTP\Markdown;

use Modules\Core\Interfaces\HTTP\FrontendLayout;
use Modules\Markdown\Infrastructure\Attributes\AsMarkdownBlock;
use Modules\Markdown\Interfaces\HTTP\Markdown\MarkdownBlockContext;
use Modules\Markdown\Interfaces\HTTP\Markdown\MarkdownBlockInterface;
use Modules\Media\Interfaces\HTTP\MediaServices;

/**
 * GalleryBlock — owns `{{gallery:<slug>}}` and nothing else.
 *
 * The block is discovered through `#[AsMarkdownBlock]`, so Pages and Blog
 * never import Media: the placeholder travels as markdown and is expanded
 * here, after the content is already HTML. Pages' own renderer passes the
 * active theme's prefix in `MarkdownBlockContext::$cssPrefix`, which is what
 * lets the markup be `oh-gallery` on Ohniva without this class importing a
 * theme.
 *
 * ## Missing and empty are different answers
 *
 * A slug nobody created is probably a typo in a page, so it logs one line and
 * renders nothing. An empty gallery is a normal state an editor creates by
 * emptying the list, so it stays quiet. A database error logs and renders
 * nothing for the same reason the form block does: a missing table on a fresh
 * install must not take the whole page down.
 *
 * ## The stored URL is untrusted
 *
 * The edit form never lets an editor type a URL, but a database can be edited
 * and an older row can predate that rule. Only an absolute `http`/`https` URL
 * or a `/storage/` path with no `..` segment renders. Every attribute is
 * escaped with `FrontendLayout::e()`.
 *
 * The class has a zero-argument constructor because the registry constructs
 * blocks with no arguments and resolves the service lazily. The optional
 * logger is the test seam: production passes none, so `error_log()` stays the
 * sink, and a test can capture the line without changing process-wide ini
 * state.
 */
#[AsMarkdownBlock(module: 'media', priority: 70)]
final readonly class GalleryBlock implements MarkdownBlockInterface
{
    private const string PATTERN = '/\{\{gallery:([a-z0-9][a-z0-9-]{0,79})\}\}/';

    /**
     * @param (\Closure(string): void)|null $logger
     */
    public function __construct(private ?\Closure $logger = null)
    {
    }

    public function name(): string
    {
        return 'gallery';
    }

    public function expand(string $html, MarkdownBlockContext $context): string
    {
        if (!str_contains($html, '{{gallery:')) {
            return $html;
        }

        return (string) preg_replace_callback(
            self::PATTERN,
            fn (array $match): string => $this->render($match[1], $context),
            $html,
        );
    }

    /**
     * @param array<int|string, string> $match
     */
    private function render(string $slug, MarkdownBlockContext $context): string
    {
        try {
            $gallery = MediaServices::galleries()->findBySlug($slug);
        } catch (\Throwable $exception) {
            $this->log(sprintf('[media] could not resolve gallery "%s": %s', $slug, $exception->getMessage()));

            return '';
        }

        if (null === $gallery) {
            $this->log(sprintf('[media] gallery "%s" was not found.', $slug));

            return '';
        }

        try {
            $items = MediaServices::galleries()->itemsFor($gallery->id());
        } catch (\Throwable $exception) {
            $this->log(sprintf('[media] could not read gallery "%s": %s', $slug, $exception->getMessage()));

            return '';
        }

        $prefix = FrontendLayout::e($context->cssPrefix);
        $links = '';

        foreach ($items as $item) {
            $url = trim($item->url());

            if (!self::servable($url)) {
                continue;
            }

            $escapedUrl = FrontendLayout::e($url);
            $altText = trim($item->alt());

            if ('' === $altText) {
                $altText = basename((string) parse_url($url, PHP_URL_PATH) ?: $url);
            }

            $alt = FrontendLayout::e($altText);

            $links .= '<a class="' . $prefix . '-gallery__link" data-gallery-link href="' . $escapedUrl . '"'
                . ' aria-label="' . $alt . '" title="' . $alt . '">'
                . '<img class="' . $prefix . '-gallery__thumb" src="' . $escapedUrl . '" alt="' . $alt . '" loading="lazy">'
                . '</a>';
        }

        if ('' === $links) {
            return '';
        }

        return '<div class="' . $prefix . '-gallery" data-gallery>' . $links . '</div>';
    }

    private function log(string $message): void
    {
        if (null !== $this->logger) {
            ($this->logger)($message);

            return;
        }

        error_log($message);
    }

    /**
     * A reference is renderable when it is an absolute http(s) URL or a
     * site path under `/storage/` with no `..` segment.
     *
     * The raw and the decoded spellings are both checked: `%2e%2e` is the same
     * segment to a browser and a server that decodes it, and the check is
     * cheap enough to run twice.
     */
    private static function servable(string $url): bool
    {
        if ('' === $url) {
            return false;
        }

        if (str_starts_with($url, '/storage/')) {
            return !str_contains($url, '..')
                && !str_contains(rawurldecode($url), '..');
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($scheme)
            && in_array(strtolower($scheme), ['http', 'https'], true)
            && is_string($host)
            && '' !== $host;
    }
}
