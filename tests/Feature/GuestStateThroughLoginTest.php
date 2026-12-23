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
use Illuminate\Support\Str;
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
use Tests\Support\TestStepTwoComponent;
use Tests\Support\TestStepTwoGuard;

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

/**
 * Bring a guest to step two of the checkout with saved state, and return their key.
 */
function guestAtStepTwo(): string
{
    browse('/shop/acme/checkout');
    browse('/put/Ada');
    TestStepOneGuard::$shouldPass = true;
    browse('/shop/acme/checkout')->assertRedirect('/shop/acme/checkout/step-two');

    return browse('/key')->getContent();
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
    TestStepTwoGuard::$shouldPass = false;
    app(WorkflowRegistrar::class)->clear();

    Workflow::flow('checkout')
        ->entersAt(name: 'checkout.start', path: '/shop/{shop}/checkout')
        ->finishesAt('done')
        ->historyMode('stack')
        ->step('step-one')
        ->goTo(TestStepOneComponent::class)
        ->unlessPasses(TestStepOneGuard::class)
        ->order(10)
        ->step('step-two')
        ->goTo(TestStepTwoComponent::class)
        ->unlessPasses(TestStepTwoGuard::class)
        ->order(20)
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
        Route::get('/done', fn () => 'Done')->name('done');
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

test('a guest resume link gives a new browser its own copy of step and state', function () {
    useRepository('eloquent');
    $store = app(WorkflowStateRepository::class);
    $linkKey = guestAtStepTwo();
    $store->setMetadata('checkout', $linkKey, ['source' => 'ad']);
    $state = stateFor($linkKey);

    switchBrowser();
    browse(workflow('checkout')->resumeUrlFor(userKey: $linkKey))->assertRedirect('/shop/acme/checkout/step-two');
    $ownKey = browse('/key')->getContent();

    expect($ownKey)->not->toBe($linkKey)->toStartWith('guest-');

    foreach ([$ownKey, $linkKey] as $key) {
        expect($store->getCurrentStep('checkout', $key))->toBe('step-two')
            ->and($store->getHistory('checkout', $key))->toBe(['step-one', 'step-two'])
            ->and($store->getMetadata('checkout', $key))->toBe(['source' => 'ad'])
            ->and(stateFor($key))->toBe($state);
    }
});

test('a resumed step component loads plain and encrypted properties', function () {
    useRepository('eloquent');

    browse('/secure');
    browse('/secret/hunter2');
    $linkKey = browse('/key')->getContent();
    app(WorkflowStateRepository::class)->setState('secure-flow', $linkKey, 'publicData', 'Ada');

    switchBrowser();
    browse(workflow('secure-flow')->resumeUrlFor(userKey: $linkKey))->assertRedirect('/secure/step-one');

    expect(stateFor($linkKey, 'secure-flow')['privateData'])->not->toContain('hunter2')
        ->and(stateFor(browse('/key')->getContent(), 'secure-flow'))->toBe(stateFor($linkKey, 'secure-flow'));
    browse('/secret')->assertSee('hunter2')->assertSee('Ada');
});

test('neither browser sees what the other enters after the link is opened', function () {
    useRepository('eloquent');
    $url = workflow('checkout')->resumeUrlFor(userKey: guestAtStepTwo());

    $original = switchBrowser();
    browse($url);
    browse('/put/Victim');

    $resumed = switchBrowser($original);
    browse('/state')->assertJsonFragment(['name' => 'Ada']);
    browse('/put/Creator');

    switchBrowser($resumed);
    browse('/state')->assertJsonFragment(['name' => 'Victim']);
});

test('opening the link again keeps newer progress', function () {
    useRepository('eloquent');
    $linkKey = guestAtStepTwo();
    app(WorkflowStateRepository::class)->setCurrentStep('checkout', $linkKey, 'step-one');
    $url = workflow('checkout')->resumeUrlFor(userKey: $linkKey);

    switchBrowser();
    browse($url)->assertRedirect('/shop/acme/checkout/step-one');
    browse('/put/Newer');
    browse('/shop/acme/checkout')->assertRedirect('/shop/acme/checkout/step-two');

    browse($url)->assertRedirect('/shop/acme/checkout/step-two');
    browse('/state')->assertJsonFragment(['name' => 'Newer']);
});

test('a visitor who has entered no data gets the state of the link', function () {
    useRepository('eloquent');
    $linkKey = guestAtStepTwo();
    TestStepOneGuard::$shouldPass = false;

    switchBrowser();
    browse('/shop/other/checkout')->assertRedirect('/shop/other/checkout/step-one');
    browse(workflow('checkout')->resumeUrlFor(userKey: $linkKey))->assertRedirect('/shop/acme/checkout/step-two');

    $ownKey = browse('/key')->getContent();
    expect(stateFor($ownKey))->toBe(stateFor($linkKey))
        ->and(app(WorkflowStateRepository::class)->getHistory('checkout', $ownKey))->toBe(['step-one', 'step-two']);
});

test('empty properties stored by viewing a step do not count as saved data', function () {
    useRepository('eloquent');
    browse('/secret/hunter2');
    $linkKey = browse('/key')->getContent();

    switchBrowser();
    browse('/secret');
    expect(stateFor(browse('/key')->getContent(), 'secure-flow'))->toHaveKey('privateData', null);

    browse(workflow('secure-flow')->resumeUrlFor(userKey: $linkKey));
    browse('/secret')->assertSee('hunter2');
});

test('a signed-in visitor gets a copy unless they have saved data', function (bool $hasData) {
    useRepository('eloquent');
    $linkKey = guestAtStepTwo();
    $linkState = stateFor($linkKey);
    TestStepOneGuard::$shouldPass = false;

    switchBrowser();
    browse('/login/1');

    if ($hasData) {
        browse('/shop/own/checkout');
        browse('/put/Existing');
    }

    browse(workflow('checkout')->resumeUrlFor(userKey: $linkKey))
        ->assertRedirect($hasData ? '/shop/own/checkout/step-one' : '/shop/acme/checkout/step-two');

    expect(stateFor(1)['name'])->toBe($hasData ? 'Existing' : 'Ada')
        ->and(stateFor($linkKey))->toBe($linkState);
})->with([false, true]);

test('a user ID link never copies that user\'s state', function (bool $signedIn) {
    useRepository('eloquent');
    browse('/login/1');
    guestAtStepTwo();

    switchBrowser();

    if ($signedIn) {
        browse('/login/2');
    }

    browse(workflow('checkout')->resumeUrlFor(userKey: 1))->assertRedirect('/shop/acme/checkout/step-two');

    browse('/state')->assertExactJson([]);
    expect(stateFor(1))->toHaveKey('name', 'Ada');
})->with([false, true]);

test('a guest who opens their own link keeps their state', function () {
    useRepository('eloquent');
    $linkKey = guestAtStepTwo();
    $state = stateFor($linkKey);

    browse(workflow('checkout')->resumeUrlFor(userKey: $linkKey))->assertRedirect('/shop/acme/checkout/step-two');

    expect(browse('/key')->getContent())->toBe($linkKey)
        ->and(stateFor($linkKey))->toBe($state);
});

test('a tampered or expired guest link is refused and copies nothing', function () {
    useRepository('eloquent');
    $linkKey = guestAtStepTwo();
    $url = workflow('checkout')->resumeUrlFor(userKey: $linkKey);

    switchBrowser();
    browse(str_replace($linkKey, 'guest-other', $url))->assertForbidden();
    browse($url.'0')->assertForbidden();
    browse(workflow('checkout')->resumeUrlFor(userKey: $linkKey, expiresInMinutes: -1))->assertForbidden();

    browse('/state')->assertExactJson([]);
});

test('a guest link whose state was claimed or completed has nothing to resume', function (string $ending) {
    useRepository('eloquent');
    browse('/secure');
    browse('/secret/hunter2');
    $linkKey = guestAtStepTwo();

    if ($ending === 'claimed') {
        browse('/login/1');
    } else {
        TestStepTwoGuard::$shouldPass = true;
        browse('/shop/acme/checkout')->assertRedirect('/done?shop=acme');
        browse('/secure')->assertRedirect('/done');
    }

    switchBrowser();
    browse(workflow('secure-flow')->resumeUrlFor(userKey: $linkKey))->assertRedirect('/secure');
    browse(workflow('checkout')->resumeUrlFor(userKey: $linkKey))->assertNotFound();
    browse('/state')->assertExactJson([]);
})->with(['claimed', 'completed']);

test('a user ID link without the required route parameters is not found', function () {
    useRepository('eloquent');

    browse(workflow('checkout')->resumeUrlFor(userKey: 1))->assertNotFound();
});

test('a user who claimed the state resumes it through the old guest link', function () {
    useRepository('eloquent');
    $url = workflow('checkout')->resumeUrlFor(userKey: guestAtStepTwo());
    browse('/login/1');

    switchBrowser();
    browse('/login/1');

    browse($url)->assertRedirect('/shop/acme/checkout/step-two');
    browse('/state')->assertJsonFragment(['name' => 'Ada']);
});
