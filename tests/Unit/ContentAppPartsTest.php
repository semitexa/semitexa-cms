<?php

declare(strict_types=1);

namespace Semitexa\Cms\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Cms\Application\Payload\Request\ContentImagePayload;
use Semitexa\Cms\Application\Payload\Request\ContentSavePayload;
use Semitexa\Cms\Application\Service\ContentEditorSkill;
use Semitexa\Cms\Application\Service\ContentListSkill;

/**
 * What goes off with the Content app when a site turns it off (tk-apps-carry-their-app, tk-app-public-route-under-entry).
 */
final class ContentAppPartsTest extends TestCase
{
    #[Test]
    public function every_part_says_its_app(): void
    {
        $parts = [
            ContentListSkill::class => [null, 'Content'],
            ContentSavePayload::class => ['/os/app/cms/save', 'Content'],
            ContentImagePayload::class => ['/os/app/cms/media/{assetId}', null], // a published page keeps its images
        ];
        $catalog = new AppCatalog(classes: [ContentEditorSkill::class, ...array_keys($parts)]);
        $owners = [];
        foreach ($parts as $class => [$path]) {
            $owners[$class] = $catalog->appOf($class, $path);
        }

        self::assertSame(array_map(static fn (array $part): ?string => $part[1], $parts), $owners);
        self::assertSame([], $catalog->problems());
    }
}
