<?php

namespace Tests\Feature\Routing;

use Illuminate\Routing\Route;
use Tests\TestCase;

/** A route whose handler was removed fails only when someone requests it; check them all here. */
class RouteActionsTest extends TestCase
{
    public function test_every_route_points_at_a_method_that_exists(): void
    {
        $missing = [];
        /** @var Route $route */
        foreach ($this->app['router']->getRoutes() as $route) {
            $action = $route->getActionName();
            if ($action === 'Closure' || ! str_contains($action, '@')) {
                continue;
            }
            [$class, $method] = explode('@', $action, 2);
            if (! method_exists($class, $method) && ! method_exists($class, '__call')) {
                $missing[] = implode('|', $route->methods()).' '.$route->uri().' -> '.$action;
            }
        }

        $this->assertSame([], $missing);
    }
}
