<?php

declare(strict_types=1);

namespace Pixelworxio\LivewireWorkflows\Registrar;

use Illuminate\Support\Facades\Log;
use Pixelworxio\LivewireWorkflows\Exceptions\InvalidWorkflowConfigurationException;
use Pixelworxio\LivewireWorkflows\Exceptions\WorkflowNotFoundException;
use Pixelworxio\LivewireWorkflows\Support\WorkflowDefinition;
use Throwable;

class WorkflowRegistrar
{
    protected array $workflows = [];

    protected array $pendingBuilders = [];

    /** @var array<string, Throwable> Skipped workflows and why, keyed by name. */
    protected array $invalid = [];

    public function flow(string $name): FlowBuilder
    {
        $builder = new FlowBuilder($name, $this);
        $this->pendingBuilders[$name] = $builder;
        unset($this->invalid[$name]);

        return $builder;
    }

    public function register(WorkflowDefinition $workflow): void
    {
        $this->workflows[$workflow->flow] = $workflow;
        unset($this->pendingBuilders[$workflow->flow]);
    }

    public function get(string $flow): WorkflowDefinition
    {
        $this->finalizePending($flow);

        if (! $this->has($flow)) {
            throw WorkflowNotFoundException::forFlow($flow);
        }

        return $this->workflows[$flow];
    }

    public function has(string $flow): bool
    {
        $this->finalizePending($flow);

        return isset($this->workflows[$flow]);
    }

    public function all(): array
    {
        $this->finalizeAllPending();

        return $this->workflows;
    }

    public function clear(): void
    {
        $this->workflows = [];
        $this->pendingBuilders = [];
        $this->invalid = [];
    }

    /**
     * Get the workflows that were skipped because their definition is invalid.
     *
     * @return array<string, Throwable>
     */
    public function invalid(): array
    {
        return $this->invalid;
    }

    /**
     * Whether an invalid workflow throws instead of being logged and skipped. Local
     * console commands carry on, so make:*, route:list and package discovery still run.
     */
    public function throwsOnInvalid(): bool
    {
        return app()->environment('testing')
            || (app()->environment('local') && ! app()->runningInConsole());
    }

    public function invalidException(string $flow, Throwable $e): InvalidWorkflowConfigurationException
    {
        return new InvalidWorkflowConfigurationException("Workflow '{$flow}' is invalid: {$e->getMessage()}", previous: $e);
    }

    protected function finalizePending(string $flow): void
    {
        if (isset($this->pendingBuilders[$flow])) {
            $this->finalize($flow, $this->pendingBuilders[$flow]);
        }
    }

    protected function finalizeAllPending(): void
    {
        foreach ($this->pendingBuilders as $flow => $builder) {
            // Definitions may be completed later, so one without finishesAt() is left pending.
            if (! $builder->isIncomplete()) {
                $this->finalize((string) $flow, $builder);
            }
        }
    }

    protected function finalize(string $flow, FlowBuilder $builder): void
    {
        try {
            $builder->build();
        } catch (Throwable $e) {
            if ($this->throwsOnInvalid()) {
                throw $this->invalidException($flow, $e);
            }

            // Dropping the builder means each workflow is logged once.
            unset($this->pendingBuilders[$flow]);
            $this->invalid[$flow] = $e;

            Log::error("Workflow '{$flow}' is invalid and was skipped: {$e->getMessage()}", [
                'workflow' => $flow,
                'exception' => $e,
            ]);
        }
    }
}
