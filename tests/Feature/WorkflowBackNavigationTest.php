<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Pixelworxio\LivewireWorkflows\Contracts\WorkflowStateRepository;
use Pixelworxio\LivewireWorkflows\Facades\Workflow;
use Pixelworxio\LivewireWorkflows\Registrar\WorkflowRegistrar;
use Pixelworxio\LivewireWorkflows\Support\RouteRegistrar;
use Pixelworxio\LivewireWorkflows\Support\WorkflowEngine;
use Pixelworxio\LivewireWorkflows\Support\WorkflowResolver;
use Tests\Support\TestComponentWithWorkflowStepAttribute;
use Tests\Support\TestStepOneComponent;
use Tests\Support\TestStepOneGuard;
use Tests\Support\TestStepThreeComponent;
use Tests\Support\TestStepThreeGuard;
use Tests\Support\TestStepTwoComponent;
use Tests\Support\TestStepTwoGuard;

dataset('repositories', ['session', 'eloquent']);

beforeEach(function () {
    app(WorkflowRegistrar::class)->clear();

    Workflow::flow('onboarding')
        ->entersAt(name: 'onboarding.start', path: '/onboarding')
        ->finishesAt('dashboard')
        ->historyMode('stack')
        ->step('one')
        ->goTo(TestStepOneComponent::class)
        ->unlessPasses(TestStepOneGuard::class)
        ->order(10)
        ->step('two')
        ->goTo(TestStepTwoComponent::class)
        ->unlessPasses(TestStepTwoGuard::class)
        ->order(20)
        ->step('three')
        ->goTo(TestStepThreeComponent::class)
        ->unlessPasses(TestStepThreeGuard::class)
        ->order(30);

    Route::get('/dashboard', fn () => 'Dashboard')->name('dashboard');

    app(RouteRegistrar::class)->register();
    app('router')->getRoutes()->refreshNameLookups();

    $this->actingAs(new GenericUser(['id' => 1]));

    $this->useRepository = function (string $repository): void {
        config()->set('livewire-workflows.repository', $repository);

        foreach ([WorkflowStateRepository::class, WorkflowEngine::class, WorkflowResolver::class] as $singleton) {
            app()->forgetInstance($singleton);
        }

        if ($repository === 'eloquent') {
            $this->loadWorkflowMigrations();
        }
    };

    // Visit the entry route while $step is the first unmet step.
    $this->enterAt = function (string $step): void {
        TestStepOneGuard::$shouldPass = $step !== 'one';
        TestStepTwoGuard::$shouldPass = $step !== 'two';
        TestStepThreeGuard::$shouldPass = $step !== 'three';

        $this->get('/onboarding')->assertRedirect(route("onboarding.{$step}"));
    };

    $this->history = fn (): array => app(WorkflowStateRepository::class)->getHistory('onboarding', 1);

    $this->previous = fn (string $step): ?string => workflow('onboarding')->previousRouteNameFor($step, request());
});

afterEach(function () {
    TestStepOneGuard::$shouldPass = false;
    TestStepTwoGuard::$shouldPass = false;
    TestStepThreeGuard::$shouldPass = false;
});

test('repeated back() walks to the first step', function (string $repository) {
    ($this->useRepository)($repository);
    ($this->enterAt)('one');
    ($this->enterAt)('two');
    ($this->enterAt)('three');

    $component = Livewire::test(TestComponentWithWorkflowStepAttribute::class);

    $component->call('back', 'onboarding', 'three')->assertRedirect(route('onboarding.two'));
    $component->call('back', 'onboarding', 'two')->assertRedirect(route('onboarding.one'));
    $component->call('back', 'onboarding', 'one')->assertNoRedirect();
})->with('repositories');

test('looking up the previous route does not change history', function (string $repository) {
    ($this->useRepository)($repository);
    ($this->enterAt)('one');
    ($this->enterAt)('two');

    expect(($this->previous)('two'))->toBe('onboarding.one')
        ->and(($this->previous)('two'))->toBe('onboarding.one')
        ->and(($this->history)())->toBe(['one', 'two']);
})->with('repositories');

test('going back then continuing keeps the stack correct', function (string $repository) {
    ($this->useRepository)($repository);
    ($this->enterAt)('one');
    ($this->enterAt)('two');
    ($this->enterAt)('three');

    expect(($this->previous)('three'))->toBe('onboarding.two');

    ($this->enterAt)('three');

    expect(($this->history)())->toBe(['one', 'two', 'three'])
        ->and(($this->previous)('three'))->toBe('onboarding.two')
        ->and(($this->previous)('two'))->toBe('onboarding.one');
})->with('repositories');

test('refreshing the entry route adds no duplicates', function (string $repository) {
    ($this->useRepository)($repository);
    ($this->enterAt)('one');
    ($this->enterAt)('two');
    ($this->enterAt)('two');
    ($this->enterAt)('two');

    expect(($this->history)())->toBe(['one', 'two'])
        ->and(($this->previous)('two'))->toBe('onboarding.one');
})->with('repositories');

test('an earlier guard failing again unwinds to its step', function (string $repository) {
    ($this->useRepository)($repository);
    ($this->enterAt)('one');
    ($this->enterAt)('two');
    ($this->enterAt)('three');
    ($this->enterAt)('one');

    expect(($this->history)())->toBe(['one'])
        ->and(($this->previous)('one'))->toBeNull();

    ($this->enterAt)('three');

    expect(($this->history)())->toBe(['one', 'three'])
        ->and(($this->previous)('three'))->toBe('onboarding.one');
})->with('repositories');

test('a skipped step whose guard later fails does not bounce', function (string $repository) {
    ($this->useRepository)($repository);
    ($this->enterAt)('two');

    expect(($this->previous)('two'))->toBe('onboarding.one')
        ->and(($this->previous)('one'))->toBeNull();

    ($this->enterAt)('one');

    expect(($this->previous)('one'))->toBe('onboarding.two')
        ->and(($this->previous)('two'))->toBeNull();
})->with('repositories');

test('stored histories with duplicates still walk back to the first step', function (string $repository, array $stored) {
    ($this->useRepository)($repository);

    foreach ($stored as $step) {
        app(WorkflowStateRepository::class)->pushHistory('onboarding', 1, $step);
    }

    expect(($this->previous)('three'))->toBe('onboarding.two')
        ->and(($this->previous)('two'))->toBe('onboarding.one')
        ->and(($this->previous)('one'))->toBeNull();

    ($this->enterAt)('two');

    expect(($this->previous)('two'))->toBe('onboarding.one')
        ->and(($this->previous)('one'))->toBeNull();
})->with('repositories')->with([
    'refreshed entry route' => [['one', 'one', 'two', 'two', 'three', 'three']],
    'back then continue' => [['one', 'two', 'three', 'two', 'three']],
    'earlier guard failed again' => [['one', 'two', 'three', 'one', 'two', 'three']],
]);
