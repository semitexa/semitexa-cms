<?php

declare(strict_types=1);

namespace Semitexa\Cms\Tests\Unit\Application\Job;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Cms\Application\Job\Content\ContentSeoJob;
use Semitexa\Cms\Application\Job\Content\ContentTranslateJob;
use Semitexa\Scheduler\Attribute\AsScheduledJob;

/**
 * cms's jobs live under Application/Job/Content/, where ai:verify's job
 * placement rule expects them. The schedule row is found by its key and the
 * scheduler rewrites its class on the next sync; a run planned before the move
 * follows its key to the new class (semitexa-scheduler#41). So the key is what
 * the move must not change.
 */
final class ContentJobsKeepTheirScheduleKeysTest extends TestCase
{
    /** @return iterable<string, array{class-string, string}> */
    public static function jobs(): iterable
    {
        yield 'translate' => [ContentTranslateJob::class, 'cms.translate'];
        yield 'seo' => [ContentSeoJob::class, 'cms.seo'];
    }

    /** @param class-string $class */
    #[Test]
    #[DataProvider('jobs')]
    public function the_job_keeps_its_schedule_key_after_the_move(string $class, string $key): void
    {
        $attributes = (new \ReflectionClass($class))->getAttributes(AsScheduledJob::class);

        self::assertCount(1, $attributes);
        self::assertSame($key, $attributes[0]->newInstance()->key);
    }
}
