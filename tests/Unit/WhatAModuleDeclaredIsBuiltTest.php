<?php

declare(strict_types=1);

namespace Semitexa\Cms\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Semitexa\Cms\Application\Service\ContentSurfaceRegistry;
use Semitexa\Cms\Application\Service\SiteMapProjector;
use Semitexa\Cms\Attribute\AsContentEditor;
use Semitexa\Cms\Attribute\AsSiteMap;
use Semitexa\Cms\Domain\Contract\ContentEditorInterface;
use Semitexa\Cms\Domain\Contract\SiteMapProviderInterface;
use Semitexa\Cms\Domain\Model\ContentDraft;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Support\ProjectRoot;

/**
 * An editor and a site map are found by their attribute, and need not be services. Built with `new`, they went without what
 * they asked for, and so did a service the container could not build: the page failed far from the cause.
 */
final class WhatAModuleDeclaredIsBuiltTest extends TestCase
{
    private mixed $discovered;
    private mixed $logger;

    /** @var list<array<array-key, mixed>> what the log was told */
    private array $told = [];

    protected function setUp(): void
    {
        (new ClassDiscovery())->findClassesWithAttribute(AsContentEditor::class);
        $caches = new \ReflectionProperty(ClassDiscovery::class, 'sharedAttributeCaches');
        $this->discovered = $caches->getValue();
        $caches->setValue(null, [ProjectRoot::get() => [
            AsContentEditor::class => [EditorThatAsksForItsRows::class],
            AsSiteMap::class => [MapThatAsksForItsRows::class],
        ]]);
        $this->logger = (new \ReflectionProperty(StaticLoggerBridge::class, 'logger'))->getValue();
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(function (string $message, array $context): void {
            $this->told[] = $context;
        });
        StaticLoggerBridge::set($logger);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(ClassDiscovery::class, 'sharedAttributeCaches'))->setValue(null, $this->discovered);
        (new \ReflectionProperty(StaticLoggerBridge::class, 'logger'))->setValue(null, $this->logger);
    }

    #[Test]
    public function one_that_is_no_service_is_given_what_it_asks_for(): void
    {
        $container = self::containerOf([\ArrayObject::class => new \ArrayObject(['title' => 'From the rows'])]);

        self::assertSame('From the rows', self::editors($container)->editor('rows')?->load('rows:1')?->title);
        self::assertSame(['From the rows'], array_map(static fn (SiteMapProviderInterface $map): string => $map->siteTitle(), self::maps($container)->providers()));
        self::assertSame([], $this->told);
    }

    #[Test]
    public function a_service_comes_from_the_container(): void
    {
        $editor = new EditorThatAsksForItsRows();
        $map = new MapThatAsksForItsRows();
        $container = self::containerOf([EditorThatAsksForItsRows::class => $editor, MapThatAsksForItsRows::class => $map]);

        self::assertSame($editor, self::editors($container)->editor('rows'));
        self::assertSame([$map], self::maps($container)->providers());
    }

    #[Test]
    public function one_the_container_cannot_build_is_left_out_and_the_log_says_why(): void
    {
        $cause = new \RuntimeException('The rows are away');
        $container = self::containerOf([EditorThatAsksForItsRows::class => $cause, MapThatAsksForItsRows::class => $cause]);

        self::assertNull(self::editors($container)->editor('rows'));
        self::assertSame([], self::maps($container)->providers());
        self::assertSame([
            [EditorThatAsksForItsRows::class, 'The rows are away'],
            [MapThatAsksForItsRows::class, 'The rows are away'],
        ], array_map(static fn (array $context): array => [$context['class'] ?? null, $context['message'] ?? null], $this->told));
    }

    #[Test]
    public function one_that_asks_for_what_nobody_has_is_left_out_by_the_name_of_the_property(): void
    {
        self::assertNull(self::editors(self::containerOf([]))->editor('rows'));
        self::assertCount(1, $this->told);
        $message = $this->told[0]['message'] ?? null;
        self::assertIsString($message);
        self::assertStringContainsString(EditorThatAsksForItsRows::class . '::$rows', $message);
    }

    /** A registry put together by hand has no container to ask. */
    #[Test]
    public function without_a_container_it_is_built_as_it_is(): void
    {
        self::assertInstanceOf(EditorThatAsksForItsRows::class, (new ContentSurfaceRegistry())->editor('rows'));
    }

    private static function editors(ContainerInterface $container): ContentSurfaceRegistry
    {
        $registry = new ContentSurfaceRegistry();
        (new \ReflectionProperty($registry, 'container'))->setValue($registry, $container);

        return $registry;
    }

    private static function maps(ContainerInterface $container): SiteMapProjector
    {
        $projector = new SiteMapProjector();
        (new \ReflectionProperty($projector, 'container'))->setValue($projector, $container);

        return $projector;
    }

    /** @param array<class-string, object> $services an exception is thrown instead of given */
    private static function containerOf(array $services): ContainerInterface
    {
        return new class ($services) implements ContainerInterface {
            /** @param array<class-string, object> $services */
            public function __construct(private readonly array $services) {}

            public function get(string $id): object
            {
                $service = $this->services[$id] ?? throw new class ($id) extends \RuntimeException implements NotFoundExceptionInterface {};

                return $service instanceof \Throwable ? throw $service : $service;
            }

            public function has(string $id): bool
            {
                return isset($this->services[$id]);
            }
        };
    }
}

/** No attribute here: setUp() names it, and the reference in docs would show it as the example of one. */
final class EditorThatAsksForItsRows implements ContentEditorInterface
{
    /** @var \ArrayObject<string, string> */
    #[InjectAsReadonly]
    protected \ArrayObject $rows;

    public function editorId(): string
    {
        return 'rows';
    }

    public function load(string $ref): ContentDraft
    {
        return new ContentDraft($ref, $this->rows['title'] ?? '', []);
    }

    public function save(string $ref, array $values): void {}
}

final class MapThatAsksForItsRows implements SiteMapProviderInterface
{
    /** @var \ArrayObject<string, string> */
    #[InjectAsReadonly]
    protected \ArrayObject $rows;

    public function siteRef(): string
    {
        return 'rows';
    }

    public function siteTitle(): string
    {
        return $this->rows['title'] ?? '';
    }

    public function workTitle(): ?string
    {
        return null;
    }

    public function watches(): array
    {
        return [];
    }

    public function places(): iterable
    {
        return [];
    }
}
