<?php

declare(strict_types=1);

namespace Semitexa\Cms\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Cms\Application\Service\ContentBlockCodec;
use Semitexa\Cms\Application\Service\ContentBlockRenderer;
use Semitexa\Cms\Application\Service\ContentBlocksControl;
use Semitexa\Cms\Application\Service\ContentHtmlSanitizer;
use Semitexa\Cms\Domain\Model\BlockLayout;

/**
 * Preserving an unreadable document is only worth anything if the SAVE keeps it.
 *
 * `decode()` already answered a document it could not read with the whole value
 * as one text block, so nothing vanished from the screen. Everything after it
 * then undid that: the sanitizer re-encoded the fallback block, writing the
 * document's own bytes as the payload of a fresh v1 text block, and the editor
 * did the same on submit. So a page written by a newer console was destroyed by
 * opening it in an older one and saving the TITLE — and the guarantee this
 * format advertises held only until someone used it.
 */
final class AnUnreadableDocumentSurvivesTheSaveTest extends TestCase
{
    /** A block this version has never heard of, inside a well-formed envelope. */
    private const FROM_A_NEWER_CONSOLE =
        '{"format":"semitexa.cms.blocks/v1","blocks":[{"kind":"video","payload":"<div>Hi</div>","src":"/v/1"}]}';

    #[Test]
    public function theCodecCallsItUnreadableRatherThanReinterpretingIt(): void
    {
        $codec = new ContentBlockCodec();

        self::assertTrue($codec->isUnreadableDocument(self::FROM_A_NEWER_CONSOLE));
        self::assertSame(self::FROM_A_NEWER_CONSOLE, $codec->decode(self::FROM_A_NEWER_CONSOLE)[0]->payload);
    }

    #[Test]
    public function theSanitizerReturnsItByteForByte(): void
    {
        $clean = (new ContentHtmlSanitizer())
            ->sanitizeValues(['body' => self::FROM_A_NEWER_CONSOLE], [], ['body']);

        self::assertSame(
            self::FROM_A_NEWER_CONSOLE,
            $clean->values['body'],
            'sanitising the fallback block stored the document inside a new one'
        );
    }

    /** What an author did in an editor over it was dropped by the save, and the page said Saved. */
    #[Test]
    public function thePageHasNoEditorOverItAndSendsItBackAsItIs(): void
    {
        // verify:accept-test-change the mark for the script is gone with the editor it kept from writing: there is nothing to edit now
        $newer = str_replace('Hi', 'Hi & </textarea><script>x()</script>', self::FROM_A_NEWER_CONSOLE);
        $page = \Dom\HTMLDocument::createFromString((new ContentBlocksControl())->render('body', $newer, ' required', 0, self::picker()), LIBXML_NOERROR);

        self::assertSame($newer, $page->querySelector('input[name="body"]')?->getAttribute('value'));
        self::assertStringContainsString('cannot be edited here', $page->querySelector('.blocks__kept')->textContent ?? '');
        self::assertSame($newer, $page->querySelector('.blocks__stored')?->textContent, 'shown as text');
        self::assertCount(0, $page->querySelectorAll('trix-editor, template, button, select, script, [data-blocks], [data-block]'));
    }

    #[Test]
    public function theStoredTextIsShownWithTheEmptyLinesItBeginsWith(): void
    {
        foreach (["\n", "\n\n", ''] as $before) {
            $newer = $before . self::FROM_A_NEWER_CONSOLE;
            $page = \Dom\HTMLDocument::createFromString((new ContentBlocksControl())->render('body', $newer, '', 0, self::picker()), LIBXML_NOERROR);

            self::assertSame($newer, $page->querySelector('.blocks__stored')?->textContent);
            self::assertSame($newer, $page->querySelector('input[name="body"]')?->getAttribute('value'));
        }
    }

    #[Test]
    public function aDocumentThisVersionCanReadIsNotOpaqueAndIsStillCleaned(): void
    {
        // The other half: the guarantee must not turn into "never sanitise
        // anything". A readable document goes through the allowlist as before.
        $readable = '{"format":"semitexa.cms.blocks/v1","blocks":[{"kind":"text","payload":"<div onclick=\"x()\">Hi</div>"}]}';

        $out = (new ContentHtmlSanitizer())
            ->sanitizeValues(['body' => $readable], [], ['body'])->values['body'];

        self::assertFalse((new ContentBlockCodec())->isUnreadableDocument($readable));
        self::assertStringNotContainsString('onclick', $out);
        self::assertStringContainsString('Hi', $out);
        $page = (new ContentBlocksControl())->render('body', $readable, '', 0, self::picker());
        self::assertStringNotContainsString('data-blocks-kept', $page);
        self::assertStringContainsString('data-blocks="', $page);
    }

    /** Known kinds, and more said of them than this version knows. */
    private const NEWER_ATTRIBUTES = '{"format":"semitexa.cms.blocks/v1","blocks":['
        . '{"kind":"text","payload":"<div>Hi</div>","layout":{"align":"justify","size":{"phone":"full"},"columns":2},"notes":{},"alt":"read aloud"},'
        . '{"kind":"image","payload":"asset-42","layout":{"align":"right","size":"small","frame":"thin"},"alt":"The front","credit":"Anna & Ivan"}]}';

    /** `justify` came back as `left`, and an attribute not at all, under «Saved.» */
    #[Test]
    public function whatANewerVersionSaidOfABlockComesBackFromTheSave(): void
    {
        $stored = json_decode(self::NEWER_ATTRIBUTES);
        $saved = static fn (string $value): string => (new ContentHtmlSanitizer())->sanitizeValues(['body' => $value], [], ['body'])->values['body'];

        self::assertEquals($stored, json_decode($saved(self::NEWER_ATTRIBUTES)));
        self::assertStringContainsString('"notes":{}', $saved(self::NEWER_ATTRIBUTES), 'an empty object is no list');

        // The words are still the allowlist's to judge.
        $out = $saved(str_replace('Hi', '<b onclick=\"x()\">Hi</b>', self::NEWER_ATTRIBUTES));
        self::assertStringNotContainsString('onclick', $out);
        self::assertStringContainsString('"columns":2', $out);
    }

    /**
     * Each is kept as it was written, and its own choice is offered as it is (review of #36).
     *
     * @param list<string> $chosen the alignment and the size the editor shows; '' is "As it is"
     */
    #[Test]
    #[TestWith(['"wide"', ['', ''], '"wide"'])]
    #[TestWith(['3', ['', ''], '3'])]
    #[TestWith(['null', ['', ''], 'null'])]
    #[TestWith(['{"align":"left","size":"full","ratio":1.0}', ['left', 'full'], '{"align":"left","size":"full","ratio":1.0}'])]
    #[TestWith(['["wide","tall"]', ['', ''], '["wide","tall"]'])]
    #[TestWith(['{"align":null,"size":"small"}', ['', 'small'], '{"align":null,"size":"small"}'])]
    #[TestWith(['{"align":"left","size":"full","7":"seven"}', ['left', 'full'], '{"align":"left","size":"full","7":"seven"}'])]
    #[TestWith(['{"align":"left","size":null}', ['left', ''], '{"align":"left","size":null}'])]
    #[TestWith(['[]', ['left', 'full'], '{"align":"left","size":"full"}'])]
    #[TestWith(['{"align":"","size":""}', ['left', 'full'], '{"align":"left","size":"full"}'])]
    public function aLayoutOfAnotherShapeIsKeptToo(string $layout, array $chosen, string $saved): void
    {
        $value = '{"format":"semitexa.cms.blocks/v1","blocks":[{"kind":"text","payload":"Hi","layout":' . $layout . ',"7":"seven","__proto__":{"alt":{}}}]}';
        $page = \Dom\HTMLDocument::createFromString((new ContentBlocksControl())->render('body', $value, '', 0, self::picker()), LIBXML_NOERROR);
        $choice = static fn (string $select): ?string => $page->querySelector('.blocks ' . $select . ' option[selected]')?->getAttribute('value');

        self::assertSame(
            '{"format":"semitexa.cms.blocks/v1","blocks":[{"kind":"text","payload":"Hi","layout":' . $saved . ',"7":"seven","__proto__":{"alt":{}}}]}',
            (new ContentHtmlSanitizer())->sanitizeValues(['body' => $value], [], ['body'])->values['body'],
        );
        self::assertSame($chosen, [$choice('[data-block-align]'), $choice('[data-block-size]')]);
        self::assertSame('Hi', (new ContentBlockRenderer())->render((new ContentBlockCodec())->decode('{"format":"semitexa.cms.blocks/v1","blocks":[{"kind":"text","payload":"Hi","layout":"wide"}]}')));
    }

    /** What the console says of a block with a layout chosen for it is that layout, and the rest of what was stored. */
    #[Test]
    #[TestWith(['"wide"', '{"align":"center","size":"small"}'])]
    #[TestWith(['{"align":"justify","columns":2}', '{"align":"center","size":"small","columns":2}'])]
    #[TestWith(['{"align":"justify"}', '{"align":"center","size":"small"}'])]
    public function aLayoutGivenHereTakesThePlaceOfTheStoredOne(string $layout, string $given): void
    {
        [$block] = (new ContentBlockCodec())->decode('{"format":"semitexa.cms.blocks/v1","blocks":[{"kind":"text","payload":"Hi","layout":' . $layout . '}]}');

        self::assertSame($given, json_encode($block->withLayout(BlockLayout::of('center', 'small'))->toArray()['layout']));
    }

    /** It is drawn as it was before anybody asked for what it does not know. */
    #[Test]
    public function thePageShowsSuchABlockWithoutWhatItDoesNotKnow(): void
    {
        $html = (new ContentBlockRenderer())->render((new ContentBlockCodec())->decode(self::NEWER_ATTRIBUTES));

        self::assertSame(
            '<div>Hi</div><figure class="cms-block" data-align="right" data-size="small"><img src="/media/asset-42" alt="The front"></figure>',
            preg_replace('#src="[^"]*/#', 'src="/media/', $html),
        );
    }

    #[Test]
    public function theEditorOffersToLeaveAChoiceItDoesNotKnowAsItIs(): void
    {
        $page = \Dom\HTMLDocument::createFromString((new ContentBlocksControl())->render('body', self::NEWER_ATTRIBUTES, '', 0, self::picker()), LIBXML_NOERROR);
        $blocks = $page->querySelectorAll('.blocks > [data-block]');
        $chosen = static fn (string $select): array => array_map(
            static fn (\Dom\Element $block): ?string => $block->querySelector($select . ' option[selected]')?->getAttribute('value'),
            iterator_to_array($blocks),
        );

        self::assertSame([['', 'right'], ['', 'small']], [$chosen('[data-block-align]'), $chosen('[data-block-size]')]);
        self::assertSame('As it is', $page->querySelector('[data-block-align] option')?->textContent);
        self::assertSame(
            ['{"notes":{},"alt":"read aloud","layout":{"align":"justify","size":{"phone":"full"},"columns":2}}', '{"credit":"Anna & Ivan","layout":{"frame":"thin"}}'],
            array_map(static fn (\Dom\Element $block): ?string => $block->getAttribute('data-block-more'), iterator_to_array($blocks)),
        );
        self::assertCount(0, $page->querySelectorAll('template [data-block-more], option[value=""]:not([selected])'), 'a new block has nothing to leave');
    }

    /** Nobody could write on such a page: it was taken for one that cannot be read. */
    #[Test]
    public function aDocumentWithoutBlocksIsAnEmptyPageWithAnEditor(): void
    {
        $empty = '{"format":"semitexa.cms.blocks/v1","blocks":[]}';

        self::assertSame([], (new ContentBlockCodec())->decode($empty));
        self::assertFalse((new ContentBlockCodec())->isUnreadableDocument($empty));
        self::assertStringContainsString('data-block-add="text"', (new ContentBlocksControl())->render('body', $empty, '', 0, self::picker()));
        self::assertSame('', (new ContentHtmlSanitizer())->sanitizeValues(['body' => $empty], [], ['body'])->values['body']);
    }

    /** Stored as an empty page, it was nothing at all: the words of the page are where this version does not look (review of #36). */
    #[Test]
    #[TestWith(['"blocks":[],"areas":{"main":[{"kind":"text","payload":"Hi"}]}'])]
    #[TestWith(['"blocks":{},"theme":"dark"'])]
    #[TestWith(['"blocks":[{"kind":"text","payload":"<div>Hi</div>"}],"ratio":1e400'])]
    #[TestWith(['"blocks":[{"kind":"text","payload":"<div>Hi</div>"},{"kind":"image","payload":"asset-42","ratio":1e400}]'])]
    public function aDocumentThatCannotBeWrittenAgainIsKeptAsItIs(string $said): void
    {
        $value = '{"format":"semitexa.cms.blocks/v1",' . $said . '}';

        self::assertTrue((new ContentBlockCodec())->isUnreadableDocument($value));
        self::assertSame($value, (new ContentHtmlSanitizer())->sanitizeValues(['body' => $value], [], ['body'])->values['body']);
        self::assertStringContainsString('cannot be edited here', (new ContentBlocksControl())->render('body', $value, '', 0, self::picker()));
    }

    /** tk-cms-names-of-a-newer-document-are-dropped: what stood beside the blocks went with the first save, under «Saved.» */
    #[Test]
    public function whatANewerVersionWroteBesideTheBlocksComesBackFromTheSave(): void
    {
        $value = '{"theme":{"name":"Anna & Ivan","dark":{}},"7":"seven","format":"semitexa.cms.blocks/v1","ratio":2.0,"blocks":[{"kind":"text","payload":"<div>Hi</div>","layout":{"align":"left","size":"full"}}]}';
        $saved = (new ContentHtmlSanitizer())->sanitizeValues(['body' => $value], [], ['body'])->values['body'];

        self::assertEquals(json_decode($value), json_decode($saved));
        self::assertStringContainsString('"dark":{}', $saved, 'an empty object is no list');
        self::assertStringContainsString('"ratio":2.0', $saved);
        self::assertSame('<div>Hi</div>', (new ContentBlockRenderer())->render((new ContentBlockCodec())->decode($value)));

        $page = \Dom\HTMLDocument::createFromString((new ContentBlocksControl())->render('body', $value, '', 0, self::picker()), LIBXML_NOERROR);
        self::assertSame('{"theme":{"name":"Anna & Ivan","dark":{}},"7":"seven","ratio":2.0}', $page->querySelector('[data-blocks]')?->getAttribute('data-blocks-more'));
    }

    #[Test]
    #[TestWith(['<p>semitexa.cms.blocks/v1</p>'])]
    #[TestWith(['{"format":"semitexa.cms.blocks/v1","blocks":[{"kind":"video"}],"theme":"dark"}'])]
    #[TestWith(['{"format":"semitexa.cms.blocks/v1","blocks":[{"kind":"text","payload":"Hi"}]}'])]
    public function nothingIsReadBesideTheBlocksOfAnythingElse(string $value): void
    {
        self::assertSame([], (new ContentBlockCodec())->beside($value));
        $page = (new ContentBlocksControl())->render('body', $value, '', 0, self::picker());
        self::assertStringContainsString('name="body"', $page);
        self::assertStringNotContainsString('data-blocks-more', $page);
    }

    #[Test]
    public function aListOfBlocksWithAGapInItIsRead(): void
    {
        self::assertCount(1, (new ContentBlockCodec())->decode('{"format":"semitexa.cms.blocks/v1","blocks":{"1":{"kind":"text","payload":"Hi"}}}'));
        self::assertFalse((new ContentBlockCodec())->isUnreadableDocument('{"format":"semitexa.cms.blocks/v1","blocks":{"1":{"kind":"text","payload":"Hi"}}}'));
    }

    /** @return callable(string): string */
    private static function picker(): callable
    {
        return static fn (string $asset): string => '<div class="cover">' . $asset . '</div>';
    }
}
