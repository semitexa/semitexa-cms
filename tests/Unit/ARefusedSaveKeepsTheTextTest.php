<?php

declare(strict_types=1);

namespace Semitexa\Cms\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Cms\Application\Handler\PayloadHandler\ContentSaveHandler;
use Semitexa\Cms\Application\Payload\Request\ContentSavePayload;
use Semitexa\Cms\Application\Service\ContentAnswerPage;
use Semitexa\Cms\Application\Service\ContentEditorPage;
use Semitexa\Cms\Application\Service\ContentHtmlSanitizer;
use Semitexa\Cms\Application\Service\ContentSurfaceRegistry;
use Semitexa\Cms\Application\Service\SeoDrain;
use Semitexa\Cms\Application\Service\SeoStore;
use Semitexa\Cms\Attribute\AsContentEditor;
use Semitexa\Cms\Domain\Contract\ContentEditorInterface;
use Semitexa\Cms\Domain\Model\ContentDraft;
use Semitexa\Cms\Domain\Model\ContentField;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Core\Request;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Ssr\Application\Service\Asset\ModuleAssetRegistry;
use Semitexa\Ssr\Application\Service\Asset\ModuleAssetResolver;
use Semitexa\Weave\Domain\Contract\GraphStoreInterface;
use Semitexa\Weave\Domain\Enum\NodeKind;
use Semitexa\Weave\Domain\Model\Node;

/**
 * A save that was refused is not a reason to lose an hour of writing.
 *
 * The page a save answers with is the only copy of what was typed. It used to be
 * drawn from the record whatever had happened, so one empty field, a text over
 * the limit, or a store that failed for a moment ("Try again.") put the old text
 * over the new one, and the bar above it said "Saved".
 */
final class ARefusedSaveKeepsTheTextTest extends TestCase
{
    /** @var array<string, array<string, list<class-string>>> */
    private array $discovered = [];

    private mixed $assets = null;

    private OrmManager $orm;

    private SeoStore $seo;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(
            'CREATE TABLE cms_content_seo (
                id TEXT PRIMARY KEY, tenant_id TEXT, ref TEXT NOT NULL, editor_id TEXT NOT NULL,
                title TEXT NOT NULL DEFAULT "", description TEXT NOT NULL DEFAULT "",
                og_title TEXT NOT NULL DEFAULT "", og_description TEXT NOT NULL DEFAULT "",
                og_image TEXT NOT NULL DEFAULT "", json_ld TEXT NOT NULL DEFAULT "",
                canonical TEXT NOT NULL DEFAULT "", robots TEXT NOT NULL DEFAULT "",
                authored_json TEXT NOT NULL DEFAULT "[]", source_hash TEXT NOT NULL DEFAULT "",
                due_at TEXT, attempts INTEGER NOT NULL DEFAULT 0, last_error TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL
            )',
        );
        $this->seo = new SeoStore();
        (new \ReflectionProperty(SeoStore::class, 'orm'))->setValue($this->seo, $this->orm);
        $generated = $this->seo->get('stored:article')->withGenerated(['title' => 'A title a machine wrote'], 'hash-1');
        $this->seo->settle($generated, 'stored', 'hash-1');
        // It writes through to the resolver there is, so the one of the others is set aside first.
        $assets = new \ReflectionProperty(ModuleAssetRegistry::class, 'resolver');
        $this->assets = $assets->getValue();
        $assets->setValue(null, new ModuleAssetResolver());
        ModuleAssetRegistry::setModuleRegistry(new ModuleRegistry());
        (new ClassDiscovery())->findClassesWithAttribute(AsContentEditor::class);
        $caches = new \ReflectionProperty(ClassDiscovery::class, 'sharedAttributeCaches');
        $this->discovered = $caches->getValue();
        $caches->setValue(null, [ProjectRoot::get() => [AsContentEditor::class => [StoredArticle::class]]]);
        StoredArticle::$values = ['title' => 'Old title', 'day' => '2026-12-01', 'body' => '<div>Old text</div>'];
        StoredArticle::$refuses = null;
        StoredArticle::$moves = false;
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(ClassDiscovery::class, 'sharedAttributeCaches'))->setValue(null, $this->discovered);
        (new \ReflectionProperty(ModuleAssetRegistry::class, 'resolver'))->setValue(null, $this->assets);
    }

    /** @return array{state: string, unsaved: bool, title: string, body: string, day: string, search: string, notice: string} what the page says */
    private function saving(string $title, string $body, string $day = '2026-12-25', ?string $description = null): array
    {
        $answer = $this->answer('stored:article', $title, $body, $day, $description);
        self::assertSame(200, $answer->getStatusCode());
        $shown = new \DOMDocument();
        self::assertTrue(@$shown->loadHTML('<?xml encoding="UTF-8">' . $answer->getContent()));
        $find = new \DOMXPath($shown);
        $value = static fn (string $path): string => (string) $find->evaluate("string({$path})");
        self::assertSame(1, $find->query('//input[@name="title"]')->length, 'an empty title too has a field to fill in');

        return [
            'state' => $value('//span[@id="state"]/@data-state') . ': ' . $value('//span[@id="state"]'),
            'unsaved' => $find->query('//form[@data-editor and @data-unsaved]')->length === 1,
            'title' => $value('//input[@name="title"]/@value'),
            'body' => $value('//input[@name="body"]/@value'),
            'day' => $value('//input[@name="day"]/@value'),
            'search' => $value('//input[@name="seo[title]"]/@placeholder') . ': ' . $value('//textarea[@name="seo[description]"]'),
            'notice' => $value('//p[contains(@class, "notice")]'),
        ];
    }

    private function answer(string $ref, string $title, string $body, string $day = '2026-12-25', ?string $description = null): ResourceResponse
    {
        $page = new ContentEditorPage();
        (new \ReflectionProperty($page, 'seoStore'))->setValue($page, $this->seo);
        $graph = $this->createStub(GraphStoreInterface::class);
        // The site's map names the editor of a record that is gone.
        $graph->method('nodeByRef')->willReturnCallback(static fn (string $ref): ?Node => $ref === 'stored:gone' ? new Node('n1', NodeKind::Page, 'Gone', ['editor' => 'stored'], ref: $ref) : null);
        $handler = new ContentSaveHandler();
        foreach ([
            'graph' => $graph,
            'surfaces' => new ContentSurfaceRegistry(),
            'page' => $page,
            'answers' => new ContentAnswerPage(),
            'sanitizer' => new ContentHtmlSanitizer(),
            'seo' => $this->seo,
            'seoDrain' => new SeoDrain(),
        ] as $name => $service) {
            (new \ReflectionProperty($handler, $name))->setValue($handler, $service);
        }
        $payload = new ContentSavePayload();
        $payload->setRef($ref);
        $payload->setHttpRequest(new Request('POST', '/os/app/cms/save', [], [], [
            'title' => $title, 'body' => $body, 'day' => $day,
        ] + ($description === null ? [] : ['seo' => ['title' => '', 'description' => $description]]), [], []));

        return $handler->handle($payload, new ResourceResponse());
    }

    #[Test]
    public function an_empty_required_field_costs_nothing_that_was_typed(): void
    {
        $page = $this->saving('', '<div>An hour of writing</div>', description: 'For the search');

        self::assertSame([
            'state' => 'dirty: Unsaved changes',
            'unsaved' => true,
            'title' => '',
            'body' => '<div>An hour of writing</div>',
            'day' => '2026-12-25',
            'search' => 'A title a machine wrote: For the search',
            'notice' => 'Fill in the field “Title”.',
        ], $page);
        self::assertSame('Old title', StoredArticle::$values['title'], 'and nothing was stored');
    }

    #[Test]
    public function what_the_module_refuses_comes_back_as_it_was_typed(): void
    {
        StoredArticle::$refuses = new \InvalidArgumentException('This title is taken.');

        $page = $this->saving('  New title', '<div>New text <img src="https://elsewhere.example/a.png"></div>');

        self::assertSame(
            [true, '  New title', '<div>New text <img src="https://elsewhere.example/a.png"></div>', 'This title is taken.'],
            [$page['unsaved'], $page['title'], $page['body'], $page['notice']],
        );
    }

    #[Test]
    public function a_store_that_failed_leaves_the_text_to_try_again_with(): void
    {
        StoredArticle::$refuses = new \RuntimeException('The database has gone away.');

        $page = $this->saving('New title', '<div>New text</div>');

        self::assertSame(
            [true, 'New title', '<div>New text</div>', 'Could not save. Try again.'],
            [$page['unsaved'], $page['title'], $page['body'], $page['notice']],
        );
    }

    #[Test]
    public function a_text_over_the_limit_can_still_be_made_shorter(): void
    {
        $long = '<div>' . str_repeat('Довго. ', 20_000) . '</div>';

        $page = $this->saving('New title', $long);

        self::assertSame(
            [true, $long, 'The text is too large: 235 KB, and at most 195 KB is allowed. Split it into several records.'],
            [$page['unsaved'], $page['body'], $page['notice']],
        );
    }

    #[Test]
    public function a_date_that_is_none_is_shown_to_be_corrected(): void
    {
        $page = $this->saving('New title', '<div>New text</div>', '2026-02-31');

        self::assertSame([true, '2026-02-31', '<div>New text</div>'], [$page['unsaved'], $page['day'], $page['body']]);
    }

    /** Stored, the record says what it holds: here the module put the title in order. */
    #[Test]
    public function a_save_that_worked_shows_the_record(): void
    {
        self::assertSame([
            'state' => 'clean: Saved',
            'unsaved' => false,
            'title' => 'New title',
            'body' => '<div>New text</div>',
            'day' => '2026-12-25',
            'search' => 'A title a machine wrote: For the search',
            'notice' => 'Saved.',
        ], $this->saving('  New   title ', '<div>New text</div>', description: 'For the search'));
    }

    /** The page that has the text learns by the status that nothing was stored (js/content-shell.js), whatever the words. */
    #[Test]
    #[TestWith(['stored:gone'])] // its module has it no more
    #[TestWith(['nobody:s'])] // and this one no module knows
    public function a_record_that_is_not_there_is_not_found(string $ref): void
    {
        $answer = $this->answer($ref, 'New title', '<div>New text</div>');

        self::assertSame(404, $answer->getStatusCode());
        self::assertStringContainsString("Nothing to open for “{$ref}”.", $answer->getContent());
        self::assertSame('Old title', StoredArticle::$values['title']);
    }

    /** A module may keep a record under another name than it was opened with: what was stored is shown, not that it is gone. */
    #[Test]
    public function a_record_that_moved_with_the_save_is_shown_as_it_was_stored(): void
    {
        StoredArticle::$moves = true;

        self::assertSame([
            'state' => 'clean: Saved',
            'unsaved' => false,
            'title' => '  New title',
            'body' => '<div>New text</div>',
            'day' => '2026-12-25',
            'search' => 'A title a machine wrote: For the search',
            'notice' => 'Saved.',
        ], $this->saving('  New title', '<div>New text<script>alert(1)</script></div>', description: 'For the search'));
    }

    /** The two are stored one after the other: the text is safe, and what is said about it for the search is here only. */
    #[Test]
    #[TestWith(['CREATE TRIGGER full BEFORE UPDATE ON cms_content_seo BEGIN SELECT RAISE(ABORT, "No room."); END', 'A title a machine wrote: '])]
    #[TestWith(['DROP TABLE cms_content_seo', ': '])] // nor can it be read for the page
    public function metadata_that_was_not_stored_stays_on_the_page_of_the_text_that_was(string $failure, string $suggested): void
    {
        $this->orm->getAdapter()->execute($failure);

        self::assertSame([
            'state' => 'dirty: Unsaved changes',
            'unsaved' => true,
            'title' => 'New title',
            'body' => '<div>New text</div>',
            'day' => '2026-12-25',
            'search' => $suggested . 'For the search',
            'notice' => 'The text was saved, but the search metadata was not. Save again.',
        ], $this->saving('  New   title ', '<div>New text</div>', description: 'For the search'));
    }

    /** The queues follow a save and are no part of it: with the metadata stored, nothing here is unsaved. */
    #[Test]
    public function a_queue_that_failed_is_not_said_to_be_the_metadata(): void
    {
        $this->orm->getAdapter()->execute(
            'CREATE TRIGGER full BEFORE UPDATE ON cms_content_seo WHEN NEW.due_at IS NOT NULL'
            . ' BEGIN SELECT RAISE(ABORT, "No room."); END',
        );

        $page = $this->saving('New title', '<div>New text</div>', description: 'For the search');

        self::assertSame([
            false,
            'A title a machine wrote: For the search',
            'The text was saved, but its automatic translation or search metadata was not queued. Save again.',
        ], [$page['unsaved'], $page['search'], $page['notice']]);
        self::assertSame('For the search', $this->seo->get('stored:article')->description);
    }
}

/**
 * One article, kept for the length of a test. It puts a title's blanks in order, as a real module may.
 * It has no attribute: setUp() names it as the only editor there is, and the reference in docs would
 * show this class as the example of one.
 */
final class StoredArticle implements ContentEditorInterface
{
    /** @var array<string, string> */
    public static array $values = [];

    public static ?\Throwable $refuses = null;

    /** Whether a save gives the record another ref than it was saved under. */
    public static bool $moves = false;

    private bool $moved = false;

    public function editorId(): string
    {
        return 'stored';
    }

    public function load(string $ref): ?ContentDraft
    {
        if ($this->moved || $ref !== 'stored:article') {
            return null;
        }

        return new ContentDraft($ref, self::$values['title'], [
            ContentField::line('title', 'Title', self::$values['title'], true),
            ContentField::html('body', 'Text', self::$values['body'], true),
            ContentField::date('day', 'Day', self::$values['day']),
        ]);
    }

    public function save(string $ref, array $values): void
    {
        if (self::$refuses !== null) {
            throw self::$refuses;
        }
        self::$values = ['title' => (string) preg_replace('/\s+/', ' ', trim($values['title']))] + $values;
        $this->moved = self::$moves;
    }
}
