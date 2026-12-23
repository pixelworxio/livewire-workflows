<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Pixelworxio\LivewireWorkflows\Exceptions\InvalidWorkflowConfigurationException;
use Pixelworxio\LivewireWorkflows\Facades\Workflow;
use Pixelworxio\LivewireWorkflows\LivewireWorkflowsServiceProvider;
use Pixelworxio\LivewireWorkflows\Registrar\WorkflowRegistrar;
use Tests\Support\FailingGuard;
use Tests\Support\TestStepOneComponent;

beforeEach(function () {
    app(WorkflowRegistrar::class)->clear();
});

function useEnvironment(string $environment, bool $console = false): void
{
    app()['env'] = $environment;
    (new ReflectionProperty(app(), 'isRunningInConsole'))->setValue(app(), $console);
}

/** Boot the package against a routes/workflows.php holding one broken and one valid workflow. */
function bootWorkflowsFile(string $broken): void
{
    $base = sys_get_temp_dir().'/lvw-'.uniqid();
    mkdir($base.'/routes', 0777, true);
    file_put_contents($base.'/routes/workflows.php', <<<PHP
    <?php

    use Pixelworxio\LivewireWorkflows\Facades\Workflow;
    use Tests\Support\FailingGuard;
    use Tests\Support\TestStepOneComponent;

    {$broken}

    Workflow::flow('valid')
        ->entersAt(name: 'valid.start', path: '/valid')
        ->finishesAt('dashboard')
        ->step('one')->goTo(TestStepOneComponent::class)->unlessPasses(FailingGuard::class);
    PHP);

    $original = app()->basePath();
    app()->setBasePath($base);

    try {
        (new LivewireWorkflowsServiceProvider(app()))->boot();
        Route::getRoutes()->refreshNameLookups();
    } finally {
        app()->setBasePath($original);
        unlink($base.'/routes/workflows.php');
        rmdir($base.'/routes');
        rmdir($base);
    }
}

dataset('broken definitions', [
    'component of the last step' => [
        "Workflow::flow('broken')->entersAt(name: 'broken.start', path: '/broken')->finishesAt('dashboard')"
        ."->step('one')->goTo('App\\Missing');",
        "component class 'App\\Missing' does not exist",
    ],
    'guard of an earlier step' => [
        "Workflow::flow('broken')->entersAt(name: 'broken.start', path: '/broken')->finishesAt('dashboard')"
        ."->step('one')->goTo(TestStepOneComponent::class)->unlessPasses('App\\Missing')"
        ."->step('two')->goTo(TestStepOneComponent::class);",
        "guard class 'App\\Missing' does not exist",
    ],
    'history mode' => [
        "Workflow::flow('broken')->entersAt(name: 'broken.start', path: '/broken')->historyMode('all')->finishesAt('dashboard')"
        ."->step('one')->goTo(TestStepOneComponent::class);",
        "History mode must be 'none' or 'stack'",
    ],
    'missing entry route' => [
        "Workflow::flow('broken')->finishesAt('dashboard')->step('one')->goTo(TestStepOneComponent::class);",
        'must define an entry route',
    ],
]);

test('local and testing requests fail and name the invalid workflow', function (string $environment, string $broken, string $cause) {
    useEnvironment($environment);

    try {
        bootWorkflowsFile($broken);
        $this->fail('Expected an exception.');
    } catch (InvalidWorkflowConfigurationException $e) {
        expect($e->getMessage())->toStartWith("Workflow 'broken' is invalid: ")->toContain($cause)
            ->and($e->getPrevious()?->getMessage())->toContain($cause);
    }
})->with(['local', 'testing'])->with('broken definitions');

test('production logs the invalid workflow once and still registers the valid one', function (string $broken, string $cause) {
    useEnvironment('production');
    Log::spy();

    bootWorkflowsFile($broken);

    $registrar = app(WorkflowRegistrar::class);

    expect(Route::has('valid.start'))->toBeTrue()
        ->and(Route::has('valid.one'))->toBeTrue()
        ->and(Route::has('broken.start'))->toBeFalse()
        ->and($registrar->has('broken'))->toBeFalse()
        ->and(array_keys($registrar->all()))->toBe(['valid']);

    Log::shouldHaveReceived('error')->once()->withArgs(
        fn (string $message, array $context) => str_contains($message, "Workflow 'broken'")
            && str_contains($message, $cause)
            && $context['workflow'] === 'broken'
    );
})->with('broken definitions');

test('local console commands keep working with an invalid workflow', function (string $broken) {
    useEnvironment('local', console: true);
    Log::spy();

    bootWorkflowsFile($broken);

    expect(Route::has('valid.start'))->toBeTrue()
        ->and(array_keys(app(WorkflowRegistrar::class)->invalid()))->toBe(['broken']);
})->with('broken definitions');

test('workflows:audit and workflows:scan report an invalid workflow', function () {
    useEnvironment('local', console: true);

    Workflow::flow('broken')
        ->entersAt(name: 'broken.start', path: '/broken')
        ->finishesAt('dashboard')
        ->step('one')->goTo('App\Missing');

    $this->artisan('workflows:audit')
        ->expectsOutputToContain("Workflow 'broken' is invalid")
        ->assertFailed();

    $this->artisan('workflows:scan')
        ->expectsOutputToContain("Workflow 'broken' is invalid")
        ->assertSuccessful();
});

test('a workflow without finishesAt() can still be completed later', function () {
    $registrar = app(WorkflowRegistrar::class);

    $builder = Workflow::flow('later')->entersAt(name: 'later.start', path: '/later');
    $builder->step('one')->goTo(TestStepOneComponent::class)->unlessPasses(FailingGuard::class);

    expect($registrar->all())->toBe([]);

    $builder->finishesAt('dashboard');

    expect(array_keys($registrar->all()))->toBe(['later']);
});
