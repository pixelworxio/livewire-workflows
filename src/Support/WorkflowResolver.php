<?php

declare(strict_types=1);

namespace Pixelworxio\LivewireWorkflows\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\URL;
use Pixelworxio\LivewireWorkflows\Contracts\WorkflowStateRepository;
use Pixelworxio\LivewireWorkflows\Registrar\WorkflowRegistrar;
use Pixelworxio\LivewireWorkflows\StateRepositories\EloquentWorkflowStateRepository;

/**
 * High-level workflow resolution and navigation helper.
 *
 * Provides public API methods for redirecting and retrieving workflow state.
 */
class WorkflowResolver
{
    public function __construct(
        protected WorkflowRegistrar $registrar,
        protected WorkflowEngine $engine,
        protected WorkflowStateRepository $stateRepository,
    ) {}

    /**
     * Get a workflow definition.
     */
    public function get(string $flow): WorkflowDefinition
    {
        return $this->registrar->get($flow);
    }

    /**
     * Redirect to the appropriate step or finish route.
     *
     * @param  string|null  $doneRoute  Optional override for finish route
     */
    public function redirect(string $flow, Request $request, ?string $doneRoute = null): RedirectResponse
    {
        $workflow = $this->registrar->get($flow);
        $nextStepKey = $this->engine->nextStep($workflow, $request);
        $routeParameters = $this->extractRouteParameters($request, $workflow);

        if ($nextStepKey === null) {
            // Workflow complete - don't store parameters since we're clearing state
            $this->engine->complete($workflow, $request);

            return Redirect::route($doneRoute ?? $workflow->finishRoute, $routeParameters);
        }

        // Store route parameters in workflow state for future navigation (only for ongoing workflows)
        if (! empty($routeParameters)) {
            $this->storeRouteParameters($flow, $request, $workflow, $routeParameters);
        }

        // Advance to next step
        $this->engine->advanceTo($workflow, $nextStepKey, $request);

        return Redirect::route($workflow->getStepRouteName($nextStepKey), $routeParameters);
    }

    /**
     * Get the next route name for a user.
     *
     * @param  string|null  $doneRoute  Optional override for finish route
     */
    public function nextRouteNameFor(string $flow, Request $request, ?string $doneRoute = null): string
    {
        $workflow = $this->registrar->get($flow);
        $nextStepKey = $this->engine->nextStep($workflow, $request);

        if ($nextStepKey === null) {
            return $doneRoute ?? $workflow->finishRoute;
        }

        return $workflow->getStepRouteName($nextStepKey);
    }

    /**
     * Get the previous route name relative to current step.
     */
    public function previousRouteNameFor(string $flow, string $currentKey, Request $request): ?string
    {
        $workflow = $this->registrar->get($flow);
        $previousStepKey = $this->engine->previousStep($workflow, $currentKey, $request);

        if ($previousStepKey === null) {
            return null;
        }

        return $workflow->getStepRouteName($previousStepKey);
    }

    /**
     * Generate a signed resume URL pointing to the user's current step.
     *
     * Requires the Eloquent state repository. Throws a RuntimeException if
     * the session or null repository is configured.
     *
     * @param  array<string, mixed>|null  $routeParameters  The run to resume; defaults to the most recent one
     *
     * @throws \RuntimeException if not using EloquentWorkflowStateRepository
     * @throws \InvalidArgumentException if neither $user nor $userKey is provided
     * @throws UrlGenerationException if a required route parameter is missing
     */
    public function resumeUrlFor(
        string $flow,
        ?Authenticatable $user = null,
        string|int|null $userKey = null,
        ?int $expiresInMinutes = null,
        ?array $routeParameters = null,
    ): string {
        if (! $this->stateRepository instanceof EloquentWorkflowStateRepository) {
            throw new \RuntimeException(
                'Resume links require the Eloquent state repository. Set WORKFLOWS_REPOSITORY=eloquent in your .env file.'
            );
        }

        $resolvedKey = $user?->getAuthIdentifier() ?? $userKey;

        if ($resolvedKey === null) {
            throw new \InvalidArgumentException(
                'You must provide either a $user (Authenticatable) or a $userKey to generate a resume URL.'
            );
        }

        $runs = app(WorkflowRuns::class);
        $run = $routeParameters === null
            ? $runs->latest($flow, $resolvedKey)
            : $runs->normalize($flow, $routeParameters);

        if ($routeParameters !== null && $run !== null) {
            // Fail here, not when the link is opened.
            route($this->registrar->get($flow)->entryRouteName, $run);
        }

        $expiresInMinutes ??= (int) config('livewire-workflows.resume.default_expires_minutes', 1440);

        return URL::temporarySignedRoute(
            'workflows.resume',
            now()->addMinutes($expiresInMinutes),
            ['flow' => $flow, 'userKey' => (string) $resolvedKey, 'run' => $run === null ? null : json_encode($run)],
        );
    }

    /**
     * Get progress information for a workflow.
     */
    public function progressFor(string $flow, Request $request): array
    {
        $workflow = $this->registrar->get($flow);

        return $this->engine->progress($workflow, $request);
    }

    /**
     * Get the route parameters of the run the current request belongs to.
     *
     * @return array<string, string>
     */
    protected function extractRouteParameters(Request $request, WorkflowDefinition $workflow): array
    {
        return app(WorkflowRuns::class)->current($workflow->flow, $request, $this->getUserKey($request, $workflow)) ?? [];
    }

    /**
     * Store route parameters in workflow state.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function storeRouteParameters(string $flow, Request $request, WorkflowDefinition $workflow, array $parameters): void
    {
        $userKey = $this->getUserKey($request, $workflow);
        $runKey = app(WorkflowRuns::class)->keyForWriting($flow, $request, $userKey);
        $this->stateRepository->setState($runKey, $userKey, '_route_parameters', $parameters);
    }

    /**
     * Get the user key for state persistence.
     */
    protected function getUserKey(Request $request, WorkflowDefinition $workflow): string|int
    {
        return app(UserKeyResolver::class)->resolve($request);
    }
}
