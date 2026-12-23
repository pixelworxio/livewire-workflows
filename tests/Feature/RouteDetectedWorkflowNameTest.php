<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Livewire;
use Pixelworxio\LivewireWorkflows\Attributes\WorkflowName;
use Pixelworxio\LivewireWorkflows\Attributes\WorkflowState;
use Pixelworxio\LivewireWorkflows\Facades\Workflow;
use Pixelworxio\LivewireWorkflows\Livewire\Concerns\InteractsWithWorkflows;
use Pixelworxio\LivewireWorkflows\Support\RouteRegistrar;
use Tests\Support\TestStepOneGuard;
use Tests\Support\TestStepTwoGuard;

#[Layout('detected-layout')]
class DetectedStep extends Component
{
    use InteractsWithWorkflows;

    #[WorkflowState]
    public ?string $note = null;

    public function next(): void
    {
        $this->continue();
    }

    public function previous(): void
    {
        $this->back();
    }

    public function detected(): array
    {
        return [$this->getWorkflowName(), $this->getStepKey()];
    }

    public function render(): string
    {
        return '<div>note:{{ $note ?? "" }}</div>';
    }
}

#[WorkflowName('signup')]
class AttributeNamedStep extends DetectedStep {}

class PropertyNamedStep extends DetectedStep
{
    protected ?string $workflowName = 'signup';
}

/**
 * Load a page and return its component's snapshot, as the browser would keep it.
 */
function detectedSnapshot(string $uri): string
{
    preg_match('/wire:snapshot="([^"]+)"/', test()->get($uri)->assertOk()->getContent(), $matches);

    // Later requests come from the same browser, so they share the guest's stored state.
    test()->withCredentials()->withCookie(config('session.cookie'), session()->getId());

    return html_entity_decode($matches[1], ENT_QUOTES);
}

/**
 * Send one real Livewire update request.
 */
function detectedUpdate(string $snapshot, string $method, array $updates = [])
{
    return test()->withHeader('X-Livewire', '1')->postJson(app('livewire')->getUpdateUri(), [
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => $updates,
            'calls' => [['path' => '', 'method' => $method, 'params' => [], 'metadata' => []]],
        ]],
    ]);
}

function registerDetectedFlow(string $component): void
{
    Livewire::component('detected-step', $component);

    Workflow::flow('signup')
        ->entersAt(name: 'signup.start', path: '/signup')
        ->finishesAt('done')
        ->historyMode('stack')
        ->step('one')
        ->goTo($component)
        ->unlessPasses(TestStepOneGuard::class)
        ->order(10)
        ->step('two')
        ->goTo($component)
        ->unlessPasses(TestStepTwoGuard::class)
        ->order(20)
        ->build();

    app(RouteRegistrar::class)->register();
    Route::middleware('web')->get('/admin/users', $component)->name('admin.users');
    app('router')->getRoutes()->refreshNameLookups();
}

beforeEach(function () {
    TestStepOneGuard::$shouldPass = true;
    TestStepTwoGuard::$shouldPass = false;

    $this->viewPath = sys_get_temp_dir().'/lvw-detected-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->viewPath);
    File::put($this->viewPath.'/detected-layout.blade.php', '<html><head></head><body>{{ $slot }}</body></html>');
    View::addLocation($this->viewPath);
});

afterEach(fn () => File::deleteDirectory($this->viewPath));

dataset('components', [
    'route detection only' => DetectedStep::class,
    'WorkflowName attribute' => AttributeNamedStep::class,
    'workflowName property' => PropertyNamedStep::class,
]);

test('name and step key still apply on a real update request', function (string $component) {
    registerDetectedFlow($component);

    $response = detectedUpdate(detectedSnapshot('/signup/two'), 'detected')->assertOk();

    expect($response->json('components.0.effects.returns.0'))->toBe(['signup', 'two']);
})->with('components');

test('continue and back work without arguments', function (string $component) {
    registerDetectedFlow($component);
    $snapshot = detectedSnapshot('/signup/two');

    expect(detectedUpdate($snapshot, 'next')->assertOk()->json('components.0.effects.redirect'))
        ->toBe('http://localhost/signup')
        ->and(detectedUpdate($snapshot, 'previous')->assertOk()->json('components.0.effects.redirect'))
        ->toBe('http://localhost/signup/one');
})->with('components');

test('a state property changed in an update is saved, not overwritten by the stored value', function () {
    registerDetectedFlow(DetectedStep::class);
    $snapshot = detectedSnapshot('/signup/two');

    $first = detectedUpdate($snapshot, 'detected', ['note' => 'first'])->assertOk();
    $second = detectedUpdate($first->json('components.0.snapshot'), 'detected', ['note' => 'second'])->assertOk();

    expect($second->json('components.0.effects.html'))->toContain('note:second');

    test()->get('/signup/two')->assertSee('note:second');
});

test('a component on a non-workflow page has no workflow name after an update', function () {
    registerDetectedFlow(DetectedStep::class);

    $response = detectedUpdate(detectedSnapshot('/admin/users'), 'detected', ['note' => 'kept nowhere'])->assertOk();

    expect($response->json('components.0.effects.returns.0.0'))->toBeNull()
        ->and(session()->get('workflows'))->toBeNull();
});

test('the browser cannot change the page a workflow is detected from', function () {
    registerDetectedFlow(DetectedStep::class);
    $snapshot = json_decode(detectedSnapshot('/admin/users'), true);
    $snapshot['memo']['path'] = 'signup/two';

    detectedUpdate(json_encode($snapshot), 'detected')->assertStatus(419);
});
