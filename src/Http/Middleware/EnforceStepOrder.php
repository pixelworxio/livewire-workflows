<?php

declare(strict_types=1);

namespace Pixelworxio\LivewireWorkflows\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Pixelworxio\LivewireWorkflows\Registrar\WorkflowRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * Redirects a step request to the first unfinished earlier step, if there is one.
 *
 * Only asks guards whether they pass: no guard hooks, events, or state writes.
 */
class EnforceStepOrder
{
    public function __construct(
        protected WorkflowRegistrar $registrar,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('livewire-workflows.enforce_step_order', true)) {
            return $next($request);
        }

        $route = $request->route();
        ['flow' => $flow, 'step' => $requestedKey] = $route->getAction('workflow');
        $workflow = $this->registrar->get($flow);

        foreach ($workflow->getOrderedSteps() as $step) {
            if ($step->key === $requestedKey) {
                break;
            }

            $guard = $step->getGuard();

            if ($guard !== null && ! $guard->passes($request)) {
                // Raw URL values, so a bound {product:slug} stays a slug.
                return redirect()->route($workflow->getStepRouteName($step->key), $route->originalParameters());
            }
        }

        return $next($request);
    }
}
