<?php

declare(strict_types=1);

namespace Pixelworxio\LivewireWorkflows\Livewire\Concerns;

use Illuminate\Support\Facades\Crypt;
use Pixelworxio\LivewireWorkflows\Attributes\WorkflowName;
use Pixelworxio\LivewireWorkflows\Attributes\WorkflowState;
use Pixelworxio\LivewireWorkflows\Attributes\WorkflowStep;
use Pixelworxio\LivewireWorkflows\Contracts\WorkflowStateRepository;
use Pixelworxio\LivewireWorkflows\Support\UserKeyResolver;
use Pixelworxio\LivewireWorkflows\Support\WorkflowRuns;
use ReflectionClass;
use ReflectionProperty;

trait InteractsWithWorkflows
{
    protected ?string $workflowName = null;

    protected ?string $stepKey = null;

    /**
     * Track properties that have changed during this request to optimize syncing.
     *
     * @var array<string, bool>
     */
    protected array $workflowStateDirtyProperties = [];

    public function bootInteractsWithWorkflows(): void
    {
        if ($this->workflowName === null) {
            $reflection = new ReflectionClass($this);

            // First, check if the component class has a WorkflowStep attribute (preferred)
            $workflowStepAttributes = $reflection->getAttributes(WorkflowStep::class);
            if (! empty($workflowStepAttributes)) {
                $attribute = $workflowStepAttributes[0]->newInstance();
                $this->workflowName = $attribute->flow;
                $this->stepKey = $attribute->key;

                return;
            }

            // Second, check for WorkflowName attribute
            $workflowNameAttributes = $reflection->getAttributes(WorkflowName::class);
            if (! empty($workflowNameAttributes)) {
                $attribute = $workflowNameAttributes[0]->newInstance();
                $this->workflowName = $attribute->name;
            }

            // Fall back to auto-detection from route name
            $routeName = $this->getWorkflowRouteName();

            if ($this->workflowName === null && $routeName && str_contains($routeName, '.')) {
                $parts = explode('.', $routeName);
                if (count($parts) >= 2) {
                    $possibleFlow = $parts[0];

                    try {
                        $registrar = app(\Pixelworxio\LivewireWorkflows\Registrar\WorkflowRegistrar::class);
                        if ($registrar->has($possibleFlow)) {
                            $this->workflowName = $possibleFlow;
                        }
                    } catch (\Throwable $e) {
                        // Skip
                    }
                }
            }
        }

        // Detect step key from route if not already set
        if ($this->stepKey === null) {
            $routeName = $this->getWorkflowRouteName();

            if ($routeName && str_contains($routeName, '.')) {
                $parts = explode('.', $routeName);
                if (count($parts) >= 2) {
                    // The step key is everything after the first dot
                    array_shift($parts); // Remove the workflow name
                    if (! empty($parts)) {
                        $this->stepKey = implode('.', $parts);
                    }
                }
            }
        }
    }

    /**
     * Get the name of the route of this component's page, also during a Livewire update.
     */
    protected function getWorkflowRouteName(): ?string
    {
        return app(WorkflowRuns::class)->route(request())?->getName();
    }

    public function mountInteractsWithWorkflows(): void
    {
        if ($this->workflowName !== null) {
            $this->hydrateWorkflowState();
        }
    }

    /**
     * Hook into Livewire's updated lifecycle to proactively sync state
     * when properties change, ensuring persistence even if dehydration
     * doesn't complete normally.
     *
     * @param  mixed  $value
     */
    public function updatedInteractsWithWorkflows(string $propertyName, $value): void
    {
        if ($this->workflowName === null) {
            return;
        }

        // Check if this property has WorkflowState attribute
        $reflection = new ReflectionClass($this);

        try {
            $property = $reflection->getProperty($propertyName);
            $attributes = $property->getAttributes(WorkflowState::class);

            if (! empty($attributes)) {
                // Mark property as dirty
                $this->workflowStateDirtyProperties[$propertyName] = true;

                // Sync this specific property immediately
                $this->syncSpecificWorkflowProperty($property, $attributes[0]->newInstance());
            }
        } catch (\ReflectionException $e) {
            // Property might be nested (e.g., 'user.name')
            // In this case, let dehydration handle it
        }
    }

    /**
     * Dehydration hook as a fallback to ensure all state is persisted.
     * This catches any property changes that weren't tracked by the updated hook.
     */
    public function dehydrateInteractsWithWorkflows(): void
    {
        $this->syncWorkflowState();
    }

    public function setWorkflowName(string $workflowName): void
    {
        $this->workflowName = $workflowName;
        $this->hydrateWorkflowState();
    }

    public function getWorkflowName(): ?string
    {
        return $this->workflowName;
    }

    public function setStepKey(string $stepKey): void
    {
        $this->stepKey = $stepKey;
    }

    public function getStepKey(): ?string
    {
        return $this->stepKey;
    }

    public function continue(?string $flow = null): void
    {
        $flow = $flow ?? $this->workflowName;

        if ($flow === null) {
            throw new \InvalidArgumentException(
                'Workflow name must be provided or set via WorkflowName/WorkflowStep attribute or route detection.'
            );
        }

        $this->syncWorkflowState();
        $registrar = app(\Pixelworxio\LivewireWorkflows\Registrar\WorkflowRegistrar::class);
        $workflow = $registrar->get($flow);
        $routeParameters = $this->extractWorkflowRouteParameters($workflow);

        $this->redirect(route($workflow->entryRouteName, $routeParameters), navigate: true);
    }

    public function back(?string $flow = null, ?string $currentKey = null): void
    {
        $flow = $flow ?? $this->workflowName;
        $currentKey = $currentKey ?? $this->stepKey;

        if ($flow === null) {
            throw new \InvalidArgumentException(
                'Workflow name must be provided or set via WorkflowName/WorkflowStep attribute or route detection.'
            );
        }

        if ($currentKey === null) {
            throw new \InvalidArgumentException(
                'Current step key must be provided or set via WorkflowStep attribute or route detection.'
            );
        }

        $this->syncWorkflowState();
        $registrar = app(\Pixelworxio\LivewireWorkflows\Registrar\WorkflowRegistrar::class);
        $resolver = app(\Pixelworxio\LivewireWorkflows\Support\WorkflowResolver::class);
        $workflow = $registrar->get($flow);
        $previousRoute = $resolver->previousRouteNameFor($flow, $currentKey, request());

        if ($previousRoute === null) {
            return;
        }

        $routeParameters = $this->extractWorkflowRouteParameters($workflow);
        $this->redirect(route($previousRoute, $routeParameters), navigate: true);
    }

    /**
     * Manually sync current state to repository
     * Call this before navigation or when you want to persist state
     */
    public function syncState(): void
    {
        $this->syncWorkflowState();
    }

    protected function hydrateWorkflowState(): void
    {
        if ($this->workflowName === null) {
            return;
        }

        $repository = app(WorkflowStateRepository::class);
        $userKey = $this->getUserKey();
        $runKey = $this->getWorkflowRunKey();
        $reflection = new ReflectionClass($this);

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $attributes = $property->getAttributes(WorkflowState::class);

            if (empty($attributes)) {
                continue;
            }

            $attribute = $attributes[0]->newInstance();
            $stateKey = $this->getStateKey($property, $attribute);

            if ($repository->hasState($runKey, $userKey, $stateKey)) {
                $value = $repository->getState($runKey, $userKey, $stateKey);

                if ($attribute->encrypt && $value !== null) {
                    $value = Crypt::decrypt($value);
                }

                $this->{$property->getName()} = $value;
            }
        }
    }

    protected function syncWorkflowState(): void
    {
        if (! $this->workflowName) {
            return;
        }

        $repository = app(WorkflowStateRepository::class);
        $userKey = $this->getUserKey();
        $reflection = new ReflectionClass($this);

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $attributes = $property->getAttributes(WorkflowState::class);

            if (empty($attributes)) {
                continue;
            }

            $attribute = $attributes[0]->newInstance();
            $stateKey = $this->getStateKey($property, $attribute);
            $value = $this->{$property->getName()};

            if ($attribute->encrypt && $value !== null) {
                $value = Crypt::encrypt($value);
            }

            $repository->setState($runKey ??= $this->getWorkflowRunKey(forWriting: true), $userKey, $stateKey, $value);
        }

        // Clear dirty tracking after full sync
        $this->workflowStateDirtyProperties = [];
    }

    /**
     * Sync a specific property to the workflow state repository.
     * Used for immediate persistence when properties change.
     */
    protected function syncSpecificWorkflowProperty(ReflectionProperty $property, WorkflowState $attribute): void
    {
        if (! $this->workflowName) {
            return;
        }

        $repository = app(WorkflowStateRepository::class);
        $userKey = $this->getUserKey();

        $stateKey = $this->getStateKey($property, $attribute);
        $value = $this->{$property->getName()};

        if ($attribute->encrypt && $value !== null) {
            $value = Crypt::encrypt($value);
        }

        $repository->setState($this->getWorkflowRunKey(forWriting: true), $userKey, $stateKey, $value);
    }

    protected function getWorkflowState(string $key, mixed $default = null): mixed
    {
        if ($this->workflowName === null) {
            return $default;
        }

        $repository = app(WorkflowStateRepository::class);
        $userKey = $this->getUserKey();
        $value = $repository->getState($this->getWorkflowRunKey(), $userKey, $key);

        return $value ?? $default;
    }

    protected function putWorkflowState(string $key, mixed $value): void
    {
        if ($this->workflowName === null) {
            return;
        }

        $repository = app(WorkflowStateRepository::class);
        $userKey = $this->getUserKey();
        $repository->setState($this->getWorkflowRunKey(forWriting: true), $userKey, $key, $value);
    }

    protected function hasWorkflowState(string $key): bool
    {
        if ($this->workflowName === null) {
            return false;
        }

        $repository = app(WorkflowStateRepository::class);
        $userKey = $this->getUserKey();

        return $repository->hasState($this->getWorkflowRunKey(), $userKey, $key);
    }

    protected function forgetWorkflowState(string $key): void
    {
        if ($this->workflowName === null) {
            return;
        }

        $repository = app(WorkflowStateRepository::class);
        $userKey = $this->getUserKey();
        $repository->forgetState($this->getWorkflowRunKey(), $userKey, $key);
    }

    protected function clearWorkflowState(?string $namespace = null): void
    {
        if ($this->workflowName === null) {
            return;
        }

        $repository = app(WorkflowStateRepository::class);
        $userKey = $this->getUserKey();

        $repository->clearState($this->getWorkflowRunKey(), $userKey, $namespace);
    }

    protected function allWorkflowState(): array
    {
        if ($this->workflowName === null) {
            return [];
        }

        $repository = app(WorkflowStateRepository::class);
        $userKey = $this->getUserKey();

        return $repository->getAllState($this->getWorkflowRunKey(), $userKey);
    }

    protected function getStateKey(ReflectionProperty $property, WorkflowState $attribute): string
    {
        $key = $property->getName();

        if ($attribute->namespace !== null) {
            $key = $attribute->namespace.'.'.$key;
        }

        return $key;
    }

    protected function getUserKey(): string|int
    {
        return app(UserKeyResolver::class)->resolve(request());
    }

    /**
     * Get the repository key for the workflow run this component belongs to.
     */
    protected function getWorkflowRunKey(bool $forWriting = false): string
    {
        $runs = app(WorkflowRuns::class);

        return $forWriting
            ? $runs->keyForWriting($this->workflowName, request(), $this->getUserKey())
            : $runs->key($this->workflowName, request(), $this->getUserKey());
    }

    /**
     * Get the route parameters of the workflow run this component belongs to.
     *
     * @param  \Pixelworxio\LivewireWorkflows\Support\WorkflowDefinition  $workflow
     * @return array<string, string>
     */
    protected function extractWorkflowRouteParameters($workflow): array
    {
        return app(WorkflowRuns::class)->current($workflow->flow, request(), $this->getUserKey()) ?? [];
    }
}
