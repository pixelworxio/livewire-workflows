<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Component;
use Pixelworxio\LivewireWorkflows\Contracts\WorkflowStateRepository;
use Pixelworxio\LivewireWorkflows\Events\WorkflowAdvanced;
use Pixelworxio\LivewireWorkflows\Events\WorkflowCompleted;
use Pixelworxio\LivewireWorkflows\Facades\Workflow;
use Pixelworxio\LivewireWorkflows\Registrar\WorkflowRegistrar;
use Pixelworxio\LivewireWorkflows\Support\RouteRegistrar;
use Pixelworxio\LivewireWorkflows\Support\WorkflowEngine;
use Pixelworxio\LivewireWorkflows\Support\WorkflowResolver;
use Tests\Support\FailingGuard;
use Tests\Support\TestStepOneGuard;
use Tests\Support\TestStepTwoGuard;
use Tests\Support\TrackableGuard;

class StepOrderComponent extends Component
{
    public function render()
    {
        return '<div>Livewire step</div>';
    }
}

class StepOrderProduct extends Model
{
    protected $table = 'step_order_products';

    protected $guarded = [];

    public $timestamps = false;
}

class StepOrderController
{
    public function __invoke(): string
    {
        return 'Invokable step';
    }

    public function show(): string
    {
        return 'Method step';
    }

    public function product(string $user, StepOrderProduct $product): string
    {
        return "Product {$product->id}";
    }
}

class StepOrderBlockingMiddleware
{
    public function handle(): never
    {
        abort(418);
    }
}

function registerStepOrderRoutes(): void
{
    app(RouteRegistrar::class)->register();
    app('router')->getRoutes()->refreshNameLookups();
}

/**
 * Steps "one" and "two" are guarded; "three" uses the given target and middleware.
 */
function registerStepOrderFlow(
    string|array $lastStep = StepOrderComponent::class,
    string $path = '/checkout',
    array $middleware = ['web'],
    string $firstGuard = TestStepOneGuard::class,
): void {
    // Declared out of order on purpose: order() decides, not declaration.
    Workflow::flow('checkout')
        ->entersAt(name: 'checkout.start', path: $path)
        ->finishesAt('dashboard')
        ->step('two')
        ->goTo(StepOrderComponent::class)
        ->unlessPasses(TestStepTwoGuard::class)
        ->order(20)
        ->step('one')
        ->goTo(StepOrderComponent::class)
        ->unlessPasses($firstGuard)
        ->order(10)
        ->step('three')
        ->goTo($lastStep)
        ->unlessPasses(FailingGuard::class)
        ->middleware($middleware)
        ->order(30);

    registerStepOrderRoutes();
}

beforeEach(function () {
    app(WorkflowRegistrar::class)->clear();
    // Livewire 3 and 4 use different names for the default page layout.
    config()->set('livewire.layout', 'step-order::layout');
    config()->set('livewire.component_layout', 'step-order::layout');
    $views = sys_get_temp_dir().'/step-order-views';
    @mkdir($views);
    file_put_contents($views.'/layout.blade.php', '{{ $slot }}');
    app('view')->addNamespace('step-order', $views);
    TestStepOneGuard::$shouldPass = false;
    TestStepTwoGuard::$shouldPass = false;
    TrackableGuard::reset();
});

afterEach(function () {
    TestStepOneGuard::$shouldPass = false;
    TestStepTwoGuard::$shouldPass = false;
    TrackableGuard::reset();
});

test('jumping ahead redirects to the first unfinished earlier step', function (string|array $target) {
    registerStepOrderFlow($target);

    $this->get('/checkout/three')->assertRedirect('/checkout/one');

    TestStepOneGuard::$shouldPass = true;

    $this->get('/checkout/three')->assertRedirect('/checkout/two');
})->with([
    'livewire component' => [StepOrderComponent::class],
    'invokable controller' => [StepOrderController::class],
    'controller method' => [[StepOrderController::class, 'show']],
]);

test('following the redirect lands on a page instead of looping', function () {
    registerStepOrderFlow();

    $this->followingRedirects()->get('/checkout/three')->assertOk()->assertSee('Livewire step');
});

test('finished steps and the current step load', function (string|array $target, string $text) {
    registerStepOrderFlow($target);
    TestStepOneGuard::$shouldPass = true;

    $this->get('/checkout/one')->assertOk();
    $this->get('/checkout/two')->assertOk();

    TestStepTwoGuard::$shouldPass = true;

    $this->get('/checkout/one')->assertOk();
    $this->get('/checkout/three')->assertOk()->assertSee($text);
})->with([
    'livewire component' => [StepOrderComponent::class, 'Livewire step'],
    'invokable controller' => [StepOrderController::class, 'Invokable step'],
    'controller method' => [[StepOrderController::class, 'show'], 'Method step'],
]);

test('steps without guards never block and load when nothing earlier is unfinished', function () {
    Workflow::flow('survey')
        ->entersAt(name: 'survey.start', path: '/survey')
        ->finishesAt('dashboard')
        ->step('intro')->goTo(StepOrderComponent::class)->order(10)
        ->step('question')->goTo(StepOrderComponent::class)->unlessPasses(TestStepOneGuard::class)->order(20)
        ->step('notes')->goTo(StepOrderComponent::class)->order(30);
    registerStepOrderRoutes();

    $this->get('/survey/intro')->assertOk();
    $this->get('/survey/question')->assertOk();
    $this->get('/survey/notes')->assertRedirect('/survey/question');

    TestStepOneGuard::$shouldPass = true;

    $this->get('/survey/notes')->assertOk();
});

test('the redirect keeps a bound parameter as it appears in the URL', function () {
    Schema::create('step_order_products', function (Blueprint $table) {
        $table->id();
        $table->string('slug');
    });
    $product = StepOrderProduct::create(['slug' => 'blue shoe']);
    registerStepOrderFlow([StepOrderController::class, 'product'], '/user/{user}/product/{product:slug}');

    $this->get('/user/7/product/blue%20shoe/three')->assertRedirect('/user/7/product/blue%20shoe/one');

    TestStepOneGuard::$shouldPass = true;
    TestStepTwoGuard::$shouldPass = true;

    $this->get('/user/7/product/blue%20shoe/three')->assertOk()->assertSee("Product {$product->id}");
});

test('the redirect keeps an optional parameter', function () {
    registerStepOrderFlow(path: '/shop/{product?}');

    $this->get('/shop/shoe/three')->assertRedirect('/shop/shoe/one');
});

test('the redirect uses the parameters in the URL, not the stored ones', function () {
    registerStepOrderFlow(path: '/product/{product}');

    $this->get('/product/first')->assertRedirect('/product/first/one');
    $this->get('/product/second/three')->assertRedirect('/product/second/one');
});

test('the check only calls passes and leaves events and state alone', function (string $repository) {
    if ($repository === 'eloquent') {
        $this->loadWorkflowMigrations();
    }
    config()->set('livewire-workflows.repository', $repository);
    foreach ([WorkflowStateRepository::class, WorkflowEngine::class, WorkflowResolver::class] as $singleton) {
        app()->forgetInstance($singleton);
    }
    registerStepOrderFlow(StepOrderController::class, firstGuard: TrackableGuard::class);
    TestStepTwoGuard::$shouldPass = true;
    Event::fake([WorkflowAdvanced::class, WorkflowCompleted::class]);

    $this->get('/checkout/three')->assertRedirect('/checkout/one');
    TrackableGuard::$shouldPass = true;
    $this->get('/checkout/three')->assertOk();

    expect(TrackableGuard::$calls)->toBe(['passes', 'passes'])
        ->and(session()->has('workflows.checkout'))->toBeFalse();
    Event::assertNotDispatched(WorkflowAdvanced::class);
    Event::assertNotDispatched(WorkflowCompleted::class);

    if ($repository === 'eloquent') {
        $this->assertDatabaseCount('workflow_states', 0);
    }
})->with(['session', 'eloquent']);

test('enforcement can be turned off without registering routes again', function () {
    registerStepOrderFlow(firstGuard: TrackableGuard::class);

    config()->set('livewire-workflows.enforce_step_order', false);

    $this->get('/checkout/three')->assertOk();
    expect(TrackableGuard::$calls)->toBe([]);
});

test('enforcement is on by default, also when a cached config lacks the key', function () {
    registerStepOrderFlow();

    expect(config('livewire-workflows.enforce_step_order'))->toBeTrue();

    $config = config('livewire-workflows');
    unset($config['enforce_step_order']);
    config()->set('livewire-workflows', $config);

    $this->get('/checkout/three')->assertRedirect('/checkout/one');
});

test('enforcement runs in both precedence modes', function (string $mode) {
    config()->set('livewire-workflows.middleware_precedence', $mode);
    registerStepOrderFlow();

    $this->get('/checkout/three')->assertRedirect('/checkout/one');
})->with(['override', 'merge']);

test('step middleware runs before the check', function (string $mode) {
    config()->set('livewire-workflows.middleware_precedence', $mode);
    registerStepOrderFlow(middleware: ['web', StepOrderBlockingMiddleware::class], firstGuard: TrackableGuard::class);

    $this->get('/checkout/three')->assertStatus(418);
    expect(TrackableGuard::$calls)->toBe([]);
})->with(['override', 'merge']);

test('enforcement survives route caching with unusual flow and step names', function () {
    Workflow::flow('order:v2,eu')
        ->entersAt(name: 'order.start', path: '/order')
        ->finishesAt('dashboard')
        ->step('ship,to:home')->goTo(StepOrderComponent::class)->unlessPasses(TestStepOneGuard::class)->order(10)
        ->step('pay,by:card')->goTo(StepOrderComponent::class)->unlessPasses(TestStepTwoGuard::class)->order(20);
    registerStepOrderRoutes();

    // What route:cache does: prepare, compile, write out, read back.
    $routes = app('router')->getRoutes();
    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }
    app('router')->setCompiledRoutes(eval('return '.var_export($routes->compile(), true).';'));

    $this->get('/order/pay,by:card')->assertRedirect(route('order:v2,eu.ship,to:home'));

    TestStepOneGuard::$shouldPass = true;

    $this->get('/order/pay,by:card')->assertOk();
});
