<?php

declare(strict_types = 1);

namespace Modules\Presentations\Interfaces\HTTP\Actions;

use InvalidArgumentException;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\ResolvesRouteUrls;
use Modules\Presentations\Application\Port\DeckMarkdown;
use Modules\Presentations\Application\Services\PresentationPageCache;
use Modules\Presentations\Application\Services\PresentationService;
use Modules\Presentations\Interfaces\HTTP\PresentationMarkUi;

/**
 * POST /mark/presentations/import — one uploaded Markdown file as a deck.
 *
 * The CLI's `presentations:import` owns the directory walk and the batch
 * policy: it validates every file before the first write and skips a collision
 * unless `--force` is given. A browser hands over one file at a time, so the
 * policy here is the same one applied to a single entry: a refusal writes
 * nothing, and an existing deck is replaced only when the form says so.
 *
 * The codec owns the grammar and the values; this action owns the upload's
 * boundary, the size cap and the answer the operator sees.
 */
#[Route(path: '/mark/presentations/import', method: 'POST', name: 'presentations.admin.import')]
final class MarkPresentationImportAction
{
    use ResolvesRouteUrls;

    /**
     * The most this route reads into a string. The largest deck this tree
     * exports measures 10 403 B, so the cap is about 25 times a real deck and
     * still small enough to hold one upload in memory.
     */
    public const int MAX_BYTES = 262_144;

    public function handle(Request $request): Response
    {
        $locale = PresentationMarkUi::requestLocale($request);
        $service = new PresentationService();
        $codec = new DeckMarkdown();
        $file = $_FILES['deck'] ?? null;
        $name = is_array($file) && is_string($file['name'] ?? null) && '' !== $file['name']
            ? basename($file['name'])
            : 'deck.md';

        [$markdown, $refusal] = $this->bytes($file);

        if (null !== $refusal) {
            return $this->refuse($refusal, $service, $locale);
        }

        try {
            $deck = $codec->readUpload((string) $markdown, $name);
        } catch (InvalidArgumentException $e) {
            return $this->refuse($e->getMessage(), $service, $locale);
        }

        $existing = $service->findBySlug($deck['slug'], $deck['locale'], false);
        $replace = '1' === $request->bodyString('replace', '0');

        if (null !== $existing && !$replace) {
            return $this->refuse(
                sprintf(
                    'A deck with the slug "%s" already exists in "%s"; tick replace to overwrite it.',
                    $deck['slug'],
                    $deck['locale'],
                ),
                $service,
                $deck['locale'],
            );
        }

        $id = $service->writeDeck(
            null === $existing ? null : (int) $existing['id'],
            $codec->deck($deck),
            $codec->slides($deck),
        );

        if ($codec->hero($deck)) {
            $service->setHero($id, true);
        }

        PresentationPageCache::invalidate();

        return Response::redirect(
            $this->url('presentations.admin.index')
            . '?locale=' . PresentationMarkUi::language($deck['locale'])
            . '&toast=' . rawurlencode('Deck imported'),
        );
    }

    /**
     * The uploaded bytes, or the sentence that says why there are none.
     *
     * The cap is checked on the bytes that arrived rather than on the size the
     * browser reported, because the report is the sender's word: the read asks
     * for one byte over the cap and stops there.
     *
     * @param mixed $file one `$_FILES` entry, or null when nothing arrived
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function bytes(mixed $file): array
    {
        if (!is_array($file)) {
            return [null, 'No file was uploaded.'];
        }

        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;

        if (!is_numeric($error) || UPLOAD_ERR_OK !== (int) $error) {
            return [null, $this->uploadError((int) $error)];
        }

        $tmp = is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';

        // The same two answers the uploads module accepts: PHP's staged file,
        // and a real file on disk, which is how a test hands one over.
        if ('' === $tmp || !is_uploaded_file($tmp) && !is_file($tmp)) {
            return [null, 'The upload could not be read.'];
        }

        $bytes = file_get_contents($tmp, false, null, 0, self::MAX_BYTES + 1);

        if (!is_string($bytes)) {
            return [null, 'The upload could not be read.'];
        }

        if (strlen($bytes) > self::MAX_BYTES) {
            return [null, sprintf(
                'The file is larger than %d B, the limit this form reads.',
                self::MAX_BYTES,
            )];
        }

        return [$bytes, null];
    }

    /**
     * PHP's own reason, in a sentence, because a raw error code is not an
     * answer to "why did my file not arrive".
     */
    private function uploadError(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The upload exceeds the size the server accepts.',
            UPLOAD_ERR_PARTIAL => 'The file was only partially transferred; please retry.',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'The server could not store the upload.',
            UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the upload.',
            default => 'The upload failed.',
        };
    }

    /**
     * The list, with the refusal on top: the operator was looking at the decks
     * when they chose the file, so that is where the answer belongs.
     */
    private function refuse(string $message, PresentationService $service, string $locale): Response
    {
        return Response::html(
            PresentationMarkUi::index(
                $service->all($locale),
                $locale,
                $this->router(),
                '',
                [$message],
            ),
            400,
        );
    }
}
