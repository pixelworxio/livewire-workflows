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
     * Redirects to the user's current step, or to the workflow entry route
     * if no step has been recorded yet. Responds with 404 when the route
     * parameters those routes need are no longer stored.
     */
    public function __invoke(Request $request, string $flow, string $userKey): RedirectResponse
    {
        $workflow = $this->registrar->get($flow);

        // Only guest state may be copied. A user's state must not reach whoever opens their link.
        if (str_starts_with($userKey, 'guest-')) {
            $userKeys = app(UserKeyResolver::class);
            $visitorKey = $userKeys->resolve($request);

            if ($userKey !== (string) $visitorKey) {
                $userKeys->copyGuestState($flow, $userKey, $visitorKey);
            }

            $userKey = $visitorKey;
        }

        $currentStep = $this->stateRepository->getCurrentStep($flow, $userKey);
        $routeParameters = $this->stateRepository->getState($flow, $userKey, '_route_parameters', []);
        $routeParameters = is_array($routeParameters) ? $routeParameters : [];

        $routeName = $currentStep && $workflow->getStep($currentStep)
            ? $workflow->getStepRouteName($currentStep)
            : $workflow->entryRouteName;

        try {
            return redirect()->route($routeName, $routeParameters);
        } catch (UrlGenerationException) {
            abort(404);
        }
    }
}
