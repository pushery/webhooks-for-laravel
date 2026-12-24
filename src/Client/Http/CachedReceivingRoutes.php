<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Client\Http;

use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\Route;

/**
 * Finds the receiving routes of a cached route collection without building any other route of the application.
 *
 * A cached collection holds each route as an array and builds the objects when it is asked for its routes, all of them
 * at once. The arrays name the controller, so the receiving routes are picked there, and only they are built. The
 * arrays are a protected property of the collection, and the framework has no method that hands them out. This class
 * extends the collection to read them, and for nothing else.
 *
 * @internal
 */
final class CachedReceivingRoutes extends CompiledRouteCollection
{
    /**
     * The cached receiving routes, and every route the application registered after it had loaded its cache. Those are
     * objects already, so the caller tells the receiving ones among them.
     *
     * @return list<Route>
     */
    public static function among(CompiledRouteCollection $collection): array
    {
        $routes = [];

        foreach ($collection->attributes as $name => $attributes) {
            $action = is_array($attributes) ? $attributes['action'] ?? null : null;

            if (! is_array($action) || ($action['controller'] ?? null) !== WebhookController::class) {
                continue;
            }

            $route = $collection->getByName((string) $name);

            if ($route instanceof Route) {
                $routes[] = $route;
            }
        }

        return [...$routes, ...array_values($collection->routes?->getRoutes() ?? [])];
    }
}
