<?php

declare(strict_types=1);

namespace Tests\Browser;

use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Livewire;
use Pixelworxio\LivewireWorkflows\Attributes\WorkflowState;
use Pixelworxio\LivewireWorkflows\Attributes\WorkflowStep;
use Pixelworxio\LivewireWorkflows\Contracts\GuardContract;
use Pixelworxio\LivewireWorkflows\Facades\Workflow;
use Pixelworxio\LivewireWorkflows\Livewire\Concerns\InteractsWithWorkflows;
use Pixelworxio\LivewireWorkflows\Support\RouteRegistrar;
use Tests\TestCase;

/**
 * A small application that uses the package, served to a real browser.
 */
class BrowserTestCase extends TestCase
{
    private string $sessionPath;

    public function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $this->sessionPath = sys_get_temp_dir().'/lvw-browser-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->sessionPath);

        config()->set('session.driver', 'file');
        config()->set('session.files', $this->sessionPath);
        config()->set('livewire-workflows.repository', 'eloquent');
        config()->set('auth.providers.users.model', User::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The browser test server reuses one application, so forget what a request
        // resolved. Otherwise every browser would share a session and a login.
        $this->app->terminating(function (): void {
            app('session')->forgetDrivers();
            app()->forgetInstance('session.store');
            Auth::forgetGuards();
        });

        View::addLocation(__DIR__.'/views');

        // Livewire 3 only finds components outside the app namespace by a registered name.
        foreach ([NameStep::class, EmailStep::class, CityStep::class, CommentStep::class] as $component) {
            Livewire::component(class_basename($component), $component);
        }

        User::forceCreate(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'unused']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->sessionPath);

        parent::tearDown();
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->loadLaravelMigrations();
    }

    protected function defineRoutes($router): void
    {
        Workflow::flow('order')
            ->entersAt(name: 'order.start', path: '/shop/{product}/order')
            ->finishesAt('done')
            ->historyMode('stack')
            ->step('name')->goTo(NameStep::class)->unlessPasses(HasName::class)->order(10)
            ->step('email')->goTo(EmailStep::class)->unlessPasses(HasEmail::class)->order(20)
            ->step('city')->goTo(CityStep::class)->unlessPasses(HasCity::class)->order(30)
            ->build();

        Workflow::flow('feedback')
            ->entersAt(name: 'feedback.start', path: '/feedback')
            ->finishesAt('done')
            ->step('comment')->goTo(CommentStep::class)->unlessPasses(HasComment::class)->order(10)
            ->build();

        app(RouteRegistrar::class)->register();

        Route::middleware('web')->group(function () {
            Route::get('/done', fn () => 'All done')->name('done');
            Route::view('/login', 'login')->name('login');
            Route::post('/login', function () {
                Auth::login(User::query()->firstOrFail());

                return redirect('/shop/apple/order');
            });
        });
    }
}

#[Layout('layout')]
abstract class Step extends Component
{
    use InteractsWithWorkflows;

    protected const FIELD = '';

    public string $resumeLink = '';

    public int $backPresses = 0;

    public function save(): void
    {
        $this->continue();
    }

    public function goBack(): void
    {
        $this->backPresses++;
        $this->back();
    }

    public function share(): void
    {
        $this->resumeLink = workflow($this->getWorkflowName())->resumeUrlFor(
            userKey: workflowState($this->getWorkflowName())->forRequest(request())->getUserKey(),
        );
    }

    public function render()
    {
        return view('step', ['field' => static::FIELD, 'user' => Auth::user()]);
    }
}

#[WorkflowStep(flow: 'order', key: 'name')]
class NameStep extends Step
{
    protected const FIELD = 'name';

    #[WorkflowState]
    public string $name = '';
}

#[WorkflowStep(flow: 'order', key: 'email')]
class EmailStep extends Step
{
    protected const FIELD = 'email';

    #[WorkflowState]
    public string $email = '';
}

#[WorkflowStep(flow: 'order', key: 'city')]
class CityStep extends Step
{
    protected const FIELD = 'city';

    #[WorkflowState]
    public string $city = '';
}

// Deliberately has no attribute and no $workflowName: the route alone names the workflow.
class CommentStep extends Step
{
    protected const FIELD = 'comment';

    #[WorkflowState]
    public string $comment = '';
}

abstract class Filled implements GuardContract
{
    protected const FLOW = 'order';

    protected const FIELD = '';

    public function passes(Request $request): bool
    {
        return filled(workflowState(static::FLOW)->forRequest($request)->get(static::FIELD));
    }

    public function onEnter(Request $request): void {}

    public function onExit(Request $request): void {}

    public function onPass(Request $request): void {}

    public function onFail(Request $request): void {}
}

class HasName extends Filled
{
    protected const FIELD = 'name';
}

class HasEmail extends Filled
{
    protected const FIELD = 'email';
}

class HasCity extends Filled
{
    protected const FIELD = 'city';
}

class HasComment extends Filled
{
    protected const FLOW = 'feedback';

    protected const FIELD = 'comment';
}
