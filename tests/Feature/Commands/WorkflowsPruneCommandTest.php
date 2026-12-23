<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Pixelworxio\LivewireWorkflows\Contracts\WorkflowStateRepository;
use Pixelworxio\LivewireWorkflows\Facades\Workflow;
use Pixelworxio\LivewireWorkflows\Registrar\WorkflowRegistrar;
use Pixelworxio\LivewireWorkflows\Support\RouteRegistrar;
use Pixelworxio\LivewireWorkflows\Support\WorkflowResolver;
use Pixelworxio\LivewireWorkflows\Support\WorkflowRuns;
use Tests\Support\FailingGuard;
use Tests\Support\TestStepOneComponent;

beforeEach(function () {
    $this->loadWorkflowMigrations();
    useRepository('eloquent');
    $this->freezeTime();
});

function stateRow(string $flow, string $userKey, int $daysOld, int $secondsOlder = 0): array
{
    $at = now()->subDays($daysOld)->subSeconds($secondsOlder);

    return ['workflow_name' => $flow, 'user_key' => $userKey, 'created_at' => $at, 'updated_at' => $at];
}

function remainingKeys(): array
{
    return DB::table('workflow_states')->orderBy('id')->pluck('user_key')->all();
}

function buyWorkflow(): void
{
    app(WorkflowRegistrar::class)->clear();

    Workflow::flow('buy')
        ->entersAt(name: 'buy.start', path: '/buy/{product}')
        ->finishesAt('dashboard')
        ->step('name')
        ->goTo(TestStepOneComponent::class)
        ->unlessPasses(FailingGuard::class)
        ->order(10);

    app(RouteRegistrar::class)->register();
    app('router')->getRoutes()->refreshNameLookups();
    Route::get('/dashboard', fn () => 'Dashboard')->name('dashboard');
}

/** Save a step for a run, as of the given number of days ago. */
function saveRun(string $product, string $userKey, int $daysAgo): string
{
    $runs = app(WorkflowRuns::class);
    $key = $runs->keyFor('buy', ['product' => $product]);

    test()->travel(-$daysAgo)->days();
    $runs->remember('buy', $userKey, ['product' => $product]);
    app(WorkflowStateRepository::class)->setCurrentStep($key, $userKey, 'name');
    test()->travelBack();
    test()->freezeTime();

    return $key;
}

test('deletes only rows older than the default 30 days', function () {
    DB::table('workflow_states')->insert([
        stateRow('a', 'fresh', 0),
        stateRow('a', 'boundary', 30),
        stateRow('a', 'old', 30, 1),
    ]);

    $this->artisan('workflows:prune')->expectsOutputToContain('Deleted 1 ')->assertExitCode(0);

    expect(remainingKeys())->toBe(['fresh', 'boundary']);
});

test('reads the retention period from config and lets --days override it', function () {
    config()->set('livewire-workflows.prune.days', '10');
    DB::table('workflow_states')->insert([stateRow('a', 'five', 5), stateRow('a', 'twenty', 20)]);

    $this->artisan('workflows:prune')->assertExitCode(0);
    expect(remainingKeys())->toBe(['five']);

    $this->artisan('workflows:prune', ['--days' => '2'])->assertExitCode(0);
    expect(remainingKeys())->toBe([]);
});

test('uses 30 days when the config has no retention key', function () {
    config()->set('livewire-workflows', ['repository' => 'eloquent']);
    DB::table('workflow_states')->insert([stateRow('a', 'kept', 29), stateRow('a', 'old', 31)]);

    $this->artisan('workflows:prune')->assertExitCode(0);

    expect(remainingKeys())->toBe(['kept']);
});

test('rejects an invalid --days value and deletes nothing', function (?string $days) {
    DB::table('workflow_states')->insert(stateRow('a', 'old', 400));

    $this->artisan('workflows:prune', ['--days' => $days])
        ->expectsOutputToContain('whole number of days')
        ->assertExitCode(1);

    expect(remainingKeys())->toBe(['old']);
})->with(['0', '-5', 'abc', '1.5', '', null, '36501', '99999999999999999999']);

test('rejects an invalid configured value and deletes nothing', function (mixed $days) {
    config()->set('livewire-workflows.prune.days', $days);
    DB::table('workflow_states')->insert(stateRow('a', 'old', 400));

    $this->artisan('workflows:prune')->assertExitCode(1);

    expect(remainingKeys())->toBe(['old']);
})->with([0, -1, 'month', '', null]);

test('deletes nothing and says so with another repository', function (string $repository) {
    useRepository($repository);
    DB::table('workflow_states')->insert(stateRow('a', 'old', 400));

    $this->artisan('workflows:prune')
        ->expectsOutputToContain('Nothing to prune')
        ->assertExitCode(0);

    expect(remainingKeys())->toBe(['old']);
})->with(['session', 'null']);

test('fails with a clear message when the table is missing', function () {
    DB::statement('drop table workflow_states');

    $this->artisan('workflows:prune')
        ->expectsOutputToContain('table does not exist')
        ->assertExitCode(1);
});

test('deletes more rows than one chunk holds', function () {
    collect(range(1, 2500))
        ->map(fn (int $i) => stateRow('a', "user-{$i}", 31))
        ->push(stateRow('a', 'fresh', 1))
        ->chunk(100)
        ->each(fn ($rows) => DB::table('workflow_states')->insert($rows->values()->all()));

    $deletes = 0;
    DB::listen(function (QueryExecuted $query) use (&$deletes) {
        $deletes += (int) str_starts_with($query->sql, 'delete');
    });

    expect(Artisan::call('workflows:prune'))->toBe(0)
        ->and(Artisan::output())->toContain('Deleted 2500 ')
        ->and($deletes)->toBe(3)
        ->and(remainingKeys())->toBe(['fresh']);
});

test('keeps a row that is updated while the command runs', function () {
    DB::table('workflow_states')->insert([stateRow('a', 'returning', 31), stateRow('a', 'old', 31)]);

    $updated = false;
    DB::listen(function (QueryExecuted $query) use (&$updated) {
        if (! $updated && str_starts_with($query->sql, 'select * from "workflow_states"')) {
            $updated = true;
            DB::table('workflow_states')->where('user_key', 'returning')->update(['updated_at' => now()]);
        }
    });

    $this->artisan('workflows:prune')->expectsOutputToContain('Deleted 1 ')->assertExitCode(0);

    expect($updated)->toBeTrue()->and(remainingKeys())->toBe(['returning']);
});

test('keeps the run list while one of its runs is in use', function () {
    buyWorkflow();
    $key = saveRun('a', '7', 60);
    // Saving again leaves the list as it was, so only the run row is recent.
    saveRun('a', '7', 0);

    $this->artisan('workflows:prune')->expectsOutputToContain('Deleted 0 ')->assertExitCode(0);

    expect(app(WorkflowRuns::class)->latest('buy', '7'))->toBe(['product' => 'a'])
        ->and(app(WorkflowStateRepository::class)->getCurrentStep($key, '7'))->toBe('name');
});

test('does not let another user or workflow keep a run list', function () {
    buyWorkflow();
    saveRun('a', '7', 60);
    saveRun('a', '8', 0);
    DB::table('workflow_states')->insert(stateRow('bu', '7', 60));

    $this->artisan('workflows:prune')->expectsOutputToContain('Deleted 3 ')->assertExitCode(0);

    expect(DB::table('workflow_states')->pluck('user_key')->unique()->values()->all())->toBe(['8']);
});

test('starts a pruned run again while the list still names it', function () {
    buyWorkflow();
    $repository = app(WorkflowStateRepository::class);
    $old = saveRun('a', '7', 60);
    $new = saveRun('b', '7', 0);

    $this->artisan('workflows:prune')->expectsOutputToContain('Deleted 1 ')->assertExitCode(0);

    $runs = app(WorkflowRuns::class);
    expect($runs->latest('buy', '7'))->toBe(['product' => 'b'])
        ->and($repository->getCurrentStep($old, '7'))->toBeNull()
        ->and($repository->getCurrentStep($new, '7'))->toBe('name');

    $runs->moveAll('buy', '7', '9');

    expect($repository->getCurrentStep($new, '9'))->toBe('name')
        ->and($repository->getCurrentStep($old, '9'))->toBeNull();
});

test('lists a run again on its next save when the list is gone', function () {
    buyWorkflow();
    $repository = app(WorkflowStateRepository::class);
    $key = saveRun('a', '7', 0);
    $repository->clear('buy', '7');

    $runs = app(WorkflowRuns::class);
    expect($runs->latest('buy', '7'))->toBeNull()
        ->and($repository->getCurrentStep($key, '7'))->toBe('name');

    $runs->remember('buy', '7', ['product' => 'a']);

    expect($runs->latest('buy', '7'))->toBe(['product' => 'a']);
});

test('a resume link to a pruned run opens the start of the workflow', function (string $userKey) {
    buyWorkflow();
    saveRun('a', $userKey, 60);
    $url = app(WorkflowResolver::class)->resumeUrlFor('buy', userKey: $userKey);

    $this->artisan('workflows:prune')->assertExitCode(0);

    $this->get($url)->assertRedirect(route('buy.start', ['product' => 'a']));
})->with(['7', 'guest-abc']);

test('a resume link without a run returns 404 once the run is pruned', function () {
    buyWorkflow();
    saveRun('a', '7', 60);
    $url = URL::temporarySignedRoute('workflows.resume', now()->addHour(), ['flow' => 'buy', 'userKey' => '7']);

    $this->artisan('workflows:prune')->assertExitCode(0);

    $this->get($url)->assertNotFound();
});
