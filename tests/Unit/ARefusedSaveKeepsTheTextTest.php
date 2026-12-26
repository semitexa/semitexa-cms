<?php

declare(strict_types=1);

namespace Semitexa\Cms\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Cms\Application\Handler\PayloadHandler\ContentSaveHandler;
use Semitexa\Cms\Application\Payload\Request\ContentSavePayload;
use Semitexa\Cms\Application\Service\ContentAnswerPage;
use Semitexa\Cms\Application\Service\ContentBlockCodec;
use Semitexa\Cms\Application\Service\ContentEditorPage;
use Semitexa\Cms\Application\Service\ContentHtmlSanitizer;
use Semitexa\Cms\Application\Service\ContentSurfaceRegistry;
use Semitexa\Cms\Application\Service\SeoDrain;
use Semitexa\Cms\Application\Service\SeoStore;
use Semitexa\Cms\Attribute\AsContentEditor;
use Semitexa\Cms\Domain\Contract\ContentEditorInterface;
use Semitexa\Cms\Domain\Model\ContentBlock;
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
 *
 * Nor is a save that worked a reason to lose what somebody else wrote: a page opened before theirs posts
 * its old fields too, and used to put them over the new ones, under the same "Saved".
 */
final class ARefusedSaveKeepsTheTextTest extends TestCase
{
    private const CHANGED = 'Not saved: the record has changed since you opened this page (Text).';

    /** @var array<string, array<string, list<class-string>>> */
    private array $discovered = [];

    private mixed $assets = null;

    private OrmManager $orm;

    private SeoStore $seo;

    /** What the page of the last answer says its text was made of, and what its button names. */
    private string $shown = '';

    private string $over = '';

    /** The marks of what has just been stored from it, beside those of what is there. */
    private string $own = '';

    private const BUTTON = 'The button replaces what is there now with what is on your page, even in a field you did not change. '
        . 'To keep both, first copy what you need into this page.Replace with mine';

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
        StoredArticle::$meanwhile = null;
        StoredArticle::$body = ContentField::HTML;
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(ClassDiscovery::class, 'sharedAttributeCaches'))->setValue(null, $this->discovered);
        (new \ReflectionProperty(ModuleAssetRegistry::class, 'resolver'))->setValue(null, $this->assets);
    }

    /** @return array{state: string, unsaved: bool, title: string, body: string, day: string, search: string, notice: string} what the page says */
    private function saving(string $title, string $body, string $day = '2026-12-25', ?string $description = null, ?string $shown = null, string $over = ''): array
    {
        $answer = $this->answer('stored:article', $title, $body, $day, $description, $shown, $over);
        self::assertSame(200, $answer->getStatusCode());
        $shown = new \DOMDocument();
        self::assertTrue(@$shown->loadHTML('<?xml encoding="UTF-8">' . $answer->getContent()));
        $find = new \DOMXPath($shown);
        $value = static fn (string $path): string => (string) $find->evaluate("string({$path})");
        self::assertSame(1, $find->query('//input[@name="title"]')->length, 'an empty title too has a field to fill in');
        $this->shown = $value('//form/input[@name="_shown"]/@value');
        $this->own = $value('//form/input[@name="_shown"]/@data-own');
        $this->over = $value('//form/div[contains(@class, "notice")]/button[@type="submit" and @name="_over"]/@value');

        return [
            'state' => $value('//span[@id="state"]/@data-state') . ': ' . $value('//span[@id="state"]'),
            'unsaved' => $find->query('//form[@data-editor and @data-unsaved]')->length === 1,
            'title' => $value('//input[@name="title"]/@value'),
            'body' => $value('//input[@name="body"]/@value'),
            'day' => $value('//input[@name="day"]/@value'),
            'search' => $value('//input[@name="seo[title]"]/@placeholder') . ': ' . $value('//textarea[@name="seo[description]"]'),
            'notice' => $value('//form/*[contains(@class, "notice")]'),
        ];
    }

    private function page(): ContentEditorPage
    {
        $page = new ContentEditorPage();
        (new \ReflectionProperty($page, 'seoStore'))->setValue($page, $this->seo);

        return $page;
    }

    /** What a page somebody opens now says it was made of. */
    private function opened(): string
    {
        $record = (new StoredArticle())->load('stored:article');
        self::assertNotNull($record);
        self::assertSame(1, preg_match('/<input type="hidden" name="_shown" value="([^"]+)"( data-own="[^"]*")?>/', $this->page()->render($record, 'token'), $m));
        $this->own = $m[2] ?? '';

        return html_entity_decode($m[1], ENT_QUOTES);
    }

    private function answer(string $ref, string $title, string $body, string $day = '2026-12-25', ?string $description = null, ?string $shown = null, string $over = ''): ResourceResponse
    {
        $graph = $this->createStub(GraphStoreInterface::class);
        // The site's map names the editor of a record that is gone.
        $graph->method('nodeByRef')->willReturnCallback(static fn (string $ref): ?Node => $ref === 'stored:gone' ? new Node('n1', NodeKind::Page, 'Gone', ['editor' => 'stored'], ref: $ref) : null);
        $handler = new ContentSaveHandler();
        foreach ([
            'graph' => $graph,
            'surfaces' => new ContentSurfaceRegistry(),
            'page' => $this->page(),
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
        ] + ($description === null ? [] : ['seo' => ['title' => '', 'description' => $description]])
          + ($shown === null ? [] : [ContentSavePayload::SHOWN => $shown])
          + ($over === '' ? [] : [ContentSavePayload::OVER => $over]), [], []));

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

    #[Test]
    public function a_save_from_an_older_page_takes_nothing_back(): void
    {
        $mine = $this->opened();
        self::assertSame('Saved.', $this->saving('Old title', '<div>Theirs, <strong>newer</strong></div>', '2026-12-01', shown: $mine)['notice']);

        $page = $this->saving('My title', '<div>Mine</div>', '2026-12-01', 'For the search', $mine);

        self::assertSame([
            'state' => 'dirty: Unsaved changes',
            'unsaved' => true,
            'title' => 'My title',
            'body' => '<div>Mine</div>',
            'day' => '2026-12-01',
            'search' => 'A title a machine wrote: For the search',
            'notice' => 'Not saved: the record has changed since you opened this page (Text). What you typed is still here.'
                . 'Show what is there nowTextTheirs, newer' . self::BUTTON,
        ], $page);
        self::assertSame(['Old title', '<div>Theirs, <strong>newer</strong></div>', '2026-12-01'], self::stored());
        self::assertSame('', $this->seo->get('stored:article')->description, 'nor what is said of it for the search');
        self::assertSame($mine, $this->shown, 'Save pressed once more says the same, and is refused the same');
    }

    #[Test]
    public function the_author_may_put_theirs_in_its_place_and_is_asked_again_when_it_changed_once_more(): void
    {
        $mine = $this->opened();
        $this->saving('Old title', '<div>Theirs</div>', '2026-12-01');
        $this->saving('My title', '<div>Mine</div>', '2026-12-01', shown: $mine);
        $told = $this->over;
        $this->saving('A third title', '<div>Theirs</div>', '2026-12-01');

        $page = $this->saving('My title', '<div>Mine</div>', '2026-12-01', shown: $mine, over: $told);
        self::assertSame(
            'Not saved: the record has changed since you opened this page (Title). What you typed is still here.'
            . 'Show what is there nowTitleA third title' . self::BUTTON,
            $page['notice'],
        );
        self::assertSame(['A third title', '<div>Theirs</div>', '2026-12-01'], self::stored());

        $page = $this->saving('My title', '<div>Mine</div>', '2026-12-01', shown: $mine, over: $this->over);
        self::assertSame([false, 'Saved.', ''], [$page['unsaved'], $page['notice'], $this->over]);
        self::assertSame(['My title', '<div>Mine</div>', '2026-12-01'], self::stored());
    }

    /** Each answer says what the record is now, as the module left it: here the title loses its blanks. */
    #[Test]
    public function one_page_saves_as_often_as_it_likes(): void
    {
        $this->shown = $this->opened();
        foreach ([['  First   title ', 'Mine'], ['Second title', ''], ['Second title', 'Mine again'], ['', 'Mine again'], ['Third title', 'Mine again']] as [$title, $description]) {
            $page = $this->saving($title, "<div>Text of {$title}</div>", description: $description, shown: $this->shown);
            self::assertSame($title === '' ? 'Fill in the field “Title”.' : 'Saved.', $page['notice']);
        }
        self::assertSame(['Third title', '<div>Text of Third title</div>', '2026-12-25'], self::stored());
        self::assertSame('Mine again', $this->seo->get('stored:article')->description);
    }

    /** The text was stored and its metadata was not: that is this page's own save, and no reason to refuse the next one. */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function half_a_save_does_not_stand_in_the_way_of_the_rest(bool $typedOn): void
    {
        $this->shown = $this->opened();
        $this->orm->getAdapter()->execute('CREATE TRIGGER full BEFORE UPDATE ON cms_content_seo BEGIN SELECT RAISE(ABORT, "No room."); END');
        $page = $this->saving('New title', '<div>New text</div>', description: 'For the search', shown: $this->shown);
        self::assertSame([true, 'The text was saved, but the search metadata was not. Save again.'], [$page['unsaved'], $page['notice']]);
        $this->orm->getAdapter()->execute('DROP TRIGGER full');
        [$marks, $description] = $typedOn ? [$this->own, 'For the search, longer'] : [$this->shown, 'For the search'];

        self::assertSame('Saved.', $this->saving('New title', '<div>New text</div>', description: $description, shown: $marks)['notice']);
        self::assertSame($description, $this->seo->get('stored:article')->description);
    }

    /** The answer of that save could not say what the metadata is: what the page knew of it before still holds. */
    #[Test]
    public function metadata_that_could_not_be_read_for_once_is_what_it_was(): void
    {
        $this->seo->saveAuthored('stored:article', 'stored', ['description' => 'Mine']);
        $this->shown = $this->opened();
        $this->orm->getAdapter()->execute('ALTER TABLE cms_content_seo RENAME TO away');
        $this->saving('New title', '<div>New text</div>', description: 'Mine, newer', shown: $this->shown);
        $this->orm->getAdapter()->execute('ALTER TABLE away RENAME TO cms_content_seo');
        $after = $this->shown;

        self::assertSame('Saved.', $this->saving('New title', '<div>New text</div>', description: 'Mine, newer', shown: $after)['notice']);
        self::assertSame('Mine, newer', $this->seo->get('stored:article')->description);

        $this->seo->saveAuthored('stored:article', 'stored', ['description' => 'Theirs']);
        self::assertStringContainsString('(Description in search results)', $this->saving('New title', '<div>New text</div>', description: 'Mine, newer', shown: $after)['notice']);
        self::assertSame('Theirs', $this->seo->get('stored:article')->description);
    }

    /** A save that was refused for its own sake says nothing of the record: what the page was shown is still the old one. */
    #[Test]
    public function an_older_page_stays_one_until_its_text_is_stored(): void
    {
        $mine = $this->opened();
        $this->saving('Old title', '<div>Theirs</div>', '2026-12-01');

        self::assertSame('Fill in the field “Title”.', $this->saving('', '<div>Mine</div>', '2026-12-01', shown: $mine)['notice']);
        self::assertSame([$mine, ''], [$this->shown, $this->over]);
        self::assertStringStartsWith('Not saved: ', $this->saving('Mine', '<div>Mine</div>', '2026-12-01', shown: $this->shown)['notice']);

        // The button is for the save it sends. Where that one is refused, the next has to ask again.
        self::assertSame('Fill in the field “Title”.', $this->saving('', '<div>Mine</div>', '2026-12-01', shown: $mine, over: $this->over)['notice']);
        self::assertSame([$mine, ''], [$this->shown, $this->over]);
    }

    /** The generator writes ten minutes after a save, while the author is still at it. The box it is suggested in is empty. */
    #[Test]
    public function what_a_machine_wrote_meanwhile_is_nobody_s_save(): void
    {
        $mine = $this->opened();
        $this->seo->settle($this->seo->get('stored:article')->withGenerated(['title' => 'A newer title of a machine', 'description' => 'And a description'], 'hash-2'), 'stored', 'hash-2');

        $page = $this->saving('My title', '<div>Mine</div>', description: '', shown: $mine);

        self::assertSame(['Saved.', 'A newer title of a machine: '], [$page['notice'], $page['search']]);
        self::assertSame('And a description', $this->seo->get('stored:article')->description);
    }

    /**
     * An empty box means "suggest something" once a person owns the field, and it was drawn when nobody did.
     *
     * @param array<string, string> $before
     * @param array<string, string> $theirs
     */
    #[Test]
    #[DataProvider('metadata')]
    public function metadata_saved_meanwhile_is_somebody_s(array $before, array $theirs, string $mine, string $there): void
    {
        $this->seo->saveAuthored('stored:article', 'stored', $before);
        $shown = $this->opened();
        $this->seo->saveAuthored('stored:article', 'stored', $theirs);

        $page = $this->saving('Old title', '<div>Old text</div>', '2026-12-01', $mine, $shown);
        self::assertSame(
            'Not saved: the record has changed since you opened this page (Description in search results). What you typed is still here.'
            . 'Show what is there nowDescription in search results' . $there . self::BUTTON,
            $page['notice'],
        );
        self::assertSame($theirs['description'], $this->seo->get('stored:article')->description);

        self::assertSame('Saved.', $this->saving('Old title', '<div>Old text</div>', '2026-12-01', $mine, $shown, $this->over)['notice']);
        self::assertSame($mine, $this->seo->get('stored:article')->description);
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>, string, string}> */
    public static function metadata(): iterable
    {
        yield 'written there, an empty box here' => [[], ['description' => 'Theirs'], '', 'Theirs'];
        yield 'given back there, still written here' => [['description' => 'Mine'], ['description' => ''], 'Mine', '(empty)'];
        yield 'written on both sides' => [[], ['description' => 'Theirs'], 'Mine', 'Theirs'];
    }

    /** What both have is no question, and neither is what only this page changed. */
    #[Test]
    public function the_same_words_from_two_pages_are_one_text(): void
    {
        $mine = $this->opened();
        $this->saving('Old title', '<div>The same</div>', '2026-12-01');

        self::assertSame('Saved.', $this->saving('My title', '<div>The same</div>', '2026-12-01', shown: $mine)['notice']);
        self::assertSame(['My title', '<div>The same</div>', '2026-12-01'], self::stored());
    }

    /** A module that took a text over from elsewhere has it in its own spelling. Sent as it is there, or stored as it is there, it is no question. */
    #[Test]
    #[TestWith(['<div>The same<br>text</div>', '<div>The same<br>text</div>'])]
    #[TestWith(['<div>The same<br />text</div>', '<div>The same<script>alert(1)</script><br>text</div>'])]
    public function a_text_that_is_there_already_is_no_question_in_either_spelling(string $there, string $sent): void
    {
        $mine = $this->opened();
        StoredArticle::$values['body'] = $there;

        self::assertSame('Saved.', $this->saving('Old title', $sent, '2026-12-01', shown: $mine)['notice']);
    }

    /** It is a yes to what the notice showed. What else is new there, its author has not heard of. */
    #[Test]
    public function the_button_goes_over_nothing_it_was_not_shown_for(): void
    {
        $mine = $this->opened();
        $this->saving('Old title', '<div>Theirs</div>', '2026-12-24', 'Theirs');
        // For once the metadata cannot be looked at, and the day is the one this page has just been given too.
        $this->orm->getAdapter()->execute('ALTER TABLE cms_content_seo RENAME TO away');
        self::assertStringContainsString('(Text)', $this->saving('Old title', '<div>Mine</div>', '2026-12-24', 'Mine', $mine)['notice']);
        $this->orm->getAdapter()->execute('ALTER TABLE away RENAME TO cms_content_seo');

        $page = $this->saving('Old title', '<div>Mine</div>', '2026-12-23', 'Mine', $mine, $this->over);
        self::assertStringContainsString('(Day, Description in search results)', $page['notice']);
        self::assertSame(['Old title', '<div>Theirs</div>', '2026-12-24'], self::stored());
        self::assertSame('Theirs', $this->seo->get('stored:article')->description);

        // Asked about the rest, the author says yes to all three.
        self::assertSame('Saved.', $this->saving('Old title', '<div>Mine</div>', '2026-12-23', 'Mine', $mine, $this->over)['notice']);
        self::assertSame(['Old title', '<div>Mine</div>', '2026-12-23'], self::stored());
        self::assertSame('Mine', $this->seo->get('stored:article')->description);
    }

    /**
     * Another page may save after this one is stored and before the record is looked at for the answer. The page that
     * then shows theirs is made of it, and one that was typed on, and keeps its own text, is made of its own.
     */
    #[Test]
    public function what_was_stored_from_here_is_told_apart_from_what_is_there(): void
    {
        $this->shown = $this->opened();
        self::assertSame('', $this->own, 'a page that is opened has stored nothing');
        StoredArticle::$meanwhile = static function (): void { StoredArticle::$values['body'] = '<div>Theirs</div>'; };
        $page = $this->saving(' My  title', '<div>Mine</div>', description: 'For the search', shown: $this->shown);
        StoredArticle::$meanwhile = null;

        self::assertSame(['Saved.', 'My title', '<div>Theirs</div>'], [$page['notice'], $page['title'], $page['body']]);
        [$there, $own] = [(array) json_decode($this->shown, true), (array) json_decode($this->own, true)];
        ksort($there);
        ksort($own);
        self::assertSame(array_keys($there), array_keys($own));
        self::assertSame(['body'], array_keys(array_diff_assoc($own, $there)), 'the title is this page\'s, though the module writes it in its own way');

        [$there, $own] = [$this->shown, $this->own];
        self::assertStringContainsString('(Text)', $this->saving('My title', '<div>Mine, longer</div>', shown: $own)['notice']);
        self::assertSame('', $this->own, 'nor has one that is refused');
        self::assertSame('<div>Theirs</div>', StoredArticle::$values['body']);
        self::assertSame('Saved.', $this->saving('My title', '<div>Theirs, longer</div>', description: 'For the search', shown: $there)['notice']);
    }

    /**
     * Else an author who typed on while a save was on its way is asked about a change that nobody made.
     *
     * @param non-empty-string $notice
     */
    #[Test]
    #[TestWith(["<div>One<br>two  <a href=\"/mine\" rel=\"nofollow\" target=\"_blank\">link</a>\n <img src=\"/os/app/cms/media/mine\" loading=\"lazy\" decoding=\"async\"></div>\n", 'Saved.'])]
    #[TestWith(['<div>One<br />two <a href="/mine">link</a><img src="/os/app/cms/media/mine" /><img src="/os/app/cms/media/theirs" /></div>', self::CHANGED])]
    #[TestWith(['<div>One<br />two <a href="/mine">link</a><img src="/os/app/cms/media/theirs" /></div>', self::CHANGED])]
    #[TestWith(['<div>One<br />two <a href="/mine">link</a><img src="/os/app/cms/media/mine" alt="Theirs" /></div>', self::CHANGED])]
    #[TestWith(['<div>One<br />two <a href="/theirs">link</a><img src="/os/app/cms/media/mine" /></div>', self::CHANGED])]
    #[TestWith(['<div>One<br />two <a href="/Mine">link</a><img src="/os/app/cms/media/mine" /></div>', self::CHANGED])]
    #[TestWith(['<div>One<br />two, theirs <a href="/mine">link</a><img src="/os/app/cms/media/mine" /></div>', self::CHANGED])]
    #[TestWith(['<div>One<br />TWO <a href="/mine">link</a><img src="/os/app/cms/media/mine" /></div>', self::CHANGED])]
    #[TestWith(['<div>One<br />two<a href="/mine">link</a><img src="/os/app/cms/media/mine" /></div>', self::CHANGED])]
    #[TestWith(['<div>One rel="me"<br />two <a href="/mine">link</a><img src="/os/app/cms/media/mine" /></div>', self::CHANGED])]
    #[TestWith(['<h1>One<br />two <a href="/mine">link</a><img src="/os/app/cms/media/mine" /></h1>', self::CHANGED])]
    public function what_the_module_writes_in_its_own_way_is_no_change_from_elsewhere(string $written, string $notice): void
    {
        $this->shown = $this->opened();
        StoredArticle::$meanwhile = static function () use ($written): void { StoredArticle::$values['body'] = $written; };
        $this->saving('My  title', '<div>One<br>two <a href="/mine">link</a><img src="/os/app/cms/media/mine"></div>', shown: $this->shown);
        StoredArticle::$meanwhile = null;

        self::assertStringStartsWith($notice, $this->saving('My  title x', '<div>One<br>two, and three</div>', shown: $this->own)['notice']);
    }

    /** In a line of plain text a tag is what somebody typed: no part of it is the module's to add. */
    #[Test]
    public function an_attribute_typed_in_a_plain_line_is_a_change_from_elsewhere(): void
    {
        $this->shown = $this->opened();
        StoredArticle::$meanwhile = static function (): void { StoredArticle::$values['title'] = 'See <a rel="b">x</a>'; };
        $this->saving('See  <a rel="a">x</a>', '<div>New text</div>', shown: $this->shown);
        StoredArticle::$meanwhile = null;

        self::assertStringContainsString('(Title)', $this->saving('See <a rel="a">x</a> too', '<div>New text</div>', shown: $this->own)['notice']);
        self::assertSame('See <a rel="b">x</a>', StoredArticle::$values['title']);
    }

    /** A document of blocks is text with escaped quotes. Where a link in it leads is as much of it as in any other. */
    #[Test]
    public function another_link_in_a_block_is_a_change_from_elsewhere(): void
    {
        $blocks = static fn (string $to): string => (new ContentBlockCodec())->encode([ContentBlock::text('<div><a href="' . $to . '">link</a></div>')]);
        StoredArticle::$body = ContentField::BLOCKS;
        StoredArticle::$values['body'] = $blocks('/old');
        $this->shown = $this->opened();
        StoredArticle::$meanwhile = static function () use ($blocks): void { StoredArticle::$values['body'] = $blocks('/theirs'); };
        $this->saving('My title', $blocks('/mine'), shown: $this->shown);
        StoredArticle::$meanwhile = null;

        self::assertStringContainsString('(Text)', $this->saving('My title', $blocks('/mine-again'), shown: $this->own)['notice']);
        self::assertSame($blocks('/theirs'), StoredArticle::$values['body']);
    }

    /**
     * The page reads the metadata it shows itself. What it could show, when nothing else in the save could be read, is
     * what its author has seen: a change of that is news to them.
     */
    #[Test]
    public function metadata_first_seen_with_an_answer_is_known_from_then_on(): void
    {
        $this->orm->getAdapter()->execute('ALTER TABLE cms_content_seo RENAME TO away');
        $this->shown = $this->opened();
        self::assertSame(['title', 'body', 'day'], array_keys((array) json_decode($this->shown, true)), 'its boxes are not on the page');
        $this->orm->getAdapter()->execute('ALTER TABLE away RENAME TO cms_content_seo');
        $refused = $this->saving('', '<div>New text</div>', shown: $this->shown);
        self::assertSame(['Fill in the field “Title”.', 'A title a machine wrote: '], [$refused['notice'], $refused['search']]);

        $this->seo->saveAuthored('stored:article', 'stored', ['description' => 'Theirs']);
        self::assertStringContainsString('(Description in search results)', $this->saving('New title', '<div>New text</div>', description: '', shown: $this->shown)['notice']);
        self::assertSame('Theirs', $this->seo->get('stored:article')->description);
    }

    /** Metadata that was not stored is this page's alone. What another page has stored of it since is still news, to either. */
    #[Test]
    public function metadata_that_was_not_stored_is_made_of_what_the_page_knew(): void
    {
        $this->shown = $this->opened();
        StoredArticle::$meanwhile = function (): void {
            $this->seo->saveAuthored('stored:article', 'stored', ['description' => 'Theirs']);
            $this->orm->getAdapter()->execute('CREATE TRIGGER full BEFORE UPDATE ON cms_content_seo BEGIN SELECT RAISE(ABORT, "No room."); END');
        };
        $page = $this->saving('New title', '<div>New text</div>', description: 'Mine', shown: $this->shown);
        StoredArticle::$meanwhile = null;
        $this->orm->getAdapter()->execute('DROP TRIGGER full');

        self::assertSame('The text was saved, but the search metadata was not. Save again.', $page['notice']);
        foreach ([$this->shown, $this->own] as $marks) {
            self::assertStringContainsString('(Description in search results)', $this->saving('New title', '<div>New text</div>', description: 'Mine', shown: $marks)['notice']);
        }
        self::assertSame('Theirs', $this->seo->get('stored:article')->description);
    }

    /** The author said yes to what was there. That holds until it is done, and not for what came later. */
    #[Test]
    public function a_yes_whose_metadata_was_not_stored_is_not_asked_for_again(): void
    {
        $mine = $this->opened();
        $this->seo->saveAuthored('stored:article', 'stored', ['description' => 'Theirs']);
        $this->saving('New title', '<div>New text</div>', description: 'Mine', shown: $mine);
        $this->orm->getAdapter()->execute('CREATE TRIGGER full BEFORE UPDATE ON cms_content_seo BEGIN SELECT RAISE(ABORT, "No room."); END');
        $page = $this->saving('New title', '<div>New text</div>', description: 'Mine', shown: $mine, over: $this->over);
        $this->orm->getAdapter()->execute('DROP TRIGGER full');
        self::assertSame('The text was saved, but the search metadata was not. Save again.', $page['notice']);

        self::assertSame('Saved.', $this->saving('New title', '<div>New text</div>', description: 'Mine', shown: $this->shown)['notice']);
        self::assertSame('Mine', $this->seo->get('stored:article')->description);
    }

    /** What could not be compared is not written: the text goes, and the metadata stays on the page. */
    #[Test]
    public function metadata_nobody_could_look_at_is_not_written_over(): void
    {
        $shown = $this->opened();
        $this->seo->saveAuthored('stored:article', 'stored', ['description' => 'Theirs']);
        $this->orm->getAdapter()->execute('ALTER TABLE cms_content_seo RENAME TO away');
        StoredArticle::$meanwhile = function (): void { $this->orm->getAdapter()->execute('ALTER TABLE away RENAME TO cms_content_seo'); };

        $page = $this->saving('New title', '<div>New text</div>', description: 'Mine', shown: $shown);
        StoredArticle::$meanwhile = null;

        self::assertSame(['The text was saved, but the search metadata was not. Save again.', true, 'New title'], [$page['notice'], $page['unsaved'], StoredArticle::$values['title']]);
        self::assertSame('Theirs', $this->seo->get('stored:article')->description);
        self::assertStringContainsString('(Description in search results)', $this->saving('New title', '<div>New text</div>', description: 'Mine', shown: $this->shown)['notice']);
    }

    /** A page from before this, and whoever posts without having had one: as ever. */
    #[Test]
    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['{'])]
    #[TestWith(['7'])]
    #[TestWith(['{"title":7,"body":[]}'])]
    public function a_save_that_does_not_say_what_it_was_shown_is_taken(?string $shown): void
    {
        self::assertSame('Saved.', $this->saving('My title', '<div>Mine</div>', shown: $shown)['notice']);
        self::assertSame(['My title', '<div>Mine</div>', '2026-12-25'], self::stored());
    }

    /** What is said for the search is no reason to keep the text away, where it cannot even be read. */
    #[Test]
    public function a_text_is_stored_where_its_metadata_cannot_be_read(): void
    {
        $this->seo->saveAuthored('stored:article', 'stored', ['description' => 'Mine']);
        $shown = $this->opened();
        $this->orm->getAdapter()->execute('DROP TABLE cms_content_seo');

        $page = $this->saving('My title', '<div>Mine</div>', description: 'Mine', shown: $shown);

        self::assertSame('The text was saved, but the search metadata was not. Save again.', $page['notice']);
        self::assertSame(['My title', '<div>Mine</div>', '2026-12-25'], self::stored());
    }

    /** @return array{string, string, string} title, text, day */
    private static function stored(): array
    {
        return [StoredArticle::$values['title'], StoredArticle::$values['body'], StoredArticle::$values['day']];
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

    /** What somebody else does as soon as a save is stored. */
    public static ?\Closure $meanwhile = null;

    /** The kind its text is of. */
    public static string $body = ContentField::HTML;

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
            self::$body === ContentField::BLOCKS ? ContentField::blocks('body', 'Text', self::$values['body'], true) : ContentField::html('body', 'Text', self::$values['body'], true),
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
        if (self::$meanwhile !== null) {
            (self::$meanwhile)();
        }
    }
}
