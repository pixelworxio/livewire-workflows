<?php

declare(strict_types=1);

namespace Pixelworxio\LivewireWorkflows\Support;

use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Pixelworxio\LivewireWorkflows\Contracts\WorkflowStateRepository;
use Pixelworxio\LivewireWorkflows\Registrar\WorkflowRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Keeps runs of one workflow with different route parameters apart.
 *
 * Each run is stored under its own key, `{flow}#{hash of the parameters}`. The
 * workflow's plain key lists the runs a user has started, least recent first.
 * Workflows without route parameters have a single run, stored under the plain key.
 */
class WorkflowRuns
{
    protected const RUNS = '_runs';

    protected const ROUTE_PARAMETERS = '_route_parameters';

    protected const ORIGINAL_ROUTE = 'livewire-workflows.original_route';

    public function __construct(
        protected WorkflowRegistrar $registrar,
        protected WorkflowStateRepository $repository,
        protected Router $router,
    ) {}

    /**
     * Remember the page a Livewire component was rendered on, as update requests have their own URL.
     *
     * @param  array{memo: array<string, mixed>}  $snapshot  A snapshot whose checksum Livewire has verified
     */
    public static function rememberOriginalRoute(array $snapshot): void
    {
        request()->attributes->set(self::ORIGINAL_ROUTE, $snapshot['memo']);
    }

    /**
     * Get the key that holds the state of the run this request belongs to.
     */
    public function key(string $flow, Request $request, string|int $userKey): string
    {
        return $this->keyFor($flow, $this->current($flow, $request, $userKey));
    }

    /**
     * Get the same key as key(), and list the run as the user's most recent one.
     */
    public function keyForWriting(string $flow, Request $request, string|int $userKey): string
    {
        $parameters = $this->current($flow, $request, $userKey);
        $this->remember($flow, $userKey, $parameters);

        return $this->keyFor($flow, $parameters);
    }

    /**
     * Get the storage key for a run.
     *
     * @param  array<string, string>|null  $parameters  As returned by this class
     */
    public function keyFor(string $flow, ?array $parameters): string
    {
        if ($parameters === null) {
            return $flow;
        }

        ksort($parameters);

        return $flow.'#'.md5(http_build_query($parameters));
    }

    /**
     * Get the route parameters of the run this request belongs to.
     *
     * The URL decides. A request whose URL does not identify a run belongs to the
     * most recent one. Null means there is none, or the workflow has no parameters.
     *
     * @return array<string, string>|null
     */
    public function current(string $flow, Request $request, string|int $userKey): ?array
    {
        if (! $workflow = $this->withParameters($flow)) {
            return null;
        }

        $parameters = $this->fromRequest($workflow, $request);

        if ($parameters === null) {
            return $this->latest($flow, $userKey);
        }

        $this->open($flow, $userKey, $parameters);

        return $parameters;
    }

    /**
     * Get the route parameters of the user's most recent run.
     *
     * @return array<string, string>|null
     */
    public function latest(string $flow, string|int $userKey): ?array
    {
        $runs = $this->all($flow, $userKey);

        return $runs ? $runs[array_key_last($runs)] : null;
    }

    /**
     * Give a run the state that was saved before the user started any run, if there is some.
     *
     * @param  array<string, string>  $parameters
     */
    public function open(string $flow, string|int $userKey, array $parameters): void
    {
        // The usual case: nothing but the list of runs, so skip the other reads.
        if (array_keys($this->repository->getAllState($flow, $userKey)) === [self::RUNS]) {
            return;
        }

        $runs = $this->all($flow, $userKey);
        $unassigned = $this->repository->getAllState($flow, $userKey);
        unset($unassigned[self::RUNS]);

        // Parameters still stored here belong to another run, or could not be read.
        if (isset($unassigned[self::ROUTE_PARAMETERS]) || ($runs && ! $unassigned)) {
            return;
        }

        if ($this->move($flow, $userKey, $this->keyFor($flow, $parameters), $userKey)) {
            $this->store($flow, $userKey, [...$this->without($flow, $runs, $parameters), $parameters]);
        }
    }

    /**
     * List a run as the user's most recent one.
     *
     * @param  array<string, string>|null  $parameters
     */
    public function remember(string $flow, string|int $userKey, ?array $parameters): void
    {
        if ($parameters === null) {
            return;
        }

        $runs = $this->all($flow, $userKey);
        $others = $this->without($flow, $runs, $parameters);

        if ($runs !== [...$others, $parameters]) {
            $this->store($flow, $userKey, [...$others, $parameters]);
        }
    }

    /**
     * Clear everything stored for a run.
     *
     * @param  array<string, string>|null  $parameters
     */
    public function clear(string $flow, string|int $userKey, ?array $parameters): void
    {
        $this->repository->clear($this->keyFor($flow, $parameters), $userKey);

        if ($parameters !== null) {
            $this->store($flow, $userKey, $this->without($flow, $this->all($flow, $userKey), $parameters));
        }
    }

    /**
     * Move every run between user keys, except those the target already has.
     */
    public function moveAll(string $flow, string|int $from, string|int $to): void
    {
        $runs = $this->all($flow, $from);
        $targetRuns = $this->all($flow, $to);

        if (! $runs && ! $targetRuns) {
            $this->move($flow, $from, $flow, $to);
        }

        foreach ($runs as $parameters) {
            $key = $this->keyFor($flow, $parameters);

            if ($this->move($key, $from, $key, $to)) {
                $this->remember($flow, $to, $parameters);
                $this->clear($flow, $from, $parameters);
            }
        }
    }

    /**
     * Copy a run to another user key, replacing what is stored there.
     *
     * @param  array<string, string>|null  $parameters
     */
    public function copy(string $flow, string|int $from, string|int $to, ?array $parameters): void
    {
        $key = $this->keyFor($flow, $parameters);
        $source = $this->read($key, $from);

        if (! array_filter($source)) {
            return;
        }

        $this->repository->clear($key, $to);
        $this->write($key, $to, $source);
        $this->remember($flow, $to, $parameters);
    }

    /**
     * Reduce route parameters to the strings that appear in the workflow's URLs.
     *
     * Missing optional parameters are left out. Returns null when the workflow has
     * no parameters, or when a stored model does not hold the value used in the URL.
     *
     * @param  array<string, mixed>  $parameters
     * @return array<string, string>|null
     */
    public function normalize(string $flow, array $parameters): ?array
    {
        if (! $workflow = $this->withParameters($flow)) {
            return null;
        }

        $normalized = [];

        foreach ($workflow->routeParameters as $name) {
            $value = $parameters[$name] ?? null;

            if ($value instanceof UrlRoutable || is_array($value)) {
                $field = $this->router->getRoutes()->getByName($workflow->entryRouteName)?->bindingFieldFor($name);
                $value = $value instanceof UrlRoutable && $field === null ? $value->getRouteKey() : data_get($value, $field ?? '');

                if (! is_scalar($value)) {
                    return null;
                }
            }

            if ($value instanceof \BackedEnum) {
                $value = $value->value;
            }

            if ($value !== null) {
                $normalized[$name] = (string) $value;
            }
        }

        return $normalized;
    }

    /**
     * Get the parameters of the user's runs, least recent first.
     *
     * Up to v1.0.0 the plain key held a single run, which moves to its own key here.
     *
     * @return array<int, array<string, string>>
     */
    protected function all(string $flow, string|int $userKey): array
    {
        if (! $this->withParameters($flow)) {
            return [];
        }

        $state = $this->repository->getAllState($flow, $userKey);
        $runs = $state[self::RUNS] ?? [];
        $stored = (array) ($state[self::ROUTE_PARAMETERS] ?? []);
        $legacy = $stored ? $this->normalize($flow, $stored) : null;

        // Parameters the URLs no longer have, or listed already: leave the state where it is.
        if ($legacy === null || count($legacy) !== count($stored) || count($this->without($flow, $runs, $legacy)) < count($runs)) {
            return $runs;
        }

        if ($this->move($flow, $userKey, $this->keyFor($flow, $legacy), $userKey)) {
            $runs = [$legacy, ...$runs];
            $this->store($flow, $userKey, $runs);
        }

        return $runs;
    }

    /**
     * @param  array<int, array<string, string>>  $runs
     * @param  array<string, string>  $parameters
     * @return array<int, array<string, string>>
     */
    protected function without(string $flow, array $runs, array $parameters): array
    {
        $key = $this->keyFor($flow, $parameters);

        return array_values(array_filter($runs, fn (array $run) => $this->keyFor($flow, $run) !== $key));
    }

    /**
     * @param  array<int, array<string, string>>  $runs
     */
    protected function store(string $flow, string|int $userKey, array $runs): void
    {
        if ($runs) {
            $this->repository->setState($flow, $userKey, self::RUNS, $runs);

            return;
        }

        $this->repository->forgetState($flow, $userKey, self::RUNS);

        if (! array_filter($this->read($flow, $userKey))) {
            $this->repository->clear($flow, $userKey);
        }
    }

    /**
     * Get the run a URL identifies: any of the workflow's own routes does, as does
     * another route that has all of the workflow's parameters.
     *
     * @return array<string, string>|null
     */
    protected function fromRequest(WorkflowDefinition $workflow, Request $request): ?array
    {
        $route = $this->route($request);

        if (! $route?->hasParameters()) {
            return null;
        }

        // Raw URL values, so a bound {product:slug} stays a slug.
        $parameters = $this->normalize($workflow->flow, $route->originalParameters());
        $ownRoutes = [$workflow->entryRouteName, ...array_map($workflow->getStepRouteName(...), array_keys($workflow->steps))];

        return count($parameters ?? []) === count($workflow->routeParameters) || in_array($route->getName(), $ownRoutes, true)
            ? $parameters
            : null;
    }

    /**
     * Get the current route or, in a Livewire update, the route of the component's page.
     */
    protected function route(Request $request): ?Route
    {
        $original = $request->attributes->get(self::ORIGINAL_ROUTE);

        if ($original === null) {
            return $request->route();
        }

        if (is_array($original)) {
            $url = $request->getSchemeAndHttpHost().'/'.ltrim($original['path'] ?? '', '/');

            try {
                $original = $this->router->getRoutes()->match(Request::create($url, $original['method'] ?? 'GET'));
            } catch (HttpException) {
                $original = false;
            }

            $request->attributes->set(self::ORIGINAL_ROUTE, $original);
        }

        return $original ?: null;
    }

    protected function withParameters(string $flow): ?WorkflowDefinition
    {
        if (! $this->registrar->has($flow)) {
            return null;
        }

        $workflow = $this->registrar->get($flow);

        return $workflow->hasRouteParameters() ? $workflow : null;
    }

    /**
     * Move stored state between keys, unless the target already has some.
     */
    protected function move(string $flow, string|int $from, string $toFlow, string|int $to): bool
    {
        $source = $this->read($flow, $from);

        if (! array_filter($source) || array_filter($this->read($toFlow, $to))) {
            return false;
        }

        $this->write($toFlow, $to, $source);
        $this->repository->clear($flow, $from);

        return true;
    }

    /**
     * @return array{?string, array, array, array} Current step, history, metadata and state
     */
    protected function read(string $flow, string|int $key): array
    {
        $state = $this->repository->getAllState($flow, $key);
        unset($state[self::RUNS]);

        return [
            $this->repository->getCurrentStep($flow, $key),
            $this->repository->getHistory($flow, $key),
            $this->repository->getMetadata($flow, $key),
            $state,
        ];
    }

    /**
     * @param  array{?string, array, array, array}  $source  As returned by read()
     */
    protected function write(string $flow, string|int $to, array $source): void
    {
        [$currentStep, $history, $metadata, $state] = $source;

        if ($currentStep !== null) {
            $this->repository->setCurrentStep($flow, $to, $currentStep);
        }

        foreach ($history as $stepKey) {
            $this->repository->pushHistory($flow, $to, $stepKey);
        }

        if ($metadata) {
            $this->repository->setMetadata($flow, $to, $metadata);
        }

        foreach ($state as $key => $value) {
            $this->repository->setState($flow, $to, (string) $key, $value);
        }
    }
}
