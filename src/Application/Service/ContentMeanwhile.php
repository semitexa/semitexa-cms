<?php

declare(strict_types=1);

namespace Semitexa\Cms\Application\Service;

use Semitexa\Cms\Application\Payload\Request\ContentSavePayload;
use Semitexa\Cms\Domain\Model\ContentDraft;
use Semitexa\Cms\Domain\Model\ContentField;
use Semitexa\Cms\Domain\Model\ContentMarks;
use Semitexa\Cms\Domain\Model\ContentSeo;

/**
 * What was saved in a record from elsewhere since an author opened it, and their own save would take back.
 *
 * Neither of the two texts is the right one by itself, so the author decides: they see what is there
 * now, beside their own text, and either take from it what they need or put theirs in its place.
 */
final readonly class ContentMeanwhile
{
    /** Emitted with every editor page: a page in the browser gets the notice alone out of an answer. */
    public const string STYLE = '.notice details{margin:8px 0}.notice summary{cursor:pointer}'
        . '.notice dl{max-height:38vh;overflow:auto;margin:8px 0 0;padding:4px 14px 12px;border-radius:8px;'
        . 'border:1px solid rgba(var(--line-rgb),.22);background:var(--bg);color:var(--text)}'
        . '.notice dt{margin-top:10px;font-size:12px;color:var(--dim)}'
        . '.notice dd{margin:2px 0 0;font-size:14px;line-height:1.55;white-space:pre-line;overflow-wrap:anywhere}'
        . '.notice dd.drawn{white-space:normal}.notice dd img{max-width:100%;height:auto;border-radius:8px}'
        . '.notice p{margin:8px 0}';

    /**
     * @param non-empty-list<ContentField> $fields as the record has them now
     * @param ContentMarks $told what the page knows of the record once its author has read this
     */
    private function __construct(private array $fields, private ContentMarks $told)
    {
    }

    /**
     * Null when nothing is taken back: the record is as the page showed it, or has in those fields just
     * what is being saved.
     *
     * @param ContentDraft $record as it is now, with $seo
     * @param ContentMarks ...$mine what is being saved: as it was sent, and as it would be stored
     */
    public static function between(ContentMarks $shown, ContentDraft $record, ?ContentSeo $seo, ContentMarks ...$mine): ?self
    {
        $now = ContentMarks::of($record, $seo);
        $fields = $record->fields;
        if ($seo !== null) {
            foreach (ContentSeo::EDITOR_FIELDS as $name) {
                $fields[] = ContentField::text("seo[{$name}]", ContentSeoLabels::of($name)[0], $seo->typed($name));
            }
        }
        $taken = array_values(array_filter(
            $fields,
            static fn (ContentField $field): bool => !$shown->agrees($now, $field->name)
                && !array_any($mine, static fn (ContentMarks $marks): bool => $marks->agrees($now, $field->name)),
        ));

        return $taken === [] ? null : new self($taken, $shown->updated($now, array_map(static fn (ContentField $field): string => $field->name, $taken)));
    }

    /** Why the save was refused. */
    public function said(): string
    {
        return CmsText::t(
            'save.changed',
            ['fields' => implode(', ', array_map(static fn (ContentField $field): string => $field->label, $this->fields))],
            'Not saved: the record has changed since you opened this page ({{fields}}). What you typed is still here.',
        );
    }

    /**
     * What is there now, and the button that puts the author's own in its place. It names what they were
     * told of, for the save it sends: if that is changed once more, or another field was, they are asked
     * once more.
     */
    public function choice(ContentHtmlSanitizer $sanitizer): string
    {
        [$shown, $codec] = ['', new ContentBlockCodec()];
        foreach ($this->fields as $field) {
            $rich = in_array($field->kind, [ContentField::HTML, ContentField::BLOCKS, ContentField::IMAGE], true);
            $value = match ($field->kind) {
                ContentField::HTML => $sanitizer->forDisplay($field->value),
                ContentField::BLOCKS => new ContentBlockRenderer($sanitizer)->render($codec->decode($field->value)),
                ContentField::IMAGE => $field->value === '' ? '' : '<img src="' . self::escape($field->previewUrl()) . '" alt="">',
                default => self::escape($field->value),
            };
            if ($value === '') {
                // A newer editor's document, or markup of which nothing is ever printed: there is something.
                $unseen = $field->kind === ContentField::BLOCKS ? $codec->isUnreadableDocument($field->value) : $field->value !== '';
                $value = $unseen
                    ? CmsText::html('save.now_unseen', [], '(something this page cannot show)')
                    : CmsText::html('save.now_empty', [], '(empty)');
            }
            $shown .= '<dt>' . self::escape($field->label) . '</dt><dd' . ($rich ? ' class="drawn"' : '') . ">{$value}</dd>";
        }

        return '<details><summary>' . CmsText::html('save.show_now', [], 'Show what is there now') . '</summary>'
            . '<dl>' . $shown . '</dl></details>'
            . '<p>' . CmsText::html('save.over_hint', [], 'The button replaces what is there now with what is on your page, even in a field you did not change. To keep both, first copy what you need into this page.') . '</p>'
            . '<button class="ghost" type="submit" name="' . ContentSavePayload::OVER . '" value="' . self::escape($this->told->toString()) . '">'
            . CmsText::html('save.over', [], 'Replace with mine') . '</button>';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
