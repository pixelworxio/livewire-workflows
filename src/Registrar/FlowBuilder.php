<?php

declare(strict_types=1);

namespace Pixelworxio\LivewireWorkflows\Registrar;

use Pixelworxio\LivewireWorkflows\Exceptions\InvalidWorkflowConfigurationException;
use Pixelworxio\LivewireWorkflows\Support\WorkflowDefinition;

class FlowBuilder
{
    protected ?string $entryName = null;

    protected ?string $entryPath = null;

    protected ?string $finishRoute = null;

    protected string $historyMode = 'none';

    protected array|\Closure|null $middleware = null;

    protected ?StepBuilder $currentStep = null;

    public array $steps = [];

    protected bool $isBuilt = false;

    /** The first definition error, kept until build() where it is not thrown at once. */
    protected ?\Throwable $failure = null;

    public function __construct(
        protected string $flow,
        protected WorkflowRegistrar $registrar
    ) {}

    public function entersAt(string $name, string $path): static
    {
        $this->entryName = $name;
        $this->entryPath = $path;

        return $this;
    }

    public function finishesAt(string $route): static
    {
        $this->finishRoute = $route;

        // Eager validation: if entryName is not set, fail immediately
        if ($this->entryName === null) {
            $this->reject(new InvalidWorkflowConfigurationException(
                "Workflow '{$this->flow}' must define an entry route using entersAt()."
            ));
        }

        return $this;
    }

    public function historyMode(string $mode): static
    {
        if (! in_array($mode, ['none', 'stack'])) {
            $this->reject(new InvalidWorkflowConfigurationException(
                "History mode must be 'none' or 'stack', '{$mode}' given."
            ));
        }

        $this->historyMode = $mode;

        return $this;
    }

    /**
     * Set middleware for this workflow.
     *
     * @param  array|\Closure  $middleware  Array of middleware or a closure that returns middleware
     */
    public function middleware(array|\Closure $middleware): static
    {
        $this->middleware = $middleware;

        return $this;
    }

    public function step(string $key): StepBuilder
    {
        if ($this->currentStep !== null) {
            try {
                $stepDef = $this->currentStep->build();
                $this->steps[$stepDef->key] = $stepDef;
            } catch (\Throwable $e) {
                $this->reject($e);
            }
        }

        $this->currentStep = new StepBuilder($key, $this->flow, $this);

        return $this->currentStep;
    }

    public function build(): WorkflowDefinition
    {
        if ($this->isBuilt) {
            return $this->registrar->get($this->flow);
        }

        if ($this->failure !== null) {
            throw $this->failure;
        }

        if ($this->currentStep !== null) {
            $stepDef = $this->currentStep->build();
            $this->steps[$stepDef->key] = $stepDef;
            $this->currentStep = null;
        }

        if ($this->entryName === null || $this->entryPath === null) {
            throw new InvalidWorkflowConfigurationException(
                "Workflow '{$this->flow}' must define an entry route using entersAt()."
            );
        }

        if ($this->finishRoute === null) {
            throw new InvalidWorkflowConfigurationException(
                "Workflow '{$this->flow}' must define a finish route using finishesAt()."
            );
        }

        $workflow = new WorkflowDefinition(
            flow: $this->flow,
            entryRouteName: $this->entryName,
            entryPath: $this->entryPath,
            finishRoute: $this->finishRoute,
            historyMode: $this->historyMode,
            steps: $this->steps,
            middleware: $this->middleware
        );

        $this->registrar->register($workflow);
        $this->isBuilt = true;

        return $workflow;
    }

    /** Whether the definition is still waiting for finishesAt() and has no errors so far. */
    public function isIncomplete(): bool
    {
        return $this->finishRoute === null && $this->failure === null;
    }

    /**
     * Report an error found while the definition is being written. Throwing here would
     * stop the rest of routes/workflows.php, so where errors are logged it waits for build().
     */
    protected function reject(\Throwable $e): void
    {
        if ($this->registrar->throwsOnInvalid()) {
            throw $this->registrar->invalidException($this->flow, $e);
        }

        $this->failure ??= $e;
    }

    public function __destruct()
    {
        if (! $this->isBuilt && $this->finishRoute !== null) {
            try {
                $this->build();
            } catch (\Throwable $e) {
                // The registrar reports invalid workflows. Throwing from a destructor is not safe.
            }
        }
    }
}
