<?php

declare(strict_types=1);

namespace Semitexa\Cms\Domain\Model;

/**
 * One piece of a page: what it is, what it holds, and where it sits.
 *
 * A page stopped being one rich-text string because layout could not live
 * there. Measured against the vendored editor: Trix 2.1.19 parses a block
 * attribute value and serialises it away, so an author who opened an aligned
 * page and saved it lost the alignment silently. Here the layout is a property
 * of the BLOCK, which the CMS owns — no editor can eat it, because no editor
 * is ever handed it.
 *
 * The payload stays a string in both kinds, and deliberately: a TEXT block
 * holds the sanitised HTML of one passage, an IMAGE block holds a media asset
 * id. That is the same bargain {@see ContentField::IMAGE} already makes — the
 * module stores an opaque string whose meaning the CMS keeps.
 */
final readonly class ContentBlock
{
    public const TEXT = 'text';
    public const IMAGE = 'image';

    private function __construct(
        public string $kind,
        public string $payload,
        public BlockLayout $layout,
        /**
         * What the picture says to someone who cannot see it.
         *
         * On the block and not in the payload, because the payload of an image
         * block is an asset id and alt text is not part of an asset — the same
         * picture carries a different description on a different page. Empty is
         * a legitimate value and means decorative; it is not the same as
         * missing, and the renderer emits alt="" for it deliberately rather
         * than leaving the attribute off.
         */
        public string $alt = '',
        /**
         * What the stored block says beyond what this version knows, as it was read: an attribute of a newer version,
         * its `layout` among them: an object with what is unknown there, or whatever else stood in its place. It is
         * not drawn, and goes back with every save.
         *
         * @var array<array-key, mixed>
         */
        public array $more = [],
    ) {}

    /** @param array<array-key, mixed> $more {@see self::$more} */
    public static function text(string $html, ?BlockLayout $layout = null, array $more = []): self
    {
        return new self(self::TEXT, $html, $layout ?? BlockLayout::default(), more: $more);
    }

    /**
     * @param string $assetId a media asset id, never a URL — the same rule ContentField::IMAGE states
     * @param array<array-key, mixed> $more {@see self::$more}
     */
    public static function image(string $assetId, string $alt = '', ?BlockLayout $layout = null, array $more = []): self
    {
        return new self(self::IMAGE, trim($assetId), $layout ?? BlockLayout::default(), $alt, $more);
    }

    /** The same block with other words, or another image, in it. */
    public function withPayload(string $payload): self
    {
        return new self($this->kind, $payload, $this->layout, $this->alt, $this->more);
    }

    public function isText(): bool
    {
        return $this->kind === self::TEXT;
    }

    /** A block with nothing in it is not a block: an empty passage renders as a gap nobody meant. */
    public function isEmpty(): bool
    {
        // stripos: HTML tag names are case-insensitive, and an image-only
        // block written with <IMG> read as empty — the renderer then dropped
        // the whole block, picture and all.
        //
        // A non-breaking space is whitespace to a reader and not to trim(),
        // so `<div>&nbsp;</div>` — which is what an editor leaves behind when
        // the author clears a paragraph — counted as content. A REQUIRED
        // field then passed its check and saved a page with nothing visible
        // on it. Both spellings are normalised: the entity as stored, and the
        // character the browser sends back.
        // DECODED, not matched against a list of spellings: `&#xa0;` is as
        // valid as `&#xA0;`, and a hand-written list is a list that keeps
        // being one entry short. html_entity_decode answers every spelling of
        // the same character at once.
        $text = html_entity_decode(strip_tags($this->payload), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);

        return trim($text) === '' && stripos($this->payload, '<img') === false;
    }

    public function withLayout(BlockLayout $layout): self
    {
        $more = $this->more;
        $beyond = ($more['layout'] ?? null) instanceof \stdClass ? (array) $more['layout'] : [];
        unset($more['layout'], $beyond['align'], $beyond['size']);
        if ($beyond !== []) {
            $more['layout'] = (object) $beyond;
        }

        return new self($this->kind, $this->payload, $layout, $this->alt, $more);
    }

    /** @return array<array-key, mixed> */
    public function toArray(): array
    {
        $out = ['kind' => $this->kind, 'payload' => $this->payload, 'layout' => $this->layout->toArray()];

        // Only when it says something: an empty alt on every text block would
        // be noise in every stored page.
        if ($this->alt !== '') {
            $out['alt'] = $this->alt;
        }

        if (array_key_exists('layout', $this->more)) {
            $beyond = $this->more['layout'];
            $out['layout'] = $beyond instanceof \stdClass ? array_replace($out['layout'], (array) $beyond) : $beyond;
        }

        return $out + $this->more;
    }
}
