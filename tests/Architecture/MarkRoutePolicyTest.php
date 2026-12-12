<?php

declare(strict_types = 1);

namespace Tests\Architecture;

use Modules\Core\Domain\MarkRoutePolicy;
use Modules\Core\Domain\Permissions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MarkRoutePolicyTest extends TestCase
{
    #[Test]
    public function aNonAdminPathIsDeniedAndEventsNeedsContent(): void
    {
        self::assertNull(
            MarkRoutePolicy::requiredPermission('/not-an-admin-path'),
            'A path outside the admin area has no admin permission.',
        );
        self::assertSame(Permissions::CONTENT, MarkRoutePolicy::requiredPermission('/mark/events'));
        self::assertSame(Permissions::CONTENT, MarkRoutePolicy::requiredPermission('/mark/events/letny-tabor/edit'));
        self::assertSame(Permissions::CONTENT, MarkRoutePolicy::requiredPermission('/mark/events/letny-tabor/reservations'));
    }

    /**
     * The restore path is a new POST under `/mark/forms`, and the policy's
     * longest-prefix match already answers CONTENT for it. This asserts that
     * rather than adding a row that would be a second copy of the same fact.
     */
    #[Test]
    public function aSubmissionRestorePathResolvesToContent(): void
    {
        self::assertSame(
            Permissions::CONTENT,
            MarkRoutePolicy::requiredPermission('/mark/forms/contact/submissions/abc123/restore'),
        );
    }

    /**
     * The deck upload is a POST under `/mark/presentations` and asks for no
     * permission of its own. This is the check that says so: the section's
     * permission is the one the path already had.
     */
    #[Test]
    public function aDeckUploadPathResolvesToContent(): void
    {
        self::assertSame(
            Permissions::CONTENT,
            MarkRoutePolicy::requiredPermission('/mark/presentations/import'),
        );
    }
}
