<?php

declare(strict_types=1);

namespace Semitexa\Cms\Domain\Model;

/**
 * What a record held when an editor's page was made of it: a mark for each of its fields.
 *
 * The page sends it back with a save. A page posts all its fields, the untouched ones too, so a save
 * from one that was opened earlier took back whatever had been saved from another since then. By the
 * marks the save sees which fields are no longer what this author was shown.
 *
 * Marks and not the values: a page would carry every text twice. What a generator suggests for the
 * search counts as empty: nobody saved that, and its box is empty on the page. A module that trims a
 * line, or ends its lines in its own way, has changed nothing. A field without a mark is one the page
 * knew nothing of, as where the metadata could not be read.
 */
final readonly class ContentMarks
{
    /** @param array<array-key, string> $marks by the name a field has in the form */
    private function __construct(private array $marks)
    {
    }

    public static function of(ContentDraft $draft, ?ContentSeo $seo): self
    {
        $values = [];
        foreach ($draft->fields as $field) {
            $values[$field->name] = $field->value;
        }

        return self::made($values)->with(self::ofMetadata($seo));
    }

    /** Of the metadata alone. Where it could not be read, of nothing. */
    public static function ofMetadata(?ContentSeo $seo): self
    {
        $values = [];
        if ($seo !== null) {
            foreach (ContentSeo::EDITOR_FIELDS as $name) {
                $values["seo[{$name}]"] = $seo->typed($name);
            }
        }

        return self::made($values);
    }

    /** @param array<array-key, string> $values */
    private static function made(array $values): self
    {
        return new self(array_map(
            static fn (string $value): string => substr(hash('sha256', trim(str_replace(["\r\n", "\r"], "\n", $value))), 0, 16),
            $values,
        ));
    }

    /** What a page sent back. One that says nothing, from before the marks or posted by a script, knew of no field. */
    public static function read(string $sent): self
    {
        $marks = json_decode($sent, true);

        return new self(is_array($marks) ? array_filter($marks, is_string(...)) : []);
    }

    public function toString(): string
    {
        return json_encode((object) $this->marks, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** These, and of what they do not know the earlier ones: metadata that could not be read for once is still what it was. */
    public function with(self $earlier): self
    {
        return new self($this->marks + $earlier->marks);
    }

    /**
     * These, and of the named fields the newer ones: what somebody was told of, and nothing else.
     *
     * @param list<string> $names
     */
    public function updated(self $newer, array $names): self
    {
        return new self(array_intersect_key($newer->marks, array_flip($names)) + $this->marks);
    }

    /** Whether a field has the same in both, as far as both know it. */
    public function agrees(self $other, string $name): bool
    {
        return !isset($this->marks[$name], $other->marks[$name]) || $this->marks[$name] === $other->marks[$name];
    }
}
