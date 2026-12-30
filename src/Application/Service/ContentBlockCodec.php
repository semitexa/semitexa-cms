<?php

declare(strict_types=1);

namespace Semitexa\Cms\Application\Service;

use Semitexa\Cms\Domain\Model\BlockLayout;
use Semitexa\Cms\Domain\Model\ContentBlock;

/**
 * How a page's blocks become one string, and back.
 *
 * The CMS owns the page format; a module stores the string and never parses it.
 * That is not a new bargain — {@see \Semitexa\Cms\Domain\Model\ContentField::IMAGE}
 * already stores a media asset id the module does not interpret, and the
 * refusal of "a JSON blob in a textarea" in that same docblock was about
 * handing an AUTHOR raw JSON, not about the CMS owning a serialisation. So
 * save(array<string, string>) is untouched and no module changes.
 *
 * DECODING NEVER THROWS, and that is the load-bearing rule. The value comes out
 * of somebody's table: it may predate this format, it may have been written by
 * a chat skill, it may be half a string. A page that refuses to open because
 * its body will not parse has turned a formatting problem into a lost page —
 * so anything unreadable becomes ONE TEXT BLOCK holding what was there, which
 * is exactly what every page written before this format is.
 *
 * That migration is therefore not a step anybody runs. It is what decode() does
 * to an old value the first time a page is opened, and re-encoding writes the
 * new shape back on the first save.
 */
final class ContentBlockCodec
{
    /** Marks a value as this format. A value without it is content, not a document. */
    private const MARKER = 'semitexa.cms.blocks/v1';

    /** `1.0` stays `1.0`: a value that this version does not know is written as it was read. */
    public const WRITTEN = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

    /** The two names of a document that this version knows. */
    private const KNOWN = ['format' => 0, 'blocks' => 0];

    /**
     * @param list<ContentBlock> $blocks
     * @param array<array-key, mixed> $beside what {@see self::beside()} read of the document these blocks are from
     */
    public function encode(array $blocks, array $beside = []): string
    {
        // An empty page is the EMPTY STRING, which is what decode() reads back
        // as an empty page. Encoding it as a marked document with no blocks
        // made the pair asymmetric: decode() refuses an empty `blocks` list and
        // falls back to one text block, so a stored `encode([])` came back as
        // a page whose words were its own JSON.
        if ($blocks === []) {
            return '';
        }

        $payload = [
            'format' => self::MARKER,
            'blocks' => array_map(static fn (ContentBlock $b): array => $b->toArray(), array_values($blocks)),
        ] + $beside;

        try {
            return (string) json_encode($payload, self::WRITTEN | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // Encoding cannot be allowed to lose a page either. Falling back to
            // the text of the blocks keeps the author's words, which decode()
            // will read back as one block — degraded, never empty.
            return implode("\n", array_map(static fn (ContentBlock $b): string => $b->payload, $blocks));
        }
    }

    /** A JSON object whose `format` is this codec's: a blocks document, readable or not. */
    public function isMarkedDocument(string $value): bool
    {
        $trimmed = trim($value);
        if (!str_contains($trimmed, self::MARKER) || !str_starts_with($trimmed, '{')) {
            return false;
        }
        try {
            $decoded = json_decode($trimmed, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // A document cut short (a column too narrow, a half-written row)
            // no longer parses but still opens with the declaration encode()
            // writes first. Read as text, the save sanitised it and stored
            // a different document over the original bytes. Only that opening
            // counts: HTML that mentions the format does not start with it.
            return preg_match('#^\{\s*"format"\s*:\s*"' . preg_quote(self::MARKER, '#') . '"#', $trimmed) === 1;
        }

        return is_array($decoded) && ($decoded['format'] ?? null) === self::MARKER;
    }

    /** @return list<ContentBlock> */
    public function decode(string $value): array
    {
        // TRIMMED decides; the ORIGINAL is what gets kept. The promise this
        // codec makes is that a page written before the format comes back byte
        // for byte, and handing the trimmed copy to asOneBlock() quietly ate
        // the leading and trailing whitespace of every legacy value — a
        // difference the author never made, written back on the next save.
        // Whitespace-only input is the exception, and it is an empty page.
        $trimmed = trim($value);
        if ($trimmed === '') {
            return [];
        }

        if (!str_contains($trimmed, self::MARKER)) {
            return $this->asOneBlock($value);
        }

        try {
            // Objects as objects: what a block holds beyond this version goes back as it was, an empty object too.
            $decoded = (array) json_decode($trimmed, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->asOneBlock($value);
        }

        $stored = $decoded['blocks'] ?? null;
        // A list with a gap in it is written as an object.
        $stored = $stored instanceof \stdClass ? (array) $stored : $stored;
        if (($decoded['format'] ?? null) !== self::MARKER || !is_array($stored)) {
            return $this->asOneBlock($value);
        }

        $blocks = [];
        foreach ($stored as $raw) {
            $block = $this->blockFrom($raw);

            // ONE unreadable block is enough to keep the whole string. Taking
            // the readable ones and dropping the rest looks tidier and is how
            // a page loses a paragraph: the author opens it, sees what
            // survived, saves for some unrelated reason, and the dropped block
            // is gone from storage for good. Preserving the value is the
            // promise this codec makes, and a partial read does not keep it.
            // A number past every range is read as infinite, and cannot be written again.
            if ($block === null || json_encode($block->more) === false) {
                return $this->asOneBlock($value);
            }

            $blocks[] = $block;
        }

        // None, and nothing else said: an empty page, with an editor to write on it. A newer version may keep what is on
        // the page under another name, and an empty page is stored as nothing at all.
        $beside = array_diff_key($decoded, self::KNOWN);

        return $beside !== [] && ($blocks === [] || json_encode($beside) === false) ? $this->asOneBlock($value) : $blocks;
    }

    /**
     * What a newer version wrote in the document beside its blocks: a theme of the page, a note on it. Nothing here
     * shows it, and a save took it out of the document without a word.
     *
     * @return array<array-key, mixed> none for a value that is no document, or is kept as it is
     */
    public function beside(string $value): array
    {
        return $this->isMarkedDocument($value) && !$this->isUnreadableDocument($value)
            ? array_diff_key((array) json_decode(trim($value), false, 64), self::KNOWN)
            : [];
    }

    /**
     * A page written before this format existed, in the shape it will keep.
     *
     * @return list<ContentBlock>
     */
    private function asOneBlock(string $value): array
    {
        return [ContentBlock::text($value)];
    }

    private function blockFrom(mixed $raw): ?ContentBlock
    {
        if (!$raw instanceof \stdClass) {
            return null;
        }
        $raw = (array) $raw;

        // A MISSING payload is not an empty one. Read as '', the block came
        // back as a blank passage and the next save wrote that blankness over
        // whatever the document actually held.
        if (!array_key_exists('payload', $raw) || !is_string($raw['payload'])) {
            return null;
        }

        $payload = $raw['payload'];

        $layout = ($raw['layout'] ?? null) instanceof \stdClass ? (array) $raw['layout'] : [];
        $align = is_string($layout['align'] ?? null) ? $layout['align'] : null;
        $size = is_string($layout['size'] ?? null) ? $layout['size'] : null;

        // Present but not a string is a document this cannot read, not a
        // description to quietly drop.
        if (array_key_exists('alt', $raw) && !is_string($raw['alt'])) {
            return null;
        }

        $alt = (string) ($raw['alt'] ?? '');

        // Same rule as `alt` above, for the field that decides what the block
        // IS. A present `kind` that is not a string failed the comparison
        // below and became a text block — and the next save wrote that back,
        // replacing whatever the document actually said with `"kind":"text"`.
        // A kind this cannot read means the document cannot be read.
        if (array_key_exists('kind', $raw) && !is_string($raw['kind'])) {
            return null;
        }

        $kind = $raw['kind'] ?? ContentBlock::TEXT;

        // An UNKNOWN kind is unreadable too, not text. A block this version
        // has never heard of — `"kind":"video"` written by a newer CMS —
        // silently became a text block, and the next save wrote that back, so
        // opening a page in an older console was enough to destroy a kind it
        // simply did not implement yet. Refusing to read it keeps the whole
        // document intact instead.
        if ($kind !== ContentBlock::TEXT && $kind !== ContentBlock::IMAGE) {
            return null;
        }

        $more = $this->beyond($raw, $layout, $kind);

        return $kind === ContentBlock::IMAGE
            ? ContentBlock::image($payload, $alt, BlockLayout::of($align, $size), $more)
            : ContentBlock::text($payload, BlockLayout::of($align, $size), $more);
    }

    /**
     * What a newer version wrote about a block it still calls by a name known here: `"align":"justify"`, an attribute.
     * The block is shown without it, as before, but a save took it out of the document, and nobody was told.
     *
     * @param array<array-key, mixed> $raw
     * @param array<array-key, mixed> $layout
     * @return array<array-key, mixed>
     */
    private function beyond(array $raw, array $layout, string $kind): array
    {
        // `[]` is how PHP writes a map with nothing in it.
        $another = array_key_exists('layout', $raw) && !$raw['layout'] instanceof \stdClass && $raw['layout'] !== [];
        $stored = $raw['layout'] ?? null;
        unset($raw['kind'], $raw['payload'], $raw['layout']);
        if ($kind === ContentBlock::IMAGE || ($raw['alt'] ?? '') === '') {
            unset($raw['alt']);
        }
        foreach (['align' => BlockLayout::ALIGNMENTS, 'size' => BlockLayout::SIZES] as $name => $known) {
            if (array_key_exists($name, $layout) && in_array($layout[$name], [...$known, ''], true)) {
                unset($layout[$name]);
            }
        }

        if ($another || $layout !== []) {
            $raw['layout'] = $another ? $stored : (object) $layout;
        }

        return $raw;
    }

    /**
     * True when this value CLAIMS to be a blocks document and cannot be read.
     *
     * {@see self::decode()} answers such a value with the whole document as a
     * single text block, which is what keeps it on screen and out of harm's
     * way. But a caller that then re-encodes what it was handed writes that
     * JSON back as the payload of a v1 text block, and the original structure
     * is gone for good — the preservation this format promises undone by the
     * save that follows.
     *
     * So the save path asks this first, and leaves such a value exactly as it
     * found it.
     */
    public function isUnreadableDocument(string $value): bool
    {
        // A DOCUMENT, not a string that mentions the format: HTML carrying the
        // marker text was taken for one, kept unsanitised by the save, and
        // printed as markup on the public page.
        if (!$this->isMarkedDocument($value)) {
            return false;
        }

        $blocks = $this->decode($value);

        // decode() keeps the value as given, surrounding whitespace and all: a
        // document with a trailing newline compared unequal to its trimmed
        // self, was re-encoded as text, and lost its structure on save.
        return count($blocks) === 1
            && $blocks[0]->isText()
            && in_array($blocks[0]->payload, [$value, trim($value)], true);
    }
}
