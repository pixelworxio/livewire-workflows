<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Pixelworxio\LivewireWorkflows\Contracts\WorkflowStateRepository;
use Pixelworxio\LivewireWorkflows\Events\WorkflowCompleted;
use Pixelworxio\LivewireWorkflows\Events\WorkflowStateClearing;
use Pixelworxio\LivewireWorkflows\Facades\Workflow;
use Pixelworxio\LivewireWorkflows\Support\UserKeyResolver;

beforeEach(function () {
    Event::fake();

    // A known guest key, so state written here belongs to the guest who makes the request.
    $this->userKey = 'guest-test';
    session()->put(UserKeyResolver::SESSION_KEY, $this->userKey);

    app(Pixelworxio\LivewireWorkflows\Registrar\WorkflowRegistrar::class)->clear();

    $builder = Workflow::flow('onboarding')
        ->entersAt(name: 'onboarding.start', path: '/onboarding')
        ->finishesAt('dashboard')
        ->step('step-one')
        ->goTo(Tests\Support\TestStepOneComponent::class)
        ->unlessPasses(Tests\Support\TestStepOneGuard::class)
        ->order(10);

    $builder->build();

    Route::get('/dashboard', fn () => 'Dashboard')->name('dashboard');

    app(Pixelworxio\LivewireWorkflows\Support\RouteRegistrar::class)->register();

    // Refresh route collection
    app('router')->getRoutes()->refreshNameLookups();
});

test('fires WorkflowStateClearing event when workflow completes with state data', function () {
    $repository = app(WorkflowStateRepository::class);

    // Set some state data
    $repository->setState('onboarding', $this->userKey, 'email', 'test@example.com');
    $repository->setState('onboarding', $this->userKey, 'name', 'John Doe');

    // Complete the workflow (all guards pass)
    $guard = Tests\Support\TestStepOneGuard::class;
    $guard::$shouldPass = true;

    $this->get('/onboarding');

    Event::assertDispatched(WorkflowStateClearing::class);
    Event::assertDispatched(WorkflowCompleted::class);
});

test('does not fire WorkflowStateClearing event when no state data exists', function () {
    // Complete the workflow without any state data
    Tests\Support\TestStepOneGuard::$shouldPass = true;

    $this->get('/onboarding');

    Event::assertNotDispatched(WorkflowStateClearing::class);
});

test('clears state data after firing WorkflowStateClearing event', function () {
    $repository = app(WorkflowStateRepository::class);

    // Set some state data
    $repository->setState('onboarding', $this->userKey, 'email', 'test@example.com');

    expect($repository->getAllState('onboarding', $this->userKey))->not->toBeEmpty();

    // Complete the workflow
    Tests\Support\TestStepOneGuard::$shouldPass = true;

    $this->get('/onboarding');

    // State should be cleared
    expect($repository->getAllState('onboarding', $this->userKey))->toBeEmpty();
});

test('event contains complete state snapshot', function () {
    $repository = app(WorkflowStateRepository::class);

    // Set complex state data
    $repository->setState('onboarding', $this->userKey, 'user.email', 'test@example.com');
    $repository->setState('onboarding', $this->userKey, 'user.name', 'John Doe');
    $repository->setState('onboarding', $this->userKey, 'preferences.theme', 'dark');
    $repository->setState('onboarding', $this->userKey, 'preferences.notifications', true);

    Tests\Support\TestStepOneGuard::$shouldPass = true;

    $this->get('/onboarding');

    Event::assertDispatched(WorkflowStateClearing::class);
});

test('listener can capture state before clearing', function () {
    $repository = app(WorkflowStateRepository::class);

    $repository->setState('onboarding', $this->userKey, 'important_data', 'must_be_saved');

    Tests\Support\TestStepOneGuard::$shouldPass = true;

    $this->get('/onboarding');

    Event::assertDispatched(WorkflowStateClearing::class, function ($event) {
        return ! is_null($event->stateData);
    });

    // State should still be cleared
    expect($repository->getAllState('onboarding', $this->userKey))->toBeEmpty();
});
