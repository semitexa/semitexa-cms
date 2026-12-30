<?php

declare(strict_types=1);

namespace Semitexa\Cms\Application\Service;

use Semitexa\Cms\Domain\Model\BlockLayout;
use Semitexa\Cms\Domain\Model\ContentBlock;

/**
 * A page as blocks: the author's page, and one hidden input under it.
 *
 * ONLY THE HIDDEN INPUT CARRIES A NAME. Everything an author touches here — the
 * passage editors, the pickers, the alt fields, the two layout selects per
 * block — is DOM the console owns, collected into that one value on submit by
 * content-blocks.js. A per-block input with a name would arrive in
 * submittedValues() as a field the module never declared, and the save
 * contract is array<string, string> keyed by DECLARED field names.
 *
 * Layout is a pair of selects and not a style control on purpose: the choices
 * are named, the skin renders them, and the author is choosing where a thing
 * sits rather than what colour it is. Colour and font are brand, answered by
 * the line the editor page prints under the writing surface.
 *
 * A page written before this format decodes to one text block, so an author
 * opening such a page sees exactly what they wrote, in one passage, and splits
 * it whenever they like. Nothing is converted behind their back.
 *
 * The PICKER arrives as a callable rather than being built here: how an image
 * control looks belongs to the editor page, which uses the same one for a cover
 * field. Two copies of that markup would drift, and the one that drifted would
 * be the one nobody was looking at.
 */
final class ContentBlocksControl
{
    /**
     * The look of this control: each block a card, what can be done with it in a row under it. The
     * page that prints the control prints this too; the colours are the OS's (OsAppHead).
     */
    public const string STYLE = <<<'CSS'
        .blocks { display: grid; gap: 20px; }
        .block { padding: 16px 18px 12px; border: 1px solid var(--os-hairline); border-radius: 14px; background: var(--os-card); }
        .block trix-editor.rich { min-height: 9rem; }
        .block trix-toolbar { background: var(--os-card); }
        .block__bar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 16px; margin-top: 12px; padding-top: 12px; border-top: 1px solid var(--os-hairline); }
        .block__choice, .block__alt { display: flex; align-items: center; gap: 8px; font-size: 14px; color: var(--os-text-3); }
        .block__alt { margin-top: 12px; }
        .block__why { margin: 10px 0 0; font-size: 14px; color: var(--danger); }
        .block__alt input { flex: 1; min-width: 0; }
        .block__alt input, .block__choice select {
          min-height: 36px; padding: 0 10px; border: 1px solid rgba(var(--os-line-rgb), .38); border-radius: 10px;
          background: var(--os-field); color: var(--os-text); font: inherit;
        }
        .block__acts { display: flex; gap: 6px; margin-left: auto; }
        .block__acts .ghost { min-width: 36px; }
        .blocks__kept { margin: 0 0 10px; }
        .blocks__stored { margin: 10px 0 0; max-height: 16rem; overflow: auto; font-size: 13px; white-space: pre-wrap; overflow-wrap: anywhere; color: var(--os-text-3); }
        .blocks__add { display: flex; gap: 8px; margin: 16px 0; }
        CSS;

    /** @param callable(string): string $picker renders the image control for an asset id */
    public function render(string $name, string $value, string $required, int $position, callable $picker): string
    {
        $escapedName = $this->escape($name);
        $id = 'blocks-' . $position . '-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $escapedName);

        $codec = new ContentBlockCodec();

        if ($codec->isUnreadableDocument($value)) {
            return $this->kept($escapedName, $value);
        }

        $blocks = '';
        foreach ($codec->decode($value) as $index => $block) {
            $blocks .= $this->blockEditor($id, $index, $block, $picker);
        }

        $beside = $codec->beside($value);
        $more = $beside === [] ? '' : ' data-blocks-more="' . $this->escape((string) json_encode((object) $beside, ContentBlockCodec::WRITTEN)) . '"';

        // ONE wrapper around the whole control, and it is load-bearing rather
        // than decoration. The parts used to be siblings, so an add button had
        // no element that meant "my field": the client fell back to the first
        // `[data-blocks]` in the DOCUMENT, and on a page declaring two blocks
        // fields every «+ Text» wrote into the first one. The same wrapper
        // scopes the <template> lookup, which had the same reach.
        return '<div class="blocks-field">'
            . '<input id="' . $id . '" type="hidden" name="' . $escapedName . '"'
            . ' value="' . $this->escape($value) . '"' . $required . '>'
            . '<div class="blocks" data-blocks="' . $id . '"' . $more . '>' . $blocks . '</div>'
            . $this->templates($id, $picker)
            . '<div class="blocks__add">'
            . '<button type="button" class="ghost" data-block-add="text">'
            . CmsText::html('blocks.add_text', [], '+ Text') . '</button>'
            . '<button type="button" class="ghost" data-block-add="image">'
            . CmsText::html('blocks.add_image', [], '+ Image') . '</button>'
            . '</div>'
            . '</div>';
    }

    /**
     * A document this version cannot read: a newer console wrote it, or it is damaged. It goes back
     * with the save byte for byte, and there is no editor over it. With one, whatever an author did
     * was dropped by the save, and the page said Saved.
     */
    private function kept(string $escapedName, string $value): string
    {
        return '<div class="blocks-field">'
            . '<input type="hidden" name="' . $escapedName . '" value="' . $this->escape($value) . '">'
            . '<div class="block" data-blocks-kept>'
            . '<p class="blocks__kept">' . CmsText::html('blocks.unreadable', [], 'This text cannot be edited here: a newer version of the site wrote it, or it is damaged. It stays as it is. Everything else on this page can be changed and saved.') . '</p>'
            . '<details><summary>' . CmsText::html('blocks.stored', [], 'Show what is stored') . '</summary>'
            // A browser drops the first line break of a <pre>: this one, not the document's own.
            . '<pre class="blocks__stored">' . "\n" . $this->escape($value) . '</pre></details>'
            . '</div>'
            . '</div>';
    }

    /**
     * An empty block of each kind, for the client to clone.
     *
     * Because the alternative does not work, and it took a review pass to see
     * it: cloning an EXISTING block means an empty page can never gain its
     * first one, and a page holding only text can never gain a picture. Both
     * buttons simply do nothing, which reads as a broken console.
     *
     * A <template> is inert until inserted, so the editor inside it does not
     * upgrade, does not bind, and costs nothing until an author asks for it.
     *
     * @param callable(string): string $picker
     */
    private function templates(string $fieldId, callable $picker): string
    {
        $out = '';

        foreach ([ContentBlock::text(''), ContentBlock::image('')] as $blank) {
            $out .= '<template data-block-template="' . $blank->kind . '">'
                . $this->blockEditor($fieldId, -1, $blank, $picker)
                . '</template>';
        }

        return $out;
    }

    /**
     * One block: what it holds, where it sits, and the three things you can do
     * to it.
     *
     * @param callable(string): string $picker
     */
    private function blockEditor(string $fieldId, int $index, ContentBlock $block, callable $picker): string
    {
        $blockId = $fieldId . '-b' . $index;

        $body = $block->isText()
            ? '<input id="' . $blockId . '-v" type="hidden" value="' . $this->escape($block->payload) . '">'
                . '<trix-editor input="' . $blockId . '-v" class="rich"></trix-editor>'
            : $picker($block->payload)
                . '<label class="block__alt"><span>'
                . CmsText::html('blocks.alt', [], 'Description for people who cannot see the image') . '</span>'
                . '<input type="text" data-block-alt value="' . $this->escape($block->alt) . '"></label>'
                . '<p class="block__why" data-block-why role="alert" hidden>'
                . CmsText::html('blocks.no_image', [], 'This block is not saved: it has no image. Choose one, or remove the block.') . '</p>';

        $more = $block->more === [] ? '' : ' data-block-more="' . $this->escape((string) json_encode($block->more, ContentBlockCodec::WRITTEN)) . '"';
        $asStored = static function (string $choice) use ($block): bool {
            $beyond = $block->more['layout'] ?? null;

            return $beyond instanceof \stdClass ? property_exists($beyond, $choice) : array_key_exists('layout', $block->more);
        };

        return '<article class="block" data-block data-block-kind="' . $this->escape($block->kind) . '"' . $more . '>'
            . '<div class="block__body">' . $body . '</div>'
            . '<div class="block__bar">'
            . $this->layoutSelect(
                'data-block-align',
                CmsText::t('blocks.align', [], 'Alignment'),
                BlockLayout::ALIGNMENTS,
                $asStored('align') ? '' : $block->layout->align,
                [
                    'left' => CmsText::t('blocks.align.left', [], 'Left'),
                    'center' => CmsText::t('blocks.align.center', [], 'Center'),
                    'right' => CmsText::t('blocks.align.right', [], 'Right'),
                ],
            )
            . $this->layoutSelect(
                'data-block-size',
                CmsText::t('blocks.size', [], 'Size'),
                BlockLayout::SIZES,
                $asStored('size') ? '' : $block->layout->size,
                [
                    'small' => CmsText::t('blocks.size.small', [], 'Small'),
                    'medium' => CmsText::t('blocks.size.medium', [], 'Medium'),
                    'full' => CmsText::t('blocks.size.full', [], 'Full width'),
                ],
            )
            . '<span class="block__acts">'
            . '<button type="button" class="ghost" data-block-move="up" aria-label="'
            . CmsText::html('blocks.move_up', [], 'Move up') . '">↑</button>'
            . '<button type="button" class="ghost" data-block-move="down" aria-label="'
            . CmsText::html('blocks.move_down', [], 'Move down') . '">↓</button>'
            . '<button type="button" class="ghost" data-block-remove aria-label="'
            . CmsText::html('blocks.remove', [], 'Remove block') . '">×</button>'
            . '</span></div></article>';
    }

    /**
     * @param list<string> $values
     * @param array<string, string> $labels
     * @param string $current '' for a choice of a newer version: it stays until another is made here
     */
    private function layoutSelect(string $attribute, string $label, array $values, string $current, array $labels): string
    {
        $options = $current === '' ? '<option value="" selected>' . CmsText::html('blocks.as_stored', [], 'As it is') . '</option>' : '';
        foreach ($values as $value) {
            $options .= '<option value="' . $value . '"' . ($value === $current ? ' selected' : '') . '>'
                . $this->escape($labels[$value] ?? $value) . '</option>';
        }

        return '<label class="block__choice"><span>' . $this->escape($label) . '</span>'
            . '<select ' . $attribute . '>' . $options . '</select></label>';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
