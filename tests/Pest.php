<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Pixelworxio\LivewireWorkflows\Contracts\WorkflowStateRepository;
use Pixelworxio\LivewireWorkflows\Support\WorkflowEngine;
use Pixelworxio\LivewireWorkflows\Support\WorkflowResolver;
use Tests\Browser\BrowserTestCase;
use Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Unit');
uses(BrowserTestCase::class)->in('Browser');

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

function createTestWorkflow(): void
{
    \Pixelworxio\LivewireWorkflows\Facades\Workflow::flow('test-flow')
        ->entersAt(name: 'test.start', path: '/test-flow')
        ->finishesAt('dashboard')
        ->historyMode('stack')
        ->step('step-one')
        ->goTo(\Pixelworx\LivewireWorkflows\Tests\Support\TestStepOneComponent::class)
        ->unlessPasses(\Pixelworx\LivewireWorkflows\Tests\Support\TestStepOneGuard::class)
        ->order(10)
        ->step('step-two')
        ->goTo(\Pixelworx\LivewireWorkflows\Tests\Support\TestStepTwoComponent::class)
        ->unlessPasses(\Pixelworx\LivewireWorkflows\Tests\Support\TestStepTwoGuard::class)
        ->order(20);
}

/**
 * Send a request as a browser would: only the session cookie carries over,
 * and nothing resolved for the previous request survives in memory.
 */
function browse(string $uri): TestResponse
{
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    Auth::forgetGuards();

    $response = test()->get($uri);
    test()->withCookie(config('session.cookie'), session()->getId());

    return $response;
}

/**
 * Switch to another browser, or a new one, and return the session ID of the one left behind.
 */
function switchBrowser(?string $sessionId = null): string
{
    $previous = session()->getId();
    test()->withCookie(config('session.cookie'), $sessionId ?? Str::random(40));

    return $previous;
}

function useRepository(string $name): void
{
    config()->set('livewire-workflows.repository', $name);

    foreach ([WorkflowStateRepository::class, WorkflowEngine::class, WorkflowResolver::class] as $singleton) {
        app()->forgetInstance($singleton);
    }
}
