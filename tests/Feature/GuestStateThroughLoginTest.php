<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Login;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Pixelworxio\LivewireWorkflows\Contracts\WorkflowStateRepository;
use Pixelworxio\LivewireWorkflows\Events\WorkflowAdvanced;
use Pixelworxio\LivewireWorkflows\Facades\Workflow;
use Pixelworxio\LivewireWorkflows\Registrar\WorkflowRegistrar;
use Pixelworxio\LivewireWorkflows\Support\RouteRegistrar;
use Pixelworxio\LivewireWorkflows\Support\WorkflowEngine;
use Pixelworxio\LivewireWorkflows\Support\WorkflowResolver;
use Tests\Support\TestComponentWithEncryption;
use Tests\Support\TestStepOneComponent;
use Tests\Support\TestStepOneGuard;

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

function useRepository(string $name): void
{
    config()->set('livewire-workflows.repository', $name);

    foreach ([WorkflowStateRepository::class, WorkflowEngine::class, WorkflowResolver::class] as $singleton) {
        app()->forgetInstance($singleton);
    }
}

function stateFor(string|int $userKey, string $flow = 'checkout'): array
{
    return app(WorkflowStateRepository::class)->getAllState($flow, $userKey);
}

beforeEach(function () {
    $this->sessionPath = sys_get_temp_dir().'/lvw-sessions-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->sessionPath);

    config()->set('session.driver', 'file');
    config()->set('session.files', $this->sessionPath);
    config()->set('auth.providers.users', ['driver' => 'eloquent', 'model' => User::class]);
    config()->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'users']);

    $this->loadWorkflowMigrations();
    Schema::create('users', function ($table) {
        $table->id();
        $table->string('password')->nullable();
        $table->rememberToken();
        $table->timestamps();
    });
    User::forceCreate(['id' => 1]);
    User::forceCreate(['id' => 2]);

    TestStepOneGuard::$shouldPass = false;
    app(WorkflowRegistrar::class)->clear();

    Workflow::flow('checkout')
        ->entersAt(name: 'checkout.start', path: '/shop/{shop}/checkout')
        ->finishesAt('done')
        ->historyMode('stack')
        ->step('step-one')
        ->goTo(TestStepOneComponent::class)
        ->unlessPasses(TestStepOneGuard::class)
        ->order(10)
        ->build();
    Workflow::flow('secure-flow')
        ->entersAt(name: 'secure-flow.start', path: '/secure')
        ->finishesAt('done')
        ->step('step-one')
        ->goTo(TestComponentWithEncryption::class)
        ->unlessPasses(TestStepOneGuard::class)
        ->order(10)
        ->build();

    app(RouteRegistrar::class)->register();

    Route::middleware('web')->group(function () {
        Route::get('/key', fn (Request $request) => workflowState('checkout')->forRequest($request)->getUserKey());
        Route::get('/state', fn (Request $request) => workflowState('checkout')->forRequest($request)->all());
        Route::get('/put/{value}', function (Request $request, string $value) {
            workflowState('checkout')->forRequest($request)->set('name', $value);
        });
        Route::get('/secret/{value?}', fn (?string $value = null) => Livewire::mount(
            TestComponentWithEncryption::class,
            $value ? ['privateData' => $value] : [],
        ));
        Route::get('/regenerate', function (Request $request) {
            $request->session()->regenerate(true);
        });
        Route::get('/login/{id}', fn (string $id) => (string) Auth::loginUsingId($id)->getKey());
        Route::get('/admin-login/{id}', fn (string $id) => (string) Auth::guard('admin')->loginUsingId($id)->getKey());
        // Keeps the session, as an app that does not invalidate it on logout would.
        Route::get('/logout', function () {
            Auth::logout();
        });
    });
});

afterEach(fn () => File::deleteDirectory($this->sessionPath));

dataset('repositories', ['eloquent', 'session']);

test('a guest gets one random key shared by every way of reading state', function (string $repository) {
    useRepository($repository);
    Event::fake([WorkflowAdvanced::class]);

    browse('/shop/acme/checkout')->assertRedirect('/shop/acme/checkout/step-one');
    $key = browse('/key')->getContent();
    browse('/secret/hunter2');

    expect($key)->toMatch('/^guest-[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/')
        ->and(stateFor($key, 'secure-flow'))->toHaveKey('privateData');
    Event::assertDispatched(WorkflowAdvanced::class, fn ($event) => $event->userKey === $key);
})->with('repositories');

test('guest state survives session regeneration', function (string $repository) {
    useRepository($repository);

    browse('/put/Ada');
    $sessionId = session()->getId();
    browse('/regenerate');

    expect(session()->getId())->not->toBe($sessionId);
    browse('/state')->assertExactJson(['name' => 'Ada']);
})->with('repositories');

test('login moves step, history, metadata, route parameters and state to the user', function (string $repository) {
    useRepository($repository);

    browse('/shop/acme/checkout');
    browse('/put/Ada');
    $guestKey = browse('/key')->getContent();
    app(WorkflowStateRepository::class)->setMetadata('checkout', $guestKey, ['source' => 'ad']);
    session()->save();

    browse('/login/1');
    $store = app(WorkflowStateRepository::class);

    expect($store->getCurrentStep('checkout', 1))->toBe('step-one')
        ->and($store->getHistory('checkout', 1))->toBe(['step-one'])
        ->and($store->getMetadata('checkout', 1))->toBe(['source' => 'ad'])
        ->and(stateFor(1))->toBe(['_route_parameters' => ['shop' => 'acme'], 'name' => 'Ada'])
        ->and(stateFor($guestKey))->toBe([])
        ->and($store->getCurrentStep('checkout', $guestKey))->toBeNull();
    browse('/state')->assertJsonFragment(['name' => 'Ada']);
})->with('repositories');

test('encrypted properties are moved as stored and still decrypt after login', function (string $repository) {
    useRepository($repository);

    browse('/secret/hunter2');
    $stored = stateFor(browse('/key')->getContent(), 'secure-flow')['privateData'];
    browse('/login/1');

    expect($stored)->not->toContain('hunter2')
        ->and(stateFor(1, 'secure-flow')['privateData'])->toBe($stored);
    browse('/secret')->assertSee('hunter2');
})->with('repositories');

test('state the user already has wins and the guest state is kept', function () {
    useRepository('eloquent');
    app(WorkflowStateRepository::class)->setState('checkout', 1, 'name', 'Existing');

    browse('/put/Guest');
    browse('/secret/hunter2');
    $guestKey = browse('/key')->getContent();
    browse('/login/1');

    expect(stateFor(1))->toBe(['name' => 'Existing'])
        ->and(stateFor($guestKey))->toBe(['name' => 'Guest'])
        ->and(stateFor(1, 'secure-flow'))->toHaveKey('privateData');
});

test('a second user on the same browser never receives the first user\'s state', function (string $repository, bool $firstUserHasState) {
    useRepository($repository);

    if ($firstUserHasState) {
        browse('/login/1');
        browse('/put/Existing');
        browse('/logout');
    }

    browse('/put/Ada');
    browse('/login/1');
    browse('/logout');
    browse('/state')->assertExactJson([]);
    browse('/login/2');
    browse('/state')->assertExactJson([]);

    expect(stateFor(1))->toBe(['name' => $firstUserHasState ? 'Existing' : 'Ada']);
})->with('repositories')->with([false, true]);

test('eloquent state keyed by the session ID moves to the guest key', function () {
    useRepository('eloquent');
    $store = app(WorkflowStateRepository::class);

    browse('/regenerate');
    $sessionId = session()->getId();
    $store->setCurrentStep('checkout', $sessionId, 'step-one');
    $store->setState('checkout', $sessionId, 'name', 'Ada');
    $store->setState('secure-flow', $sessionId, 'publicData', 'kept');

    browse('/state')->assertExactJson(['name' => 'Ada']);
    $key = browse('/key')->getContent();

    expect($key)->toStartWith('guest-')
        ->and($store->getCurrentStep('checkout', $key))->toBe('step-one')
        ->and(stateFor($key, 'secure-flow'))->toBe(['publicData' => 'kept'])
        ->and(stateFor($sessionId))->toBe([]);
});

test('session state keyed by an earlier session ID moves to the guest key', function () {
    useRepository('session');

    browse('/regenerate');
    app(WorkflowStateRepository::class)->setState('checkout', session()->getId(), 'name', 'Ada');
    session()->save();
    browse('/regenerate');

    browse('/state')->assertExactJson(['name' => 'Ada']);
    expect(browse('/key')->getContent())->toStartWith('guest-');
});

test('login on a guard the workflows do not read leaves guest state alone', function () {
    useRepository('eloquent');

    browse('/put/Ada');
    browse('/admin-login/1');

    expect(stateFor(1))->toBe([]);
    browse('/state')->assertExactJson(['name' => 'Ada']);
});

test('returning through a remember-me cookie claims the guest state', function () {
    useRepository('eloquent');
    User::find(1)->forceFill(['password' => 'hash', 'remember_token' => 'token'])->save();

    browse('/put/Ada');
    $this->withCookie(Auth::guard()->getRecallerName(), '1|token|hash');

    browse('/state')->assertExactJson(['name' => 'Ada']);
    expect(stateFor(1))->toBe(['name' => 'Ada']);
});

test('a storage failure is reported and does not break login', function () {
    useRepository('eloquent');
    browse('/put/Ada');
    Schema::drop('workflow_states');
    Exceptions::fake();

    browse('/login/1')->assertOk()->assertContent('1');

    Exceptions::assertReported(QueryException::class);
});

test('login without a session or guest key does not touch storage', function () {
    useRepository('eloquent');
    Schema::drop('workflow_states');
    Exceptions::fake();

    event(new Login('web', User::find(1), false));
    browse('/login/1')->assertOk();

    Exceptions::assertNothingReported();
});
