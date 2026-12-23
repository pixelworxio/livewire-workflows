<?php

declare(strict_types=1);

namespace Pixelworxio\LivewireWorkflows\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Pixelworxio\LivewireWorkflows\Contracts\WorkflowStateRepository;
use Pixelworxio\LivewireWorkflows\Registrar\WorkflowRegistrar;
use Pixelworxio\LivewireWorkflows\Support\UserKeyResolver;
use Pixelworxio\LivewireWorkflows\Support\WorkflowRuns;

/**
 * Handles signed resume URL requests for workflow flows.
 *
 * Signature validation is handled by the 'signed' route middleware.
 * A guest link first gives the visitor their own copy of the guest's state.
 */
class WorkflowResumeController extends Controller
{
    public function __construct(
        protected WorkflowStateRepository $stateRepository,
        protected WorkflowRegistrar $registrar,
    ) {}

    /**
     * Handle a workflow resume request.
     *
     * Redirects to the user's current step in the run the link was made for,
     * or to the workflow entry route if no step has been recorded yet.
     * Responds with 404 when the route parameters those routes need are unknown.
     */
    public function __invoke(Request $request, string $flow, string $userKey): RedirectResponse
    {
        $workflow = $this->registrar->get($flow);
        $runs = app(WorkflowRuns::class);

        // Links made by v1.0.0 do not name a run.
        $run = $runs->latest($flow, $userKey);
        $linkedRun = json_decode((string) $request->query('run'), true);

        if (is_array($linkedRun)) {
            $run = $runs->normalize($flow, $linkedRun);
        }

        // Only guest state may be copied. A user's state must not reach whoever opens their link.
        if (str_starts_with($userKey, 'guest-')) {
            $userKeys = app(UserKeyResolver::class);
            $visitorKey = $userKeys->resolve($request);

            if ($userKey !== (string) $visitorKey) {
                $userKeys->copyGuestState($flow, $userKey, $visitorKey, $run);
            }

            $userKey = $visitorKey;
            $run ??= $runs->latest($flow, $userKey);
        }

        $currentStep = $this->stateRepository->getCurrentStep($runs->keyFor($flow, $run), $userKey);

        $routeName = $currentStep && $workflow->getStep($currentStep)
            ? $workflow->getStepRouteName($currentStep)
            : $workflow->entryRouteName;

        try {
            return redirect()->route($routeName, $run ?? []);
        } catch (UrlGenerationException) {
            abort(404);
        }
    }
}
