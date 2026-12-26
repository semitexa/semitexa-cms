<?php

declare(strict_types=1);

namespace Semitexa\Cms\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Cms\Application\Service\ContentBlockCodec;
use Semitexa\Cms\Application\Service\SeoWriter;
use Semitexa\Cms\Domain\Model\ContentBlock;
use Semitexa\Cms\Domain\Model\ContentDraft;
use Semitexa\Cms\Domain\Model\ContentField;
use Semitexa\Cms\Domain\Model\ContentSeo;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Llm\Application\Service\LlmProviderRegistry;
use Semitexa\Llm\Application\Service\LlmProviderResolver;
use Semitexa\Llm\Attribute\AsksLlmRoute;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;
use Semitexa\Prompt\Application\Service\PromptRegistry;
use Semitexa\Prompt\Domain\Contract\PromptRepositoryInterface;
use Semitexa\Cms\Application\Prompt\SeoWriterPrompt;
use Semitexa\Prompt\Domain\Model\PromptTemplate;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/**
 * Nothing a model says reaches a page unchecked. What it is asked for, what
 * survives the reply, and what happens when it cannot answer at all.
 */
final class SeoWriterTest extends TestCase
{
    use BuildsContainerManagedObjects;

    private string $lastSystemPrompt = '';

    #[Test]
    public function it_writes_the_metadata_a_page_does_not_have_yet(): void
    {
        $seo = $this->writer('{"title":"Про музей","description":"Краєзнавчий музей у Львові, відкритий з вівторка по неділю.","ogTitle":"Про музей","ogDescription":"Краєзнавчий музей у Львові.","jsonLd":"{\"@context\":\"https://schema.org\",\"@type\":\"Museum\"}"}')
            ->write(new ContentSeo(ref: 'page:about'), $this->draft(), 'hash-1');

        self::assertSame('Про музей', $seo->title);
        self::assertStringContainsString('Краєзнавчий музей', $seo->description);
        self::assertStringContainsString('"@type":"Museum"', $seo->jsonLd);
        self::assertSame('hash-1', $seo->sourceHash);
    }

    /** With a setting (LLM_ROUTE_SEO), or in the window "AI providers" of the OS, which lists the tasks that are declared. */
    #[Test]
    public function a_model_can_be_chosen_for_these_texts(): void
    {
        $model = new class implements LlmProviderInterface {
            /** @var \ArrayObject<int, string> what each request was asked of */
            public \ArrayObject $asked;

            public string $on = 'large';

            public function __construct()
            {
                $this->asked = new \ArrayObject();
            }

            public function withModel(string $model): static
            {
                $other = clone $this;
                $other->on = $model;

                return $other;
            }

            public function name(): string
            {
                return 'played';
            }

            public function baseUrl(): string
            {
                return '';
            }

            public function model(): string
            {
                return $this->on;
            }

            public function healthCheck(): bool
            {
                return true;
            }

            public function complete(LlmRequest $request): LlmResponse
            {
                $this->asked[] = $this->on;

                return new LlmResponse(content: '{"title":"About"}', success: true);
            }
        };
        $settings = ['LLM_BACKEND' => 'played', 'LLM_ROUTE_SEO' => 'played:small'];
        $before = array_map(static fn (string $name): string|false => getenv($name), array_combine(array_keys($settings), array_keys($settings)));
        try {
            foreach ($settings as $name => $value) {
                putenv("{$name}={$value}");
            }
            $this->writer('', resolver: $this->createWithDependencies(LlmProviderResolver::class, ['providers' => LlmProviderRegistry::of(['played' => $model])]))
                ->write(new ContentSeo(ref: 'page:about'), $this->draft(), 'h');
        } finally {
            foreach ($before as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }

        self::assertSame(['small'], $model->asked->getArrayCopy());
        self::assertEquals([new AsksLlmRoute('seo', title: 'Texts for search engines')], array_map(
            static fn (\ReflectionAttribute $route): object => $route->newInstance(),
            (new \ReflectionClass(SeoWriter::class))->getAttributes(AsksLlmRoute::class),
        ));
    }

    /**
     * The model is never shown a field somebody claimed — it cannot be tempted
     * to rewrite what it was not asked about.
     */
    #[Test]
    public function an_authored_field_is_not_even_requested(): void
    {
        $seo = (new ContentSeo(ref: 'page:about'))->withAuthored(['description' => 'ours']);

        $this->writer('{"title":"Про музей"}')->write($seo, $this->draft(), 'hash-1');

        self::assertStringNotContainsString('description":"…"', $this->lastSystemPrompt);
        self::assertStringContainsString('Requested fields: title, ogTitle, ogDescription, jsonLd', $this->lastSystemPrompt);
    }

    #[Test]
    public function a_page_with_every_field_claimed_never_calls_the_model(): void
    {
        $seo = (new ContentSeo(ref: 'page:about'))->withAuthored(
            array_combine(ContentSeo::GENERATED_FIELDS, array_fill(0, count(ContentSeo::GENERATED_FIELDS), 'ours')),
        );

        $writer = $this->writer('{"description":"should never be asked for"}', function (): void {
            self::fail('the model must not be called when there is nothing to generate');
        });

        $written = $writer->write($seo, $this->draft(), 'hash-1');
        self::assertSame('ours', $written->description);
        self::assertSame('hash-1', $written->sourceHash, 'looked at, so settled: an old hash kept the page due forever');
    }

    #[Test]
    public function an_empty_page_is_left_alone_rather_than_described(): void
    {
        $empty = new ContentDraft(ref: 'page:about', title: 'About', fields: []);

        $writer = $this->writer('{"description":"A wonderful page."}', function (): void {
            self::fail('a model asked to describe nothing will invent something');
        });

        $written = $writer->write(new ContentSeo(ref: 'page:about'), $empty, 'h');
        self::assertTrue($written->isEmpty());
        self::assertSame('h', $written->sourceHash);
    }

    /** Emptied, a page keeps no description of the words it no longer has; what a person wrote stays. */
    #[Test]
    public function emptying_a_page_clears_what_was_generated_for_it(): void
    {
        $empty = new ContentDraft(ref: 'page:about', title: 'About', fields: []);
        $seo = new ContentSeo(ref: 'page:about', title: 'About us', description: 'Old words.', ogTitle: 'Old title.', ogDescription: 'Old words.', jsonLd: '{"@type":"WebPage"}', authored: ['title'], sourceHash: 'old');

        $written = $this->writer('{}', function (): void {
            self::fail('a model asked to describe nothing will invent something');
        })->write($seo, $empty, 'h');

        self::assertSame(
            ['About us', '', '', '', '', 'h'],
            [$written->title, $written->description, $written->ogTitle, $written->ogDescription, $written->jsonLd, $written->sourceHash],
        );
    }

    /**
     * What a live model actually returns. Requiring a string here silently
     * dropped a complete, correct schema.org graph on every real page — the
     * unit tests all passed because they fed it the shape we assumed.
     */
    #[Test]
    public function structured_data_is_accepted_as_an_object_not_only_as_a_string(): void
    {
        $seo = $this->writer('{"description":"d","jsonLd":{"@context":"https://schema.org","@type":"Museum","name":"Краєзнавчий музей"}}')
            ->write(new ContentSeo(ref: 'page:about'), $this->draft(), 'h');

        self::assertStringContainsString('"@type":"Museum"', $seo->jsonLd);
        self::assertStringContainsString('Краєзнавчий музей', $seo->jsonLd, 'stored unescaped, ready for a script tag');
    }

    /**
     * idea-jsonld-null-or-empty-value-refused: a model fills a field it has no
     * value for with null or ''. That is an error on the page, so it is cut
     * before storing, and the cut is logged by path.
     */
    #[Test]
    public function null_and_empty_members_are_cut_from_structured_data_and_logged(): void
    {
        $seo = $this->writer('{"description":"d","jsonLd":{"@context":"https://schema.org","@type":"Article","headline":"H","author":null,"image":"","sameAs":[]}}')
            ->write(new ContentSeo(ref: 'page:about'), $this->draft(), 'h');

        self::assertSame('{"@context":"https://schema.org","@type":"Article","headline":"H"}', $seo->jsonLd);
        self::assertCount(1, $this->warnings());
        self::assertSame(['$.author: null', '$.image: empty string', '$.sameAs: empty'], $this->warnings()[0][1]['paths']);
        self::assertSame('page:about', $this->warnings()[0][1]['ref']);
    }

    /** CodeRabbit, cms#25: a graph that prunes to nothing replaces the last one, never keeps it. */
    #[Test]
    public function structured_data_with_an_empty_type_is_not_stored(): void
    {
        $before = new ContentSeo(ref: 'page:about', jsonLd: '{"@type":"Article","headline":"Old"}');
        self::assertNotSame('', $before->jsonLd);
        $seo = $this->writer('{"description":"d","jsonLd":{"@type":"","name":"X"}}')
            ->write($before, $this->draft(), 'h');

        self::assertSame('', $seo->jsonLd);
        self::assertSame(['$.@type: empty'], $this->warnings()[0][1]['paths'] ?? null);
    }

    #[Test]
    public function an_empty_structured_data_object_is_not_stored(): void
    {
        $seo = $this->writer('{"description":"d","jsonLd":{}}')
            ->write(new ContentSeo(ref: 'page:about'), $this->draft(), 'h');

        self::assertSame('', $seo->jsonLd);
    }

    /**
     * Structured data that does not parse is a liability on the page — a search
     * engine flags it, where absence costs nothing.
     */
    #[Test]
    public function structured_data_that_is_not_json_is_dropped_not_stored(): void
    {
        $seo = $this->writer('{"description":"A real description.","jsonLd":"{@type: Museum,,,"}')
            ->write(new ContentSeo(ref: 'page:about'), $this->draft(), 'h');

        self::assertSame('', $seo->jsonLd);
        self::assertSame('A real description.', $seo->description, 'the rest of the reply still lands');
    }

    #[Test]
    public function an_overlong_description_is_cut_at_a_word_boundary(): void
    {
        $long = str_repeat('museum ', 60);
        $seo = $this->writer('{"description":"' . trim($long) . '"}')
            ->write(new ContentSeo(ref: 'page:about'), $this->draft(), 'h');

        self::assertLessThanOrEqual(ContentSeo::DESCRIPTION_LIMIT, mb_strlen($seo->description));
        self::assertStringEndsWith('museum', $seo->description, 'never cut mid-word');
    }

    /** «р» ends with a byte the dash has too. Taken off with it, half a letter was left, and MySQL refused the page's metadata. */
    #[Test]
    public function the_dash_at_a_cut_goes_and_the_letter_before_it_stays_whole(): void
    {
        $cut = fn (string $long): string => $this->writer((string) json_encode(['description' => $long]))
            ->write(new ContentSeo(ref: 'page:about'), $this->draft(), 'h')->description;

        self::assertSame(
            [implode(' ', array_fill(0, 26, 'вибір')), implode(' — ', array_fill(0, 20, 'музей'))],
            [$cut(str_repeat('вибір ', 40)), $cut(str_repeat('музей — ', 40))],
        );
    }

    /**
     * A provider blinking must not blank metadata that was already good. The
     * queue retries; an empty overwrite is unrecoverable.
     */
    #[Test]
    public function a_provider_failure_raises_rather_than_returning_nothing(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/could not reach the model/');

        $this->writer('', success: false)->write(new ContentSeo(ref: 'page:about'), $this->draft(), 'h');
    }

    #[Test]
    public function a_reply_that_is_not_json_raises_rather_than_being_guessed_at(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/was not JSON/');

        $this->writer('Sure! Here is your metadata:')->write(new ContentSeo(ref: 'page:about'), $this->draft(), 'h');
    }

    #[Test]
    public function markup_is_stripped_before_the_page_is_shown_to_the_model(): void
    {
        $this->writer('{"description":"d"}')->write(new ContentSeo(ref: 'page:about'), $this->draft(), 'h');

        self::assertStringContainsString('open Tuesday to Sunday', $this->lastSystemPrompt);
        self::assertStringNotContainsString('<p>', $this->lastSystemPrompt);
    }

    #[Test]
    public function a_page_of_blocks_is_shown_to_the_model_as_words_and_not_as_its_storage(): void
    {
        // A BLOCKS field's value is a serialised document. Handed over as it
        // stands, the model reads the format marker, the schema keys, the
        // layout names and an asset id — and the page's actual words get cut
        // off by the character limit. It should read what a visitor reads.
        $codec = new ContentBlockCodec();
        $draft = new ContentDraft(
            ref: 'page:about',
            title: 'About',
            fields: [
                ContentField::blocks('body', 'Body', $codec->encode([
                    ContentBlock::text('<p>A regional museum in <b>Lviv</b>.</p>'),
                    ContentBlock::image('asset-9f3c', alt: 'The museum courtyard in spring'),
                    ContentBlock::text('<p>Open Tuesday to Sunday.</p>'),
                ])),
            ],
            publicUrl: 'https://example.org/about',
        );

        $this->writer('{"description":"d"}')->write(new ContentSeo(ref: 'page:about'), $draft, 'h');

        self::assertStringContainsString('A regional museum in Lviv.', $this->lastSystemPrompt);
        self::assertStringContainsString('Open Tuesday to Sunday.', $this->lastSystemPrompt);
        self::assertStringContainsString('The museum courtyard in spring', $this->lastSystemPrompt, 'alt text is what a model can use about a picture');

        self::assertStringNotContainsString('semitexa.cms.blocks/v1', $this->lastSystemPrompt);
        self::assertStringNotContainsString('asset-9f3c', $this->lastSystemPrompt);
        self::assertStringNotContainsString('"layout"', $this->lastSystemPrompt);
        self::assertStringNotContainsString('<p>', $this->lastSystemPrompt);
    }

    #[Test]
    public function paragraphs_do_not_run_into_each_other_on_the_way_to_the_model(): void
    {
        // strip_tags() joins what was on either side of the tag it removes, so
        // two paragraphs arrived as one word with no space in it.
        $draft = new ContentDraft(
            ref: 'page:about',
            title: 'About',
            fields: [ContentField::html('body', 'Body', '<p>First</p><p>Second</p><ul><li>Third</li></ul>')],
            publicUrl: 'https://example.org/about',
        );

        $this->writer('{"description":"d"}')->write(new ContentSeo(ref: 'page:about'), $draft, 'h');

        self::assertStringContainsString('First Second Third', $this->lastSystemPrompt);
        self::assertStringNotContainsString('FirstSecond', $this->lastSystemPrompt);
    }

    private function draft(): ContentDraft
    {
        return new ContentDraft(
            ref: 'page:about',
            title: 'About',
            fields: [
                ContentField::line('heading', 'Heading', 'About the museum'),
                ContentField::html('body', 'Body', '<p>A regional museum in Lviv, <b>open Tuesday to Sunday</b>.</p>'),
            ],
            publicUrl: 'https://example.org/about',
        );
    }

    private function writer(string $reply, ?\Closure $onCall = null, bool $success = true, ?LlmProviderResolver $resolver = null): SeoWriter
    {
        $test = $this;
        $provider = new class($reply, $success, $onCall, $test) implements LlmProviderInterface {
            public function __construct(
                private string $reply,
                private bool $ok,
                private ?\Closure $onCall,
                private SeoWriterTest $test,
            ) {}

            public function name(): string
            {
                return 'fake';
            }

            public function baseUrl(): string
            {
                return '';
            }

            public function model(): string
            {
                return 'fake';
            }

            public function healthCheck(): bool
            {
                return true;
            }

            public function complete(LlmRequest $request): LlmResponse
            {
                ($this->onCall ?? static fn () => null)();
                $this->test->rememberPrompt($request->systemPrompt);

                return $this->ok
                    ? new LlmResponse($this->reply, true)
                    : new LlmResponse('', false, 'provider unreachable');
            }
        };

        $writer = new SeoWriter();
        (new \ReflectionProperty(SeoWriter::class, 'providers'))
            ->setValue($writer, $resolver ?? (new LlmProviderResolver())->withProvider($provider));
        (new \ReflectionProperty(SeoWriter::class, 'prompts'))->setValue($writer, $this->catalog());
        $this->log = new class implements LoggerInterface {
            /** @var list<array{string, array<string, mixed>}> */
            public array $warnings = [];

            public function warning(string $message, array $context = []): void
            {
                $this->warnings[] = [$message, $context];
            }

            public function error(string $message, array $context = []): void {}

            public function critical(string $message, array $context = []): void {}

            public function info(string $message, array $context = []): void {}

            public function notice(string $message, array $context = []): void {}

            public function debug(string $message, array $context = []): void {}
        };
        (new \ReflectionProperty(SeoWriter::class, 'logger'))->setValue($writer, $this->log);

        return $writer;
    }

    /** @var LoggerInterface&object{warnings: list<array{string, array<string, mixed>}>} */
    private LoggerInterface $log;

    /** @return list<array{string, array<string, mixed>}> */
    private function warnings(): array
    {
        /** @var list<array{string, array<string, mixed>}> */
        return $this->log->warnings ?? [];
    }

    public function rememberPrompt(string $system): void
    {
        $this->lastSystemPrompt = $system;
    }

    /** A one-entry repository so rendering stays hermetic. */
    private function catalog(): PromptRepositoryInterface
    {
        $templates = (new PromptRegistry())->buildFromClasses([SeoWriterPrompt::class]);

        return new class($templates) implements PromptRepositoryInterface {
            /** @param array<string, PromptTemplate> $templates */
            public function __construct(private array $templates) {}

            public function get(string $id): PromptTemplate
            {
                return $this->templates[$id];
            }

            public function tryGet(string $id): ?PromptTemplate
            {
                return $this->templates[$id] ?? null;
            }

            public function has(string $id): bool
            {
                return isset($this->templates[$id]);
            }

            public function all(): array
            {
                return array_values($this->templates);
            }
        };
    }
}
