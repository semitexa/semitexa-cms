<?php

declare(strict_types=1);

namespace Semitexa\Cms\Application\Service;

use Semitexa\Cms\Domain\Model\ContentBlock;
use Semitexa\Cms\Domain\Model\SanitizedContent;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * What a rich field is allowed to store.
 *
 * The editor is not a security boundary — the browser posts a form, and a form
 * can carry anything whatever the widget on the page allows. So the allowlist
 * lives here, on the way in, and it is deliberately EQUAL to what the vendored
 * editor can actually produce rather than to "markup that looks harmless":
 *
 *   blocks  div, blockquote, h1, pre, ul, ol, li   (Trix block attributes)
 *   text    strong, em, del, a, br                 (Trix text attributes)
 *
 *   images  figure, figcaption, img            (Trix attachments)
 *
 * An image's `src` is checked against the addresses this installation actually
 * serves — {@see ContentImageSources} states them, and it is the only thing
 * here that knows about storage or tenants. An `<img>` pointing anywhere else
 * — a tracking pixel, an exfiltrating request, a picture that disappears when
 * someone else's server does — is not something an article may carry.
 *
 * Attributes: `href` on a link, `language` on a code block (the one HTML
 * attribute Trix declares for `pre`), and `src`/`alt`/`width`/`height` on an
 * image. No class, no style, no id, no `on*`.
 *
 * Link schemes are allowlisted, which is the check people skip: `javascript:`
 * and `data:` in an href are the classic way a "safe" rich text field becomes
 * an execution surface.
 */
#[AsService]
final class ContentHtmlSanitizer
{
    /** Schemes a stored link may use. */
    private const LINK_SCHEMES = ['http', 'https', 'mailto', 'tel'];

    /**
     * The largest document a rich field may store, in bytes.
     *
     * HtmlSanitizer defends itself against pathological input by TRUNCATING at
     * `maxInputLength` — 20 000 bytes by default — and saying nothing. An
     * author writing a long article would have been told «Saved.» while the
     * tail of their text was cut off mid-tag, and only found out by reopening
     * it. So the library's silent cut is turned off and a limit of our own is
     * enforced here, where going over is an answer the author can read.
     *
     * 200 KB is a very long article: images are stored as references, not as
     * data, so the markup carries roughly a paragraph per 400 bytes.
     */
    private const MAX_BYTES = 200_000;

    private ?HtmlSanitizer $sanitizer = null;

    private ?HtmlSanitizer $display = null;

    /**
     * Which image addresses survive. Lazily defaulted rather than required,
     * so this class still stands up under a bare `new` — the default answers
     * for the identifier route alone, which is the safe direction to fail.
     */
    #[InjectAsReadonly]
    protected ContentImageSources $sources;

    /**
     * Sanitise the values of fields the editor declared as HTML, and say what
     * that cost.
     *
     * Only those fields: a LINE or TEXT field is plain text, and running markup
     * rules over it would eat a legitimate `<` an author typed.
     *
     * The result carries the image addresses the allowlist would not take,
     * because dropping one of those is the only removal here that loses
     * something an author would miss — everything else the allowlist strips
     * leaves its text behind. A save that quietly emptied an article of its
     * pictures under «Saved.» is the failure this reports on.
     *
     * A BLOCKS field is cleaned the same way and block by block: its value is a
     * page the CMS owns, and the text inside each block is markup an author
     * wrote, so it faces exactly the allowlist a single rich field faces. A
     * format the sanitiser did not know about would have been a way around it.
     *
     * @param array<string, string> $values      submitted, keyed by field name
     * @param list<string>          $htmlFields  names of fields whose kind is HTML
     * @param list<string>          $blockFields names of fields whose kind is BLOCKS
     */
    public function sanitizeValues(array $values, array $htmlFields, array $blockFields = []): SanitizedContent
    {
        $refused = [];

        foreach ($htmlFields as $name) {
            if (array_key_exists($name, $values)) {
                $values[$name] = $this->clean($values[$name], $refused);
            }
        }

        foreach ($blockFields as $name) {
            if (array_key_exists($name, $values)) {
                $values[$name] = $this->cleanBlocks($values[$name], $refused);
            }
        }

        return new SanitizedContent($values, array_values(array_unique($refused)));
    }

    /**
     * Every text block through the same allowlist, the page back in one piece.
     *
     * A picture block holds an asset id and no markup, so it passes untouched —
     * and an id that is not one is a question for the media service, not for an
     * HTML allowlist.
     *
     * @param list<string> $refused accumulated by reference, so a dropped image
     *        inside a block is reported exactly as one in a rich field is
     */
    private function cleanBlocks(string $value, array &$refused): string
    {
        // The LIMIT IS THE FIELD'S, not each passage's. Checked here because
        // what follows takes the value apart: every payload can sit under
        // MAX_BYTES while the page they make up is several times over it, and
        // the per-payload check inside clean() would pass all of them. The
        // stored value is this whole string, so this whole string is what the
        // limit is about.
        $this->refuseIfTooLarge($value);

        $codec = new ContentBlockCodec();

        // A marked document this cannot read is returned UNTOUCHED.
        //
        // decode() answers an unreadable one with the whole JSON as a single
        // text block so nothing disappears from the screen. Sanitising that
        // and encoding it again stored the document's own bytes as the
        // payload of a fresh v1 text block, and no later decoder could get the
        // original structure back — the save undoing the very preservation the
        // decode was for. One unreadable block is a reason to leave the value
        // alone, not to rewrite it.
        if ($codec->isUnreadableDocument($value)) {
            return $value;
        }

        $clean = [];
        foreach ($codec->decode($value) as $block) {
            $clean[] = $block->isText()
                ? $block->withPayload($this->clean($block->payload, $refused))
                : $block;
        }

        // Checked again on the ENCODED result: a legacy value just under the
        // limit becomes one block plus a JSON envelope, and the value that
        // actually gets stored is the one the limit is about.
        $encoded = $clean === [] ? '' : $codec->encode($clean, $codec->beside($value));
        $this->refuseIfTooLarge($encoded);

        return $encoded;
    }

    /**
     * The markup alone, for a caller with one document and no interest in what
     * was refused.
     *
     * @throws \InvalidArgumentException when the document is over {@see self::MAX_BYTES}
     */
    public function sanitize(string $html): string
    {
        $refused = [];

        return $this->clean($html, $refused);
    }

    /**
     * Markup as it may reach a visitor, whoever stored it: the safe elements
     * a page is written in (paragraphs, headings, lists, tables, figures,
     * links and images over http, https, mailto and tel, or relative), and
     * no script, handler, frame, form, style, class, id or name. Media from
     * any host passes: only the editor holds images to ContentImageSources. Wider than what the editor
     * stores, on purpose: it guards the page, while the editor's allowlist
     * shapes what an author writes, and a page written before the editor —
     * in paragraphs — would otherwise print empty.
     */
    public function forDisplay(string $html): string
    {
        $this->display ??= new HtmlSanitizer((new HtmlSanitizerConfig())
            ->allowSafeElements()
            ->allowLinkSchemes(self::LINK_SCHEMES)
            ->allowMediaSchemes(['http', 'https'])
            ->allowRelativeLinks()
            ->allowRelativeMedias()
            // rel=opener with target=_blank hands the visitor's tab to the
            // linked page (reverse tabnabbing).
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            // A stored id or name can clobber window globals and
            // getElementById() for the page's own scripts.
            ->dropAttribute('id', '*')
            ->dropAttribute('name', '*')
            // No silent cut: a long page prints whole (see MAX_BYTES).
            ->withMaxInputLength(-1));

        return $this->display->sanitize($html);
    }

    /**
     * The one size gate, shared by a rich document and a whole blocks field.
     *
     * @throws \InvalidArgumentException when the value is over {@see self::MAX_BYTES}
     */
    private function refuseIfTooLarge(string $value): void
    {
        if (strlen($value) <= self::MAX_BYTES) {
            return;
        }

        // Refused whole rather than stored in part: half an article saved
        // under a success message is worse than a save that did not happen.
        throw new \InvalidArgumentException(CmsText::t(
            'save.too_large',
            ['size' => (int) ceil(strlen($value) / 1024), 'max' => (int) (self::MAX_BYTES / 1024)],
            'The text is too large: {{size}} KB, and at most {{max}} KB is allowed. Split it into several records.',
        ));
    }

    /**
     * @param list<string> $refused image addresses this pass would not keep, appended to
     *
     * @throws \InvalidArgumentException when the document is over {@see self::MAX_BYTES}
     */
    private function clean(string $html, array &$refused): string
    {
        $this->refuseIfTooLarge($html);

        // Read BEFORE sanitising. The allowlist permits only http and https as
        // media schemes, so Symfony strips the `src` of a `data:` image outright
        // — and what reaches dropForeignImages() is then an <img> with no src,
        // which that method deliberately passes over in silence. A pasted
        // screenshot therefore vanished under «Saved.» with nothing said,
        // which is the exact failure this reporting exists to prevent.
        $this->noteRefusedSources($html, $refused);

        return $this->dropEmptyFigures($this->dropForeignImages($this->sanitizer()->sanitize($html), $refused));
    }

    /**
     * Name the image addresses this pass will not keep, from the markup as
     * SUBMITTED.
     *
     * Asked of the raw document because the sanitizer answers part of the
     * question destructively: a scheme it refuses is not rejected as an image,
     * it is erased as an attribute, and an attribute that is gone cannot be
     * reported. Whether a picture was dropped by the scheme allowlist or by our
     * own ownership test is of no interest to the author — what they need is the
     * address, so they can see which picture is about to disappear.
     *
     * Duplicates are harmless: {@see sanitizeValues()} reduces the list once at
     * the end, so an address refused here and again downstream is named once.
     *
     * @param list<string> $refused appended to
     */
    private function noteRefusedSources(string $html, array &$refused): void
    {
        if (stripos($html, '<img') === false) {
            return;
        }

        $sources = $this->sources();

        foreach (self::imageSourcesIn($html) as $value) {
            if ($value !== '' && !$sources->allows($value)) {
                $refused[] = $value;
            }
        }
    }

    /**
     * Every `src` a browser would load out of this markup.
     *
     * PARSED, not matched. The first version of this was a regular expression
     * for `src="…"`, which reads exactly the one spelling our own editor
     * produces and silently misses `src='…'` and bare `src=…` — measured, both
     * returned nothing. That matters precisely here, because the markup this
     * scans is PASTED FROM SOMEWHERE ELSE; the shapes our editor never writes
     * are the shapes this function exists to catch, and a source it fails to
     * see is an image that disappears from the article with no warning.
     *
     * `Dom\HTMLDocument` is the engine's spec-compliant HTML parser, so what it
     * finds is what a browser would have loaded — which is the question being
     * asked. No dependency: it ships with PHP 8.4.
     *
     * @return list<string>
     */
    private static function imageSourcesIn(string $html): array
    {
        // Wrapped so a fragment parses as body content, and LIBXML_NOERROR
        // because malformed paste is the normal case here, not an event.
        //
        // NOT wrapped in a catch. The first version caught \Throwable and
        // returned an empty list, which hid a ValueError raised by this very
        // call — LIBXML_NONET is not an accepted flag here — and the pre-scan
        // silently found nothing at all. A wrong argument is our defect and has
        // to be loud; the parser itself is lenient by specification and does
        // not throw on malformed markup, which is the only input this sees.
        $document = \Dom\HTMLDocument::createFromString(
            '<!DOCTYPE html><html><body>' . $html . '</body></html>',
            LIBXML_NOERROR,
        );

        $found = [];

        foreach ($document->getElementsByTagName('img') as $image) {
            // `null`, not `''`, when the attribute is absent — this parser
            // differs from the old DOMDocument there, and an <img> with no src
            // is an ordinary input here rather than an edge case.
            $src = trim($image->getAttribute('src') ?? '');

            if ($src !== '') {
                $found[] = $src;
            }
        }

        return $found;
    }

    /**
     * Remove a <figure> left holding nothing.
     *
     * Dropping a foreign image leaves its wrapper behind, and an empty figure
     * still takes vertical space in a rendered article — so the reader sees a
     * gap where a picture was refused, and the author sees a hole they cannot
     * select or delete. Removing the image should remove the place it sat.
     */
    private function dropEmptyFigures(string $html): string
    {
        if (!str_contains($html, '<figure')) {
            return $html;
        }

        return (string) preg_replace('#<figure\b[^>]*>\s*</figure>#i', '', $html);
    }

    /**
     * Remove any <img> whose src is not our own media route.
     *
     * The sanitizer allowlists elements and attributes; it does not know what a
     * legitimate src looks like HERE. Done after sanitising, so the markup is
     * already reduced to the allowlist and the only attribute left to read is
     * one this class put there.
     */
    /**
     * @param list<string> $refused addresses of the images dropped here, appended to
     */
    private function dropForeignImages(string $html, array &$refused): string
    {
        if (!str_contains($html, '<img')) {
            return $html;
        }

        $sources = $this->sources();

        return (string) preg_replace_callback(
            '#<img\b[^>]*>#i',
            static function (array $match) use ($sources, &$refused): string {
                // No src is not an image. Nothing is shown and nothing is lost,
                // so it goes without being reported — a warning about markup
                // that displayed nothing would train authors to ignore the
                // warnings that matter.
                if (preg_match('#\ssrc="([^"]*)"#i', $match[0], $src) !== 1) {
                    return '';
                }

                $value = html_entity_decode($src[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');

                if ($sources->allows($value)) {
                    return $match[0];
                }

                $refused[] = $value;

                return '';
            },
            $html,
        );
    }

    private function sources(): ContentImageSources
    {
        return $this->sources ??= new ContentImageSources();
    }

    private function sanitizer(): HtmlSanitizer
    {
        if ($this->sanitizer !== null) {
            return $this->sanitizer;
        }

        $config = (new HtmlSanitizerConfig())
            ->allowElement('div')
            ->allowElement('br')
            ->allowElement('blockquote')
            ->allowElement('h1')
            ->allowElement('pre', ['language'])
            ->allowElement('ul')
            ->allowElement('ol')
            ->allowElement('li')
            ->allowElement('strong')
            ->allowElement('em')
            ->allowElement('del')
            ->allowElement('a', ['href'])
            ->allowElement('figure')
            ->allowElement('figcaption')
            ->allowElement('img', ['src', 'alt', 'width', 'height'])
            // A paragraph: the editor writes divs, but a model's translation,
            // an import and pasted markup write <p>, and every one of them was
            // removed with its text.
            ->allowElement('p')
            // Text inside a container the content has no use for is kept —
            // losing an author's paragraph because it carried a stray tag would
            // be its own kind of data loss, and the text was never the
            // dangerous part. Only these: an element not named anywhere is
            // removed WITH its content (the library's default), which is what
            // a script or a style must get.
            ->blockElement('span')
            ->blockElement('font')
            ->blockElement('section')
            ->blockElement('article')
            ->blockElement('header')
            ->blockElement('footer')
            ->blockElement('main')
            ->blockElement('h2')
            ->blockElement('h3')
            ->blockElement('h4')
            ->blockElement('h5')
            ->blockElement('h6')
            ->blockElement('b')
            ->blockElement('i')
            ->blockElement('u')
            ->blockElement('small')
            ->allowRelativeLinks()
            ->allowLinkSchemes(self::LINK_SCHEMES)
            // An image may be relative, or it may name a host over http(s) —
            // a deployment whose media sits on a CDN publishes exactly that,
            // and refusing schemes outright meant such an installation could
            // never keep a picture of its own. Which hosts and paths are ours
            // is not a question this library can answer, so it is asked of
            // ContentImageSources afterwards; letting the scheme through here
            // makes that check the gate rather than a second opinion, and the
            // foreign-source cases in the test suite are what hold it shut.
            ->allowRelativeMedias()
            ->allowMediaSchemes(['http', 'https'])
            // Never truncate. The library's default cuts at 20 000 bytes and
            // returns the prefix as if it were the whole document; the size
            // rule is enforced in sanitize(), where it can be reported.
            ->withMaxInputLength(-1);

        return $this->sanitizer = new HtmlSanitizer($config);
    }
}
