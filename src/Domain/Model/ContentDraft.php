<?php

declare(strict_types=1);

namespace Semitexa\Cms\Domain\Model;

/**
 * What the editor shows for one record: its title, its fields, and where it can
 * be seen live.
 *
 * The public URL is not decoration. Someone editing the contacts page is
 * changing something a visitor will read, and the shortest way to be sure it
 * came out right is to look at it.
 */
final readonly class ContentDraft
{
    /**
     * @param list<ContentField> $fields
     */
    public function __construct(
        public string $ref,
        public string $title,
        public array $fields,
        public ?string $publicUrl = null,
    ) {
    }

    /**
     * The same record with these values in its fields, by their names: what an
     * author sent and nobody saved. A field nothing was sent for keeps its own.
     *
     * @param array<string, string> $values
     */
    public function withValues(array $values): self
    {
        return new self($this->ref, $this->title, array_map(
            static fn (ContentField $field): ContentField => new ContentField(
                $field->name,
                $field->label,
                $values[$field->name] ?? $field->value,
                $field->kind,
                $field->required,
                $field->hint,
            ),
            $this->fields,
        ), $this->publicUrl);
    }
}
