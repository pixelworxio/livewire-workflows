<?php

declare(strict_types=1);

namespace Pixelworxio\LivewireWorkflows\Attributes;

use Attribute;

/**
 * Attribute for declaring the workflow name on a Livewire component class.
 *
 * Add this attribute to the component class. Do not declare a $workflowName
 * property there: InteractsWithWorkflows already declares it.
 *
 * @example
 * ```php
 * use Pixelworxio\LivewireWorkflows\Attributes\WorkflowName;
 *
 * #[WorkflowName('onboarding')]
 * class VerifyEmailStep extends Component
 * {
 *     use InteractsWithWorkflows;
 * }
 * ```
 */
#[Attribute(Attribute::TARGET_CLASS)]
class WorkflowName
{
    /**
     * @param  string  $name  The workflow identifier
     */
    public function __construct(
        public readonly string $name,
    ) {}
}
