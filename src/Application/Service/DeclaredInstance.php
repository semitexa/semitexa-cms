<?php

declare(strict_types=1);

namespace Semitexa\Cms\Application\Service;

use Psr\Container\ContainerInterface;
use Semitexa\Core\Container\PropertyInjector;
use Semitexa\Core\Log\StaticLoggerBridge;

/**
 * Builds what a module declared by an attribute: an editor, a translator, a collection or a site map. One that is a service
 * comes from the container. Any other is built with `new` and given what it asks for with #[InjectAsReadonly].
 */
final class DeclaredInstance
{
    /**
     * Null for one that cannot be built: it is left out, and the log says which and why. Put together without its services it
     * would fail on a page, where nothing names the cause.
     */
    public static function of(string $class, ?ContainerInterface $container): ?object
    {
        try {
            if ($container?->has($class) === true) {
                $service = $container->get($class);

                return is_object($service) ? $service : null;
            }
            if (!class_exists($class)) {
                throw new \LogicException('There is no such class');
            }
            $instance = new $class();
            if ($container !== null) {
                PropertyInjector::inject($instance, $container);
            }

            return $instance;
        } catch (\Throwable $e) {
            StaticLoggerBridge::error('cms', 'What a module declared could not be built, and is left out', ['class' => $class, 'exception' => $e::class, 'message' => $e->getMessage()]);

            return null;
        }
    }
}
