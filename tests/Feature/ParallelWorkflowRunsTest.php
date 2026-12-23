<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Livewire;
use Pixelworxio\LivewireWorkflows\Attributes\WorkflowState;
use Pixelworxio\LivewireWorkflows\Attributes\WorkflowStep;
use Pixelworxio\LivewireWorkflows\Contracts\GuardContract;
use Pixelworxio\LivewireWorkflows\Contracts\WorkflowStateRepository;
use Pixelworxio\LivewireWorkflows\Events\WorkflowAdvanced;
use Pixelworxio\LivewireWorkflows\Events\WorkflowCompleted;
use Pixelworxio\LivewireWorkflows\Events\WorkflowStateClearing;
use Pixelworxio\LivewireWorkflows\Facades\Workflow;
use Pixelworxio\LivewireWorkflows\Livewire\Concerns\InteractsWithWorkflows;
use Pixelworxio\LivewireWorkflows\Registrar\WorkflowRegistrar;
use Pixelworxio\LivewireWorkflows\Support\RouteRegistrar;
use Pixelworxio\LivewireWorkflows\Support\WorkflowRuns;

#[Layout('runs-layout')]
abstract class RunStep extends Component
{
    use InteractsWithWorkflows;

    public function save(): void
    {
        $this->continue();
    }

    public function goBack(): void
    {
        $this->back();
    }

    public function startOver(): void
    {
        $this->reset();
        $this->clearWorkflowState();
        $this->skipRender();
    }

    public function dumpState(): array
    {
        return [$this->allWorkflowState(), workflowState('buy')->forRequest(request())->all()];
    }

    public function render(): string
    {
        return '<div>name:{{ $name ?? "" }} city:{{ $city ?? "" }}</div>';
    }
}

#[WorkflowStep(flow: 'buy', key: 'name')]
class RunNameStep extends RunStep
{
    #[WorkflowState]
    public ?string $name = null;
}

#[WorkflowStep(flow: 'buy', key: 'city')]
class RunCityStep extends RunStep
{
    #[WorkflowState(encrypt: true)]
    public ?string $city = null;
}

abstract class RunGuard implements GuardContract
{
    protected string $key;

    public function passes(Request $request): bool
    {
        return filled(workflowState('buy')->forRequest($request)->get($this->key));
    }

    public function onEnter(Request $request): void {}

    public function onExit(Request $request): void {}

    public function onPass(Request $request): void {}

    public function onFail(Request $request): void {}
}

class RunNameGuard extends RunGuard
{
    protected string $key = 'name';
}

class RunCityGuard extends RunGuard
{
    protected string $key = 'city';
}

class RunProduct extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}

function registerRunFlow(string $path = '/u/{user}/buy'): void
{
    app(WorkflowRegistrar::class)->clear();

    Workflow::flow('buy')
        ->entersAt(name: 'buy.start', path: $path)
        ->finishesAt('bought')
        ->historyMode('stack')
        ->step('name')
        ->goTo(RunNameStep::class)
        ->unlessPasses(RunNameGuard::class)
        ->order(10)
        ->step('city')
        ->goTo(RunCityStep::class)
        ->unlessPasses(RunCityGuard::class)
        ->order(20)
        ->build();

    app(RouteRegistrar::class)->register();
    app('router')->getRoutes()->refreshNameLookups();
}

function runKey(array $parameters): string
{
    ksort($parameters);

    return 'buy#'.md5(http_build_query($parameters));
}

function runStore(): WorkflowStateRepository
{
    return app(WorkflowStateRepository::class);
}

/**
 * Load a step page and return its component's snapshot, as the browser would keep it.
 */
function openStep(string $uri): string
{
    preg_match('/wire:snapshot="([^"]+)"/', browse($uri)->assertOk()->getContent(), $matches);

    return html_entity_decode($matches[1], ENT_QUOTES);
}

/**
 * Send one real Livewire update request, with one or more [snapshot, updates, method] parts.
 */
function sendUpdate(array ...$parts)
{
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    Auth::forgetGuards();

    $response = test()->withCredentials()->withHeader('X-Livewire', '1')->postJson(app('livewire')->getUpdateUri(), [
        'components' => array_map(fn (array $part) => [
            'snapshot' => $part[0],
            'updates' => $part[1],
            'calls' => isset($part[2]) ? [['path' => '', 'method' => $part[2], 'params' => [], 'metadata' => []]] : [],
        ], $parts),
    ]);
    test()->flushHeaders()->withCookie(config('session.cookie'), session()->getId());

    return $response;
}

function redirectOf($response, int $component = 0): ?string
{
    $url = $response->assertOk()->json("components.{$component}.effects.redirect");

    return $url === null ? null : str_replace('http://localhost', '', $url);
}

/**
 * Enter a name in a run, which brings it to step two.
 */
function reachCity(string $run, string $name): void
{
    browse("/u/{$run}/buy")->assertRedirect("/u/{$run}/buy/name");
    redirectOf(sendUpdate([openStep("/u/{$run}/buy/name"), ['name' => $name], 'save']));
    browse("/u/{$run}/buy")->assertRedirect("/u/{$run}/buy/city");
}

function currentUserKey(): string
{
    return browse('/run-key')->getContent();
}

beforeEach(function () {
    $this->tempPath = sys_get_temp_dir().'/lvw-runs-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->tempPath);
    File::put($this->tempPath.'/runs-layout.blade.php', '<html><head></head><body>{{ $slot }}</body></html>');
    View::addLocation($this->tempPath);

    // Livewire 3 only finds components outside the app namespace by a registered name.
    Livewire::component('run-name-step', RunNameStep::class);
    Livewire::component('run-city-step', RunCityStep::class);

    config()->set('session.driver', 'file');
    config()->set('session.files', $this->tempPath);
    config()->set('auth.providers.users', ['driver' => 'eloquent', 'model' => User::class]);

    $this->loadWorkflowMigrations();
    Schema::create('users', function ($table) {
        $table->id();
        $table->string('password')->nullable();
        $table->rememberToken();
        $table->timestamps();
    });
    User::forceCreate(['id' => 1]);

    Route::middleware('web')->group(function () {
        Route::get('/bought', fn () => 'Bought')->name('bought');
        Route::get('/run-key', fn (Request $request) => workflowState('buy')->forRequest($request)->getUserKey());
        Route::get('/run-state', fn (Request $request) => workflowState('buy')->forRequest($request)->all());
        Route::get('/run-put/{value}', function (Request $request, string $value) {
            workflowState('buy')->forRequest($request)->set('name', $value);
        });
        Route::get('/run-continue', fn (Request $request) => workflow('buy')->redirect($request));
        Route::get('/u/{user}/clear', function (Request $request) {
            workflowState('buy')->forRequest($request)->clear();
        });
        Route::get('/u/{user}/progress', fn (Request $request) => workflow('buy')->progressFor($request));
        Route::get('/run-login/{id}', fn (string $id) => (string) Auth::loginUsingId($id)->getKey());
    });
});

afterEach(fn () => File::deleteDirectory($this->tempPath));

dataset('stores', ['eloquent', 'session']);

test('two runs keep separate steps, state, history and redirects', function (string $repository) {
    registerRunFlow();
    useRepository($repository);
    $clearing = [];
    Event::listen(WorkflowStateClearing::class, function ($event) use (&$clearing) {
        $clearing[] = [$event->flow, $event->stateData['name']];
    });
    $flows = [];
    Event::listen([WorkflowAdvanced::class, WorkflowCompleted::class], function ($event) use (&$flows) {
        $flows[] = $event->flow;
    });

    // Both pages are open before either is submitted.
    browse('/u/AAA/buy')->assertRedirect('/u/AAA/buy/name');
    $a = openStep('/u/AAA/buy/name');
    browse('/u/BBB/buy')->assertRedirect('/u/BBB/buy/name');
    $b = openStep('/u/BBB/buy/name');

    expect(redirectOf(sendUpdate([$a, ['name' => 'Ada'], 'save'])))->toBe('/u/AAA/buy');
    browse('/u/BBB/buy')->assertRedirect('/u/BBB/buy/name');
    browse('/u/AAA/buy')->assertRedirect('/u/AAA/buy/city');
    expect(redirectOf(sendUpdate([$b, ['name' => 'Bob'], 'save'])))->toBe('/u/BBB/buy');

    browse('/u/AAA/buy/name')->assertSee('name:Ada');
    browse('/u/BBB/buy/name')->assertSee('name:Bob');

    $key = currentUserKey();
    expect(runStore()->getHistory(runKey(['user' => 'AAA']), $key))->toBe(['name', 'city'])
        ->and(runStore()->getHistory(runKey(['user' => 'BBB']), $key))->toContain('name')->not->toContain('city')
        ->and(runStore()->getCurrentStep(runKey(['user' => 'AAA']), $key))->toBe('city')
        ->and(runStore()->getCurrentStep(runKey(['user' => 'BBB']), $key))->toBe('name');
    browse('/u/AAA/progress')->assertJsonFragment(['completed' => 1, 'current_step' => 'city']);

    expect(redirectOf(sendUpdate([openStep('/u/AAA/buy/city'), [], 'goBack'])))->toBe('/u/AAA/buy/name');

    // Completing one run leaves the other alone.
    sendUpdate([openStep('/u/AAA/buy/city'), ['city' => 'Rome'], 'save']);
    browse('/u/AAA/buy')->assertRedirect('/bought?user=AAA');

    expect(runStore()->getAllState(runKey(['user' => 'AAA']), $key))->toBe([])
        ->and($clearing)->toBe([['buy', 'Ada']])
        ->and(array_unique($flows))->toBe(['buy']);
    browse('/u/BBB/buy/name')->assertSee('name:Bob');
    browse('/u/BBB/buy')->assertRedirect('/u/BBB/buy/city');
    browse('/u/AAA/buy')->assertRedirect('/u/AAA/buy/name');
})->with('stores');

test('nothing is left in storage once every run is complete', function () {
    registerRunFlow();
    useRepository('eloquent');

    foreach (['AAA', 'BBB'] as $run) {
        reachCity($run, 'Ada');
        sendUpdate([openStep("/u/{$run}/buy/city"), ['city' => 'Rome'], 'save']);
    }

    expect(DB::table('workflow_states')->count())->toBe(3);
    browse('/u/AAA/buy')->assertRedirect('/bought?user=AAA');
    browse('/u/BBB/buy')->assertRedirect('/bought?user=BBB');
    expect(DB::table('workflow_states')->count())->toBe(0);
});

test('components of two runs in one update request each stay on their own run', function (string $repository) {
    registerRunFlow();
    useRepository($repository);
    $a = openStep('/u/AAA/buy/name');
    $b = openStep('/u/BBB/buy/name');

    $response = sendUpdate([$b, ['name' => 'Bob'], 'dumpState'], [$a, ['name' => 'Ada'], 'dumpState'], [$b, ['name' => 'Bea'], 'save']);

    [$component, $helper] = $response->json('components.1.effects.returns.0');
    expect($component)->toBe(['name' => 'Ada'])
        ->and($helper)->toBe($component)
        ->and(redirectOf($response, 2))->toBe('/u/BBB/buy');
    browse('/u/AAA/buy/name')->assertSee('name:Ada');
    browse('/u/BBB/buy/name')->assertSee('name:Bea');
})->with('stores');

test('a component keeps its run through reset and clearing', function (string $repository) {
    registerRunFlow();
    useRepository($repository);
    reachCity('AAA', 'Ada');
    reachCity('BBB', 'Bob');

    $response = sendUpdate([openStep('/u/AAA/buy/name'), [], 'startOver']);
    $snapshot = $response->json('components.0.snapshot');

    expect(json_decode($snapshot, true)['data'])->toBe(['name' => null])
        ->and(redirectOf(sendUpdate([$snapshot, ['name' => 'Eve'], 'save'])))->toBe('/u/AAA/buy');
    browse('/u/AAA/buy/name')->assertSee('name:Eve');
    browse('/u/BBB/buy/name')->assertSee('name:Bob');
})->with('stores');

test('a browser cannot move a component to another run', function () {
    registerRunFlow();
    useRepository('eloquent');
    reachCity('BBB', 'Bob');
    $snapshot = openStep('/u/AAA/buy/name');
    $tampered = str_replace('u\/AAA', 'u\/BBB', $snapshot);
    expect($tampered)->not->toBe($snapshot);

    expect(sendUpdate([$tampered, ['name' => 'Eve'], 'save'])->status())->toBeGreaterThanOrEqual(400);

    browse('/u/BBB/buy/name')->assertSee('name:Bob');
});

test('clearing one run leaves the other alone', function (string $repository) {
    registerRunFlow();
    useRepository($repository);
    reachCity('AAA', 'Ada');
    reachCity('BBB', 'Bob');

    browse('/u/AAA/clear');

    browse('/u/AAA/buy')->assertRedirect('/u/AAA/buy/name');
    browse('/u/BBB/buy')->assertRedirect('/u/BBB/buy/city');
})->with('stores');

test('a URL without the route parameters uses the most recent run', function (string $repository) {
    registerRunFlow();
    useRepository($repository);
    reachCity('AAA', 'Ada');
    reachCity('BBB', 'Bob');

    browse('/run-state')->assertExactJson(['_route_parameters' => ['user' => 'BBB'], 'name' => 'Bob']);
    browse('/run-continue')->assertRedirect('/u/BBB/buy/city');
    browse('/u/AAA/buy');
    browse('/run-state')->assertJsonFragment(['name' => 'Ada']);

    // Looking at a run that was never started does not make it the most recent one.
    browse('/u/CCC/progress')->assertJsonFragment(['completed' => 0]);
    browse('/run-state')->assertJsonFragment(['name' => 'Ada']);
})->with('stores');

test('state saved before any run belongs to the first run started', function (string $repository) {
    registerRunFlow();
    useRepository($repository);

    browse('/run-put/Ada');
    browse('/run-state')->assertExactJson(['name' => 'Ada']);
    browse('/u/AAA/buy')->assertRedirect('/u/AAA/buy/city');
    browse('/u/BBB/buy')->assertRedirect('/u/BBB/buy/name');
})->with('stores');

test('login moves every guest run and keeps the runs the user already has', function (string $repository) {
    registerRunFlow();
    useRepository($repository);
    browse('/run-login/1');
    reachCity('AAA', 'Existing');
    test()->withCookie(config('session.cookie'), str_repeat('a', 40));

    if ($repository === 'session') {
        // Session state lives in one browser, so put the user's run in this one.
        browse('/run-key');
        runStore()->setState('buy', 1, '_runs', [['user' => 'AAA']]);
        runStore()->setState(runKey(['user' => 'AAA']), 1, 'name', 'Existing');
        session()->save();
    }

    reachCity('AAA', 'Guest');
    reachCity('BBB', 'Bob');
    $guestKey = currentUserKey();
    browse('/run-login/1');

    browse('/u/AAA/buy/name')->assertSee('name:Existing');
    browse('/u/BBB/buy/name')->assertSee('name:Bob');
    expect(runStore()->getAllState(runKey(['user' => 'BBB']), $guestKey))->toBe([])
        ->and(runStore()->getState(runKey(['user' => 'AAA']), $guestKey, 'name'))->toBe('Guest')
        ->and(runStore()->getState('buy', $guestKey, '_runs'))->toBe([['user' => 'AAA']]);
})->with('stores');

test('a user\'s unscoped state from 1.0.0 wins over the guest\'s same run at login', function () {
    registerRunFlow();
    useRepository('eloquent');
    runStore()->setState('buy', 1, '_route_parameters', ['user' => 'AAA']);
    runStore()->setState('buy', 1, 'name', 'Existing');

    reachCity('AAA', 'Guest');
    browse('/run-login/1');

    browse('/u/AAA/buy/name')->assertSee('name:Existing');
});

test('a resume link opens the run it was made for, by default the most recent', function () {
    registerRunFlow();
    useRepository('eloquent');
    reachCity('AAA', 'Ada');
    browse('/u/BBB/buy');
    $key = currentUserKey();
    $recent = workflow('buy')->resumeUrlFor(userKey: $key);
    $chosen = workflow('buy')->resumeUrlFor(userKey: $key, routeParameters: ['user' => 'AAA']);

    // Later runs do not change where existing links lead.
    reachCity('CCC', 'Cat');
    browse($recent)->assertRedirect('/u/BBB/buy/name');
    browse($chosen)->assertRedirect('/u/AAA/buy/city');

    switchBrowser();
    browse($chosen)->assertRedirect('/u/AAA/buy/city');
    browse('/u/AAA/buy/name')->assertSee('name:Ada');
    browse('/u/CCC/buy')->assertRedirect('/u/CCC/buy/name');
    browse(str_replace('AAA', 'CCC', $chosen))->assertForbidden();
});

test('a guest link is judged by the visitor\'s data in the same run', function () {
    registerRunFlow();
    useRepository('eloquent');
    reachCity('AAA', 'Ada');
    $url = workflow('buy')->resumeUrlFor(userKey: currentUserKey());

    switchBrowser();
    reachCity('BBB', 'Own');
    browse($url)->assertRedirect('/u/AAA/buy/city');
    browse('/u/AAA/buy/name')->assertSee('name:Ada');
    browse('/u/BBB/buy/name')->assertSee('name:Own');

    switchBrowser();
    browse('/u/AAA/buy');
    browse('/run-put/Own');
    browse($url);
    browse('/u/AAA/buy/name')->assertSee('name:Own');
});

test('resume links signed before runs existed open the most recent run', function (bool $legacyState) {
    registerRunFlow();
    useRepository('eloquent');

    if ($legacyState) {
        $key = 'guest-legacy';
        runStore()->setCurrentStep('buy', $key, 'city');
        runStore()->setState('buy', $key, '_route_parameters', ['user' => 'BBB']);
        runStore()->setState('buy', $key, 'name', 'Bob');
    } else {
        reachCity('AAA', 'Ada');
        reachCity('BBB', 'Bob');
        $key = currentUserKey();
    }

    $url = URL::temporarySignedRoute('workflows.resume', now()->addHour(), ['flow' => 'buy', 'userKey' => $key]);

    switchBrowser();
    browse($url)->assertRedirect('/u/BBB/buy/city');
    browse('/u/BBB/buy/name')->assertSee('name:Bob');
})->with([false, true]);

test('a link for a named run finds the step stored by 1.0.0', function () {
    useRepository('eloquent');
    registerRunFlow();
    runStore()->setCurrentStep('buy', 1, 'city');
    runStore()->setState('buy', 1, '_route_parameters', ['user' => 'AAA']);

    browse(workflow('buy')->resumeUrlFor(userKey: 1, routeParameters: ['user' => 'AAA']))
        ->assertRedirect('/u/AAA/buy/city');
});

test('a resume link needs the required route parameters', function () {
    registerRunFlow();
    useRepository('eloquent');

    workflow('buy')->resumeUrlFor(userKey: 1, routeParameters: []);
})->throws(UrlGenerationException::class);

test('unscoped state from 1.0.0 loads in the run it belongs to', function (string $repository) {
    registerRunFlow();
    useRepository($repository);
    $key = currentUserKey();
    runStore()->setCurrentStep('buy', $key, 'city');
    runStore()->pushHistory('buy', $key, 'name');
    runStore()->setMetadata('buy', $key, ['source' => 'ad']);
    runStore()->setState('buy', $key, '_route_parameters', ['user' => 'AAA']);
    runStore()->setState('buy', $key, 'name', 'Ada');
    session()->save();

    browse('/u/BBB/buy')->assertRedirect('/u/BBB/buy/name');
    browse('/u/AAA/buy')->assertRedirect('/u/AAA/buy/city');
    browse('/u/AAA/buy/name')->assertSee('name:Ada');

    expect(runStore()->getHistory(runKey(['user' => 'AAA']), $key))->toBe(['name', 'city'])
        ->and(runStore()->getMetadata(runKey(['user' => 'AAA']), $key))->toBe(['source' => 'ad'])
        ->and(array_keys(runStore()->getAllState('buy', $key)))->toBe(['_runs']);
})->with('stores');

test('a page left open during the update saves to its own run', function () {
    useRepository('eloquent');
    registerRunFlow();
    $open = openStep('/u/AAA/buy/name');
    $key = currentUserKey();
    DB::table('workflow_states')->delete();
    runStore()->setCurrentStep('buy', $key, 'name');
    runStore()->setState('buy', $key, '_route_parameters', ['user' => 'AAA']);

    browse('/u/BBB/buy')->assertRedirect('/u/BBB/buy/name');

    expect(redirectOf(sendUpdate([$open, ['name' => 'Ada'], 'save'])))->toBe('/u/AAA/buy');
    browse('/u/AAA/buy')->assertRedirect('/u/AAA/buy/city');
    browse('/u/BBB/buy')->assertRedirect('/u/BBB/buy/name');
});

test('runs of a slug-bound workflow are identified by the slug', function (string $repository) {
    useRepository($repository);
    Schema::create('run_products', function ($table) {
        $table->id();
        $table->string('slug');
    });
    $lamp = RunProduct::create(['slug' => 'red lamp']);
    RunProduct::create(['slug' => 'chair']);
    // Resolves the model on every route, including the entry route.
    Route::bind('product', fn (string $slug) => RunProduct::where('slug', $slug)->firstOrFail());
    registerRunFlow('/p/{product:slug}/buy');

    browse('/p/red%20lamp/buy')->assertRedirect('/p/red%20lamp/buy/name');
    expect(redirectOf(sendUpdate([openStep('/p/red%20lamp/buy/name'), ['name' => 'Ada'], 'save'])))->toBe('/p/red%20lamp/buy');
    browse('/p/red%20lamp/buy')->assertRedirect('/p/red%20lamp/buy/city');
    browse('/p/chair/buy')->assertRedirect('/p/chair/buy/name');

    $key = currentUserKey();
    expect(runStore()->getState(runKey(['product' => 'red lamp']), $key, '_route_parameters'))->toBe(['product' => 'red lamp']);

    if ($repository === 'eloquent') {
        browse(workflow('buy')->resumeUrlFor(userKey: $key, routeParameters: ['product' => $lamp]))
            ->assertRedirect('/p/red%20lamp/buy/city');
    }
})->with('stores');

test('a model stored by 1.0.0 is matched by its bound field', function (string $repository) {
    useRepository($repository);
    registerRunFlow('/p/{product:slug}/buy');
    $key = currentUserKey();
    runStore()->setState('buy', $key, '_route_parameters', ['product' => new RunProduct(['id' => 5, 'slug' => 'lamp'])]);
    runStore()->setState('buy', $key, 'name', 'Ada');
    session()->save();

    browse('/p/chair/buy')->assertRedirect('/p/chair/buy/name');
    browse('/p/lamp/buy')->assertRedirect('/p/lamp/buy/city');
})->with('stores');

test('several parameters identify a run whatever their order', function () {
    registerRunFlow('/o/{org}/u/{user}/buy');
    $key = app(WorkflowRuns::class)->keyFor('buy', ['org' => 'x', 'user' => 'y']);

    expect(app(WorkflowRuns::class)->keyFor('buy', ['user' => 'y', 'org' => 'x']))->toBe($key);
    browse('/o/x/u/y/buy')->assertRedirect('/o/x/u/y/buy/name');
    expect(runStore()->getCurrentStep($key, currentUserKey()))->toBe('name');
    browse('/o/y/u/x/buy')->assertRedirect('/o/y/u/x/buy/name');
});

test('leaving out an optional parameter is a run of its own', function (string $repository) {
    useRepository($repository);
    registerRunFlow('/r/{user}/buy/{coupon?}');
    Route::getRoutes()->getByName('buy.start')->where('coupon', '[0-9]+');
    $key = currentUserKey();

    browse('/r/AAA/buy/10')->assertRedirect('/r/AAA/buy/10/name');
    browse('/run-put/Ada');
    browse('/r/AAA/buy')->assertRedirect();

    expect(runStore()->getState(runKey(['user' => 'AAA', 'coupon' => '10']), $key, 'name'))->toBe('Ada')
        ->and(runStore()->getAllState(runKey(['user' => 'AAA']), $key))->toBe(['_route_parameters' => ['user' => 'AAA']])
        ->and(runStore()->getState('buy', $key, '_runs'))->toBe([['user' => 'AAA', 'coupon' => '10'], ['user' => 'AAA']]);
})->with('stores');

test('a workflow without route parameters stores what it always did', function () {
    useRepository('eloquent');
    registerRunFlow('/buy');

    browse('/buy')->assertRedirect('/buy/name');
    expect(redirectOf(sendUpdate([openStep('/buy/name'), ['name' => 'Ada'], 'save'])))->toBe('/buy');
    browse('/buy')->assertRedirect('/buy/city');

    $row = DB::table('workflow_states')->sole();
    expect($row->workflow_name)->toBe('buy')
        ->and($row->current_step)->toBe('city')
        ->and($row->history)->toBe('["name","city"]')
        ->and($row->data)->toBe('{"name":"Ada"}');
    parse_str(parse_url(workflow('buy')->resumeUrlFor(userKey: 1), PHP_URL_QUERY), $query);
    expect(array_keys($query))->toBe(['expires', 'signature']);
});
