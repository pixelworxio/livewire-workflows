<?php

declare(strict_types=1);

namespace Pixelworxio\LivewireWorkflows\Support;

use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Pixelworxio\LivewireWorkflows\Contracts\GuardContract;
use Pixelworxio\LivewireWorkflows\Contracts\WorkflowStateRepository;
use Pixelworxio\LivewireWorkflows\Events\WorkflowAdvanced;
use Pixelworxio\LivewireWorkflows\Events\WorkflowCompleted;
use Pixelworxio\LivewireWorkflows\Events\WorkflowStateClearing;

/**
 * Core workflow execution engine.
 *
 * Uses Laravel's Pipeline to evaluate guards in order and determine
 * the next step or completion state. Handles state persistence and events.
 */
class WorkflowEngine
{
    public function __construct(
        protected WorkflowStateRepository $stateRepository,
        protected Pipeline $pipeline,
    ) {}

    /**
     * Determine the next step for the user in the workflow.
     *
     * @return string|null Step key or null if workflow is complete
     */
    public function nextStep(WorkflowDefinition $workflow, Request $request): ?string
    {
        $orderedSteps = $workflow->getOrderedSteps();

        foreach ($orderedSteps as $step) {
            if (! $step->hasGuard()) {
                continue;
            }

            $guard = app($step->guardClass);

            if (! $guard instanceof GuardContract) {
                continue;
            }

            // If guard fails (returns false), this is the next unmet step
            if (! $guard->passes($request)) {
                $guard->onFail($request);

                return $step->key;
            }

            // Guard passed - step can be skipped
            $guard->onPass($request);
        }

        // All guards passed - workflow is complete
        return null;
    }

    /**
     * Get the previous step key based on current step.
     */
    public function previousStep(WorkflowDefinition $workflow, string $currentKey, Request $request): ?string
    {
        $userKey = $this->getUserKey($request, $workflow);

        if ($workflow->hasHistory()) {
            $runKey = app(WorkflowRuns::class)->key($workflow->flow, $request, $userKey);
            $history = $this->stateRepository->getHistory($runKey, $userKey);

            // Histories stored by 1.0.0 may repeat steps; the first occurrence always leads back to the start.
            $index = array_search($currentKey, $history, true);

            if ($index > 0) {
                return $history[$index - 1];
            }

            // At the start of history, falling back to a step visited later would loop.
            if ($index === 0 && $this->hasVisitedEarlierStep($workflow, $currentKey, $history)) {
                return null;
            }
        }

        // Fall back to ordered previous step
        $previousStep = $workflow->getPreviousStep($currentKey);

        return $previousStep?->key;
    }

    /**
     * Advance the workflow to a specific step.
     */
    public function advanceTo(WorkflowDefinition $workflow, string $toKey, Request $request): void
    {
        $userKey = $this->getUserKey($request, $workflow);
        $runKey = app(WorkflowRuns::class)->keyForWriting($workflow->flow, $request, $userKey);
        $fromKey = $this->stateRepository->getCurrentStep($runKey, $userKey);

        // Call onExit for previous step's guard
        if ($fromKey !== null) {
            $fromStep = $workflow->getStep($fromKey);
            if ($fromStep?->hasGuard()) {
                $guard = app($fromStep->guardClass);
                if ($guard instanceof GuardContract) {
                    $guard->onExit($request);
                }
            }
        }

        // Update current step
        $this->stateRepository->setCurrentStep($runKey, $userKey, $toKey);

        // Add to history if enabled
        if ($workflow->hasHistory()) {
            $this->recordInHistory($runKey, $userKey, $toKey);
        }

        // Call onEnter for new step's guard
        $toStep = $workflow->getStep($toKey);
        if ($toStep?->hasGuard()) {
            $guard = app($toStep->guardClass);
            if ($guard instanceof GuardContract) {
                $guard->onEnter($request);
            }
        }

        // Fire event
        event(new WorkflowAdvanced(
            flow: $workflow->flow,
            userKey: $userKey,
            fromKey: $fromKey,
            toKey: $toKey,
        ));
    }

    /**
     * Mark a workflow as completed.
     */
    public function complete(WorkflowDefinition $workflow, Request $request): void
    {
        $userKey = $this->getUserKey($request, $workflow);

        $runs = app(WorkflowRuns::class);
        $run = $runs->current($workflow->flow, $request, $userKey);

        // Get state data before clearing
        $stateData = $this->stateRepository->getAllState($runs->keyFor($workflow->flow, $run), $userKey);

        if (! empty($stateData)) {
            event(new WorkflowStateClearing(
                flow: $workflow->flow,
                userKey: $userKey,
                stateData: $stateData,
            ));
        }

        // Clear the state of this run only
        $runs->clear($workflow->flow, $userKey, $run);

        // Fire completion event
        event(new WorkflowCompleted(
            flow: $workflow->flow,
            userKey: $userKey,
        ));
    }

    /**
     * Get progress information for a workflow.
     */
    public function progress(WorkflowDefinition $workflow, Request $request): array
    {
        $orderedSteps = $workflow->getOrderedSteps();
        $totalSteps = count($orderedSteps);
        $completedSteps = 0;
        $currentStepKey = null;
        $nextStepKey = null;

        foreach ($orderedSteps as $step) {
            if (! $step->hasGuard()) {
                $completedSteps++;

                continue;
            }

            $guard = app($step->guardClass);

            if (! $guard instanceof GuardContract) {
                continue;
            }

            if ($guard->passes($request)) {
                $completedSteps++;
            } else {
                if (is_null($nextStepKey)) {
                    $nextStepKey = $step->key;
                }
                break;
            }
        }

        $userKey = $this->getUserKey($request, $workflow);
        $runKey = app(WorkflowRuns::class)->key($workflow->flow, $request, $userKey);
        $currentStepKey = $this->stateRepository->getCurrentStep($runKey, $userKey);

        return [
            'total' => $totalSteps,
            'completed' => $completedSteps,
            'remaining' => $totalSteps - $completedSteps,
            'percentage' => $totalSteps > 0 ? round(($completedSteps / $totalSteps) * 100, 2) : 0,
            'current_step' => $currentStepKey,
            'next_step' => $nextStepKey,
            'is_complete' => $nextStepKey === null,
        ];
    }

    /**
     * Push a step onto the history stack, or unwind to it if it is already there.
     */
    protected function recordInHistory(string $runKey, string|int $userKey, string $toKey): void
    {
        $history = $this->stateRepository->getHistory($runKey, $userKey);

        if (! in_array($toKey, $history, true)) {
            $this->stateRepository->pushHistory($runKey, $userKey, $toKey);

            return;
        }

        while (array_pop($history) !== $toKey) {
            $this->stateRepository->popHistory($runKey, $userKey);
        }
    }

    /**
     * Determine whether any step ordered before the given step is in the history.
     *
     * @param  array<string>  $history
     */
    protected function hasVisitedEarlierStep(WorkflowDefinition $workflow, string $currentKey, array $history): bool
    {
        while ($step = $workflow->getPreviousStep($currentKey)) {
            if (in_array($step->key, $history, true)) {
                return true;
            }

            $currentKey = $step->key;
        }

        return false;
    }

    /**
     * Get the user key for state persistence.
     */
    protected function getUserKey(Request $request, $workflow): string|int
    {
        return app(UserKeyResolver::class)->resolve($request);
    }
}
