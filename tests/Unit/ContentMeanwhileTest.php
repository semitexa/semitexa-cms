<?php

declare(strict_types=1);

namespace Semitexa\Cms\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Cms\Application\Payload\Request\ContentSavePayload;
use Semitexa\Cms\Application\Service\ContentBlockCodec;
use Semitexa\Cms\Application\Service\ContentHtmlSanitizer;
use Semitexa\Cms\Application\Service\ContentMeanwhile;
use Semitexa\Cms\Domain\Model\ContentBlock;
use Semitexa\Cms\Domain\Model\ContentDraft;
use Semitexa\Cms\Domain\Model\ContentField;
use Semitexa\Cms\Domain\Model\ContentMarks;
use Semitexa\Core\Request;

/** What an author is shown of the text that somebody saved while they were writing theirs. */
final class ContentMeanwhileTest extends TestCase
{
    /** @param array<string, string> $values */
    private static function draft(array $values): ContentDraft
    {
        return new ContentDraft('demo:1', 'Demo', [
            ContentField::line('title', 'Title <1>', $values['title'] ?? ''),
            ContentField::text('note', 'Note', $values['note'] ?? ''),
            ContentField::html('body', 'Text', $values['body'] ?? ''),
            ContentField::image('cover', 'Cover', $values['cover'] ?? ''),
            ContentField::date('day', 'Day', $values['day'] ?? ''),
            ContentField::blocks('page', 'Page', $values['page'] ?? ''),
        ]);
    }

    /** Each kind as a page shows it, and nothing in it runs: a module may have stored what never went by the editor. */
    #[Test]
    public function each_kind_of_field_is_shown_as_what_it_is(): void
    {
        $theirs = self::draft([
            'title' => '<b>Theirs</b>',
            'note' => "One\nTwo & three",
            'body' => '<div>A <strong>text</strong><img src="/os/app/cms/media/a1" onerror="alert(1)"><script>alert(2)</script></div>',
            'cover' => 'a/2',
            'page' => new ContentBlockCodec()->encode([ContentBlock::text('<div>A passage<script>alert(3)</script></div>'), ContentBlock::image('a3', 'A cat')]),
        ]);
        $meanwhile = ContentMeanwhile::between(ContentMarks::of(self::draft(['day' => '2026-12-26']), null), $theirs, null, ContentMarks::of(self::draft(['day' => '2026-12-27']), null));

        self::assertNotNull($meanwhile);
        self::assertSame('Not saved: the record has changed since you opened this page (Title <1>, Note, Text, Cover, Day, Page). What you typed is still here.', $meanwhile->said());
        self::assertSame(
            '<details><summary>Show what is there now</summary><dl>'
            . '<dt>Title &lt;1&gt;</dt><dd>&lt;b&gt;Theirs&lt;/b&gt;</dd>'
            . "<dt>Note</dt><dd>One\nTwo &amp; three</dd>"
            . '<dt>Text</dt><dd class="drawn"><div>A <strong>text</strong><img src="/os/app/cms/media/a1" /></div></dd>'
            . '<dt>Cover</dt><dd class="drawn"><img src="/os/app/cms/media/a%2F2" alt=""></dd>'
            . '<dt>Day</dt><dd>(empty)</dd>'
            . '<dt>Page</dt><dd class="drawn"><div>A passage</div><figure class="cms-block" data-align="left" data-size="full"><img src="/os/app/cms/media/a3" alt="A cat"></figure></dd>'
            . '</dl></details><p>The button replaces what is there now with what is on your page, even in a field you did not change. To keep both, first copy what you need into this page.</p>'
            . '<button class="ghost" type="submit" name="_over" value="' . htmlspecialchars(ContentMarks::of($theirs, null)->toString(), ENT_QUOTES) . '">Replace with mine</button>',
            $meanwhile->choice(new ContentHtmlSanitizer()),
        );
    }

    #[Test]
    public function what_was_taken_out_there_is_said_to_be_empty(): void
    {
        $was = self::draft(['title' => 'One', 'note' => 'Two', 'body' => '<div>Three</div>', 'cover' => 'a4', 'day' => '2026-12-26', 'page' => '<div>Five</div>']);
        $choice = ContentMeanwhile::between(
            ContentMarks::of($was, null),
            self::draft(['page' => new ContentBlockCodec()->encode([ContentBlock::text('')])]),
            null,
            ContentMarks::of($was, null),
        )?->choice(new ContentHtmlSanitizer());

        self::assertSame(1, preg_match('~<dl>(.+)</dl>~', (string) $choice, $list));
        self::assertSame('Title <1>|(empty)|Note|(empty)|Text|(empty)|Cover|(empty)|Day|(empty)|Page|(empty)', html_entity_decode(implode('|', array_filter(preg_split('~<[^>]+>~', $list[1]) ?: []))));
        self::assertStringNotContainsString('<img', $list[1]);
    }

    /** Else the author would put theirs over it as over nothing. */
    #[Test]
    public function what_cannot_be_shown_is_not_said_to_be_empty(): void
    {
        $newer = '{"format":"semitexa.cms.blocks/v1","blocks":[{"kind":"video","payload":"<div>Hi</div>"}]}';
        self::assertTrue(new ContentBlockCodec()->isUnreadableDocument($newer));
        $was = self::draft(['title' => 'One']);
        $theirs = self::draft(['title' => 'One', 'body' => '<script>alert(1)</script>', 'page' => $newer]);
        $choice = ContentMeanwhile::between(ContentMarks::of($was, null), $theirs, null, ContentMarks::of(self::draft(['body' => '<div>Mine</div>', 'page' => '<div>Mine</div>']), null))?->choice(new ContentHtmlSanitizer());

        self::assertStringContainsString(
            '<dl><dt>Text</dt><dd class="drawn">(something this page cannot show)</dd><dt>Page</dt><dd class="drawn">(something this page cannot show)</dd></dl>',
            (string) $choice,
        );
    }

    #[Test]
    public function a_record_nobody_touched_is_no_question(): void
    {
        $record = self::draft(['title' => 'One', 'day' => '2026-12-26']);

        self::assertNull(ContentMeanwhile::between(ContentMarks::of($record, null), $record, null, ContentMarks::of(self::draft(['title' => 'Two']), null)));
    }

    /** A module that trims a line, or ends its lines in its own way, has changed nothing. */
    #[Test]
    public function blanks_around_a_text_and_the_way_its_lines_end_are_no_change(): void
    {
        $page = ContentMarks::of(self::draft(['title' => " One\t", 'note' => "Two\r\nthree\rfour\n"]), null);
        $between = static fn (string $note): ?ContentMeanwhile => ContentMeanwhile::between($page, self::draft(['title' => 'One', 'note' => $note]), null, $page);

        self::assertNull($between("Two\nthree\nfour"));
        self::assertStringContainsString('(Note)', (string) $between("Two\n three\nfour")?->said());
        self::assertStringContainsString('(Note)', (string) $between('Two three four')?->said());
    }

    /** A page sends it as one field of the form, and no module gets it as a field of its own. */
    #[Test]
    public function what_the_page_was_shown_comes_back_as_it_was_and_to_nobody_else(): void
    {
        $marks = ContentMarks::of(self::draft(['title' => 'Назва "1"', 'note' => 'x']), null)->toString();
        $payload = new ContentSavePayload();
        $payload->setHttpRequest(new Request('POST', '/os/app/cms/save', [], [], ['title' => 'Mine', ContentSavePayload::SHOWN => $marks, ContentSavePayload::OVER => '{"title":"1"}'], [], []));

        self::assertSame(['title' => 'Mine'], $payload->submittedValues());
        self::assertSame([$marks, '{"title":"1"}'], [$payload->shown(), $payload->over()]);
        self::assertSame($marks, ContentMarks::read($marks)->toString());
        self::assertSame(['title', 'note', 'body', 'cover', 'day', 'page'], array_keys((array) json_decode($marks, true)), 'an empty field too: without a mark it is one the page did not know');
    }
}
