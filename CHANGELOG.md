# Changelog

All notable changes to `livewire-workflows` will be documented in this file.

## 2.1.0 - 2026-12-23

Mistakes in workflow definitions are now reported instead of ending in a silent 404, old workflow state can be pruned, and step components that rely on their route keep their workflow name on Livewire updates.

### Check before you update

- **Invalid workflow definitions are reported.** A workflow with, for example, a component or guard class that does not exist used to be left out without any message. It now throws an `InvalidWorkflowConfigurationException` in the `testing` environment and on web requests in `local`. Everywhere else it is logged as an error and skipped, and the other workflows still load. Run `php artisan workflows:audit` locally to find invalid definitions first. See the [upgrade guide](https://github.com/pixelworxio/livewire-workflows/blob/main/UPGRADE.md). (#38)
- **Two unused Composer requirements are gone:** `spatie/laravel-package-tools` and `illuminate/pipeline`. If your app uses Spatie's package without requiring it, add it to your own `composer.json`. (#35)
- **The unused `$pipeline` parameter of `WorkflowEngine::__construct()` is gone.** This affects only code that passes `pipeline:` by name and subclasses that read `$this->pipeline`. (#35)

No database migration is needed.

### Added

- `php artisan workflows:prune` permanently deletes workflow state that has not been saved for 30 days, or the number set with `WORKFLOWS_PRUNE_DAYS` or `--days=`. It works with the Eloquent repository and runs only when you run or schedule it. (#37)

### Changed

- `workflows:audit` reports skipped workflows and fails, and `workflows:scan` lists them. (#38)

### Fixed

- A step component that relies on route detection keeps its workflow name and step key on Livewire update requests, so `continue()`, `back()` and `#[WorkflowState]` saving work there. (#36)
- `back()` works without arguments in components with `#[WorkflowName]`. (#36)
- `workflows:scan` no longer crashes on a component with `#[WorkflowStep]` or on a `[Controller::class, 'method']` step. It no longer prints an order for attributed components; step order comes from the workflow definition. (#40)
- Documentation examples no longer redeclare `$workflowName` in classes that use `InteractsWithWorkflows`, which stopped PHP with a fatal error. If you copied one, use `#[WorkflowStep]` or `#[WorkflowName]` instead. (#42)
- The cart example in `STATE_MANAGEMENT.md` loads the cart. (#43)

**Full Changelog**: https://github.com/pixelworxio/livewire-workflows/compare/2.0.0...2.1.0

## \[Unreleased\]

### Added

- `php artisan workflows:prune` permanently deletes workflow state that has not been saved for 30 days, or the number set with `WORKFLOWS_PRUNE_DAYS` or `--days=`. It works with the Eloquent repository and runs only when you run or schedule it.

### Changed

- An invalid workflow definition, such as one with a component or guard class that does not exist, is no longer ignored. It throws in the `testing` environment and on web requests in `local`. Elsewhere, including `local` console commands, it is logged and skipped. See the [upgrade guide](https://github.com/pixelworxio/livewire-workflows/blob/main/UPGRADE.md).
- `workflows:audit` reports skipped workflows and fails, and `workflows:scan` lists them.

### Removed

- The unused `spatie/laravel-package-tools` and `illuminate/pipeline` requirements. If your app uses Spatie's package without requiring it, add it to your own `composer.json`.
- The unused `$pipeline` parameter of `WorkflowEngine::__construct()`. This affects only code that passes `pipeline:` by name and subclasses that read `$this->pipeline`. Passing it positionally still works.

### Fixed

- `workflows:scan` no longer crashes on a component with `#[WorkflowStep]` or on a `[Controller::class, 'method']` step. It no longer prints an order for attributed components; step order comes from the workflow definition.
- A mistake in one workflow no longer returns a silent 404, and in production no longer stops the other workflows from being registered.
- A step component that relies on route detection keeps its workflow name and step key on Livewire update requests, so `continue()`, `back()` and `#[WorkflowState]` saving work there. The detection uses the page the component was rendered on.
- Components with `#[WorkflowName]` or a `$workflowName` property now get the step key from that page too, so `back()` works without arguments.
- Documentation examples no longer declare `protected ?string $workflowName` in classes that use `InteractsWithWorkflows`, which stopped PHP with a fatal error. They use `#[WorkflowStep]` or `#[WorkflowName]`.
- The cart example in `STATE_MANAGEMENT.md` loads the cart. It used `mounted()`, which Livewire never calls.

### Internal

- CI runs the tests on PHP 8.3, 8.4 and 8.5 with Laravel 12 and 13 and Livewire 3 and 4.
- Tests and static analysis run on pull requests, including pull requests from forks. Pushes trigger them on `main` only.
- The test suite uses the default `eloquent` state repository.
- Browser tests run workflows in headless Chromium with Livewire 3 and 4, locally with `composer test:browser` and in their own CI job.
- A CI job installs the pull request's code into the workbench app and runs that app's tests, `workflows:audit` and `workflows:scan`.

## 2.0.0 - 2026-12-23

Guests keep their progress when they log in or open a resume link, users can no longer skip ahead, and one user can run the same workflow several times in parallel.

**This release has breaking changes.** Read the [upgrade guide](https://github.com/pixelworxio/livewire-workflows/blob/main/UPGRADE.md) before you update.

### Breaking changes

- **Laravel 11 is no longer supported.** Laravel 12 or 13 is required. Every Laravel 11 release has open security advisories, and current Composer versions refuse to install it by default. (#27)
- **Step order is enforced.** Opening a later step's URL redirects to the first unfinished earlier step. Earlier guards now also run on step pages. Set `WORKFLOWS_ENFORCE_STEP_ORDER=false` to keep the old behaviour. (#29)
- **Guests have a new key.** `userKey` in workflow events is now `guest-<uuid>` for guests, not the session ID. Resume links made with a session ID no longer find the guest's step. (#30)
- **Workflows with route parameters are stored differently.** Each set of parameters has its own row, named `{flow}#{hash}`. This affects code that reads the `workflow_states` table or calls the state repository with the plain workflow name. Workflows without route parameters are stored as before. (#33)

If your app caches routes or config, run `php artisan route:cache` and `php artisan config:cache` again after updating.

Progress saved by 1.0.0 moves to the new storage as people return. If you roll back to 1.0.0 after that, it will not find the moved progress.

### Security note

Anyone holding a guest resume link can now read that guest's saved state until the link expires (24 hours by default). Before, a link revealed only the current step and route parameters. Set `WORKFLOWS_RESUME_EXPIRES` to a shorter time if your workflows collect private data. (#31)

### Added

- One user can have several runs of a workflow at once, such as `/u/AAA/checkout` and `/u/BBB/checkout`. Each keeps its own step, history and saved data. (#33)
- `resumeUrlFor()` accepts `routeParameters` to choose which run a link opens. The default is the most recent run. (#33)

### Fixed

- Guest progress survives session regeneration and moves to the user's account at login. Progress the account already has is never overwritten. (#30)
- Guest resume links restore saved state in another browser. The visitor gets their own copy, so the two devices do not see each other's later changes. (#31)
- Resume links return 404 instead of 500 when required route parameters are not known. (#31)
- Optional route parameters such as `{coupon?}` are no longer dropped during navigation. (#33)
- With `historyMode('stack')`, repeated `back()` calls walk to the first step instead of bouncing between two steps. (#28)

No database migration is needed.

**Full Changelog**: https://github.com/pixelworxio/livewire-workflows/compare/1.0.0...2.0.0

## 1.0.0 - 2026-08-14

### What's Changed

* Bump ramsey/composer-install from 3 to 4 by @dependabot\[bot\] in https://github.com/pixelworxio/livewire-workflows/pull/20
* feat: add Laravel 13.x support by @whoisthisstud in https://github.com/pixelworxio/livewire-workflows/pull/21
* Bump dependabot/fetch-metadata from 2.5.0 to 3.0.0 by @dependabot\[bot\] in https://github.com/pixelworxio/livewire-workflows/pull/22
* Bump dependabot/fetch-metadata from 3.0.0 to 3.1.0 by @dependabot\[bot\] in https://github.com/pixelworxio/livewire-workflows/pull/23
* build(deps): bump actions/checkout from 6 to 7 by @dependabot\[bot\] in https://github.com/pixelworxio/livewire-workflows/pull/24
* Feat/resumable workflows by @whoisthisstud in https://github.com/pixelworxio/livewire-workflows/pull/25

**Full Changelog**: https://github.com/pixelworxio/livewire-workflows/compare/0.5.5b...1.0.0

## \[Unreleased\]

### Added

- **Resume Links**: Generate signed URLs that drop users directly into their current workflow step
  
  - `workflow('flow')->resumeUrlFor(user: $user)` — for authenticated users
  - `workflow('flow')->resumeUrlFor(userKey: 'guest-key')` — for explicit guest keys
  - Configurable expiry via `expiresInMinutes` parameter or `WORKFLOWS_RESUME_EXPIRES` (default: 1440 = 24 hours)
  - New `WorkflowResumeController` handles signed URL validation and step redirect
  - Resume redirects preserve stored dynamic route parameters
  - Requires Eloquent state repository; throws `\RuntimeException` if not configured
  
- **`workflows:upgrade` command**: Guides existing installations from session to Eloquent state
  
  - Detects current repository configuration
  - Confirmation prompt before making any changes (safe to cancel)
  - Publishes migration, runs `migrate`, updates published config on confirm
  

### Changed

- **Eloquent is now the default repository**: `WORKFLOWS_REPOSITORY` defaults to `eloquent` instead of `session`
- **`workflows:install` always sets up the database**: The `--with-db` flag has been removed; migration is always published and `php artisan migrate` is prompted in next steps

### Deprecated

- **Session state repository**: `SessionWorkflowStateRepository` is no longer documented or recommended. It will be removed in a future release. Existing code using it will continue to work.

### Breaking Changes

- Default `WORKFLOWS_REPOSITORY` changed from `session` to `eloquent`. Run `php artisan workflows:upgrade` to migrate.
- `workflows:install --with-db` flag removed. Database setup is now always included.

See [UPGRADE.md](UPGRADE.md) for full migration instructions.

## 0.5.6b - 2026-03-23

### Added

- **Laravel 13 Support**: Added compatibility with Laravel 13.x (released March 17, 2026).
  Updated `illuminate/contracts`, `illuminate/pipeline`, and `illuminate/support` constraints
  to include `^13.0`. Updated `orchestra/testbench` to include `^11.0.0` for testing.
  No source code changes required — all lifecycle hooks and APIs remain fully compatible.

### Changed

- Updated CI matrix to test against Laravel 13.* with Testbench 11.*
- Updated README.md and CLAUDE.md to document Laravel 13.x support

**Full Changelog**: https://github.com/pixelworxio/livewire-workflows/compare/0.5.5b...0.5.6b

## 0.5.5b - 2026-02-18

### What's Changed

* Add workflows:audit command and tests by @whoisthisstud in https://github.com/pixelworxio/livewire-workflows/pull/19

**Full Changelog**: https://github.com/pixelworxio/livewire-workflows/compare/0.5.4.b...0.5.5b

## 0.5.4.b - 2026-02-18

### What's Changed

* Bump dependabot/fetch-metadata from 2.4.0 to 2.5.0 by @dependabot\[bot\] in https://github.com/pixelworxio/livewire-workflows/pull/16
* Certify Livewire v4 support and update documentation by @whoisthisstud in https://github.com/pixelworxio/livewire-workflows/pull/17
* Add more tests by @whoisthisstud in https://github.com/pixelworxio/livewire-workflows/pull/18

**Full Changelog**: https://github.com/pixelworxio/livewire-workflows/compare/0.5.3b...0.5.4.b

## 0.6.0b - 2026-02-17

### Added

- **Livewire v4 Certification**: Formally verified compatibility with Livewire v4. All lifecycle
  hooks used by `InteractsWithWorkflows` (`boot`, `mount`, `updated`, `dehydrate`) and the
  `redirect()` navigation API (`navigate: true`) are confirmed unchanged in Livewire v4.
- Added `tests/Feature/LivewireV4CompatibilityTest.php` with 7 explicit v4 compatibility tests
  documenting each lifecycle integration point.

### Changed

- Updated `README.md` requirements to list Livewire 3.x or 4.x.
- Updated `README.md` FAQ to reflect certified Livewire v4 compatibility.

## 0.5.3b - 2025-12-21

### What's Changed

* feat: Improve navigation helpers to not require repeated flow info by @whoisthisstud in https://github.com/pixelworxio/livewire-workflows/pull/14

**Full Changelog**: https://github.com/pixelworxio/livewire-workflows/compare/0.5.2b...0.5.3b

## 0.5.2b - 2025-11-26

### What's Changed

* feat: Add selective auth middleware to workflows by @whoisthisstud in https://github.com/pixelworxio/livewire-workflows/pull/13
* Bump actions/checkout from 5 to 6 by @dependabot\[bot\] in https://github.com/pixelworxio/livewire-workflows/pull/15

**Full Changelog**: https://github.com/pixelworxio/livewire-workflows/compare/0.5.1b...0.5.2b

## 0.5.1b - 2025-11-21

### What's Changed

* Update README.md by @whoisthisstud in https://github.com/pixelworxio/livewire-workflows/pull/9
* Fix workflow trait property dehydration issue by @whoisthisstud in https://github.com/pixelworxio/livewire-workflows/pull/11
* feat: Add WorkflowName attribute for explicit workflow declaration by @whoisthisstud in https://github.com/pixelworxio/livewire-workflows/pull/12

**Full Changelog**: https://github.com/pixelworxio/livewire-workflows/compare/0.5b...0.5.1b

## \[Unreleased\]

### Added

- **Selective Auth Middleware**: Comprehensive middleware customization at workflow and step levels
  
  - **WorkflowStep Attribute** (Preferred): `#[WorkflowStep(flow: 'checkout', key: 'payment', middleware: ['web', 'auth'])]` - all-in-one attribute
    
  - **StepMiddleware Attribute**: `#[StepMiddleware(['web', 'auth'])]` for declarative step middleware only
    
  - **DSL Middleware Methods**: `->middleware(['web', 'auth'])` on FlowBuilder and StepBuilder
    
  - **Callable Middleware**: Support for dynamic middleware resolution: `->middleware(fn() => ['web', 'auth'])`
    
  - **Middleware Precedence Configuration**: New `middleware_precedence` config option ('override' | 'merge')
    
    - **Override mode** (default): Step > Workflow > Global
    - **Merge mode**: Combines all middleware layers (deduplicated)
    
  - Enables mixed public/authenticated steps in same workflow
    
  - Fine-grained access control per step
    
  - 17 comprehensive tests covering all middleware scenarios
    
  
- **WorkflowName Attribute**: New `#[WorkflowName]` attribute for declaring workflow names on Livewire component classes
  
  - Eliminates boilerplate of manually setting `$workflowName` property
  - Makes workflow association explicit and declarative
  - Auto-detected during `bootInteractsWithWorkflows()`
  - Falls back to route-based auto-detection if not present
  
- Comprehensive tests for WorkflowName attribute functionality
  
- Documentation updates in README.md, CLAUDE.md, and new MIDDLEWARE.md guide
  

### Changed

- Updated `InteractsWithWorkflows` trait to check for `WorkflowStep` and `WorkflowName` attributes before falling back to route-based detection
- **WorkflowDefinition**: Added optional `middleware` property (array|Closure|null)
- **StepDefinition**: Added optional `middleware` property (array|Closure|null)
- **RouteRegistrar**: Enhanced to resolve and apply middleware with configurable precedence logic
- **StepBuilder**: Automatically reads `WorkflowStep` or `StepMiddleware` attributes from component classes
- **Config**: Updated middleware documentation to reflect per-workflow/step customization
- **WorkflowStep Attribute** (Enhanced): Added optional `middleware` parameter while preserving existing signature
  - Signature: `WorkflowStep($flow, $key, $middleware = [])`
  - `$flow` parameter sets the workflow name on component
  - `$key` parameter is for documentation/validation purposes
  - Added optional `$middleware` parameter for setting step middleware
  - Now combines `WorkflowName` and `StepMiddleware` functionality into one attribute
  - Attribute precedence: `WorkflowStep` > `WorkflowName` + `StepMiddleware`
  

### Removed

- **WorkflowMiddleware Attribute**: Removed because workflow-level middleware should only be set via DSL `->middleware()` method, not from step component classes

### Breaking Changes

- **WorkflowMiddleware attribute removed**: If you were using the `#[WorkflowMiddleware]` attribute, use `->middleware()` method on `FlowBuilder` in your workflow DSL instead

### Notes

- **WorkflowStep attribute enhanced**: The `WorkflowStep` attribute now accepts an optional third parameter for middleware: `#[WorkflowStep(flow: 'checkout', key: 'payment', middleware: ['web', 'auth'])]`
  - This is **not a breaking change** - existing usage without the middleware parameter continues to work
  - The attribute can now be used as a "god attribute" combining workflow name, step identification, and middleware configuration
  

## 0.5b - 2025-11-17

### What's Changed

* Write a CLAUDE.md by @whoisthisstud in https://github.com/pixelworxio/livewire-workflows/pull/4
* feat: Add support for dynamic workflow routes with route parameters by @whoisthisstud in https://github.com/pixelworxio/livewire-workflows/pull/5
* fix: Guard hook methods not firing in WorkflowEngine by @whoisthisstud in https://github.com/pixelworxio/livewire-workflows/pull/6
* feat: add support for using controllers for steps by @whoisthisstud in https://github.com/pixelworxio/livewire-workflows/pull/7

**Full Changelog**: https://github.com/pixelworxio/livewire-workflows/compare/0.4a...0.5b

## 0.4a - 2025-11-07

### What's Changed

* Feature: Add make:workflow-guard command by @whoisthisstud in https://github.com/pixelworxio/livewire-workflows/pull/2
* Feature: Add pass/fail Guard hooks by @whoisthisstud in https://github.com/pixelworxio/livewire-workflows/pull/3

### New Contributors

* @whoisthisstud made their first contribution in https://github.com/pixelworxio/livewire-workflows/pull/2

**Full Changelog**: https://github.com/pixelworxio/livewire-workflows/compare/0.3a...0.4a

## 0.3a - 2025-11-06

Reduce PHP requirement to 8.3 or greater.

**Full Changelog**: https://github.com/pixelworxio/livewire-workflows/compare/0.2a...0.3a

## 0.2a - 2025-11-06

### What's Changed

* Bump stefanzweifel/git-auto-commit-action from 6 to 7 by @dependabot\[bot\] in https://github.com/pixelworxio/livewire-workflows/pull/1

### New Contributors

* @dependabot\[bot\] made their first contribution in https://github.com/pixelworxio/livewire-workflows/pull/1

**Full Changelog**: https://github.com/pixelworxio/livewire-workflows/compare/0.1a...0.2a

## 0.1a - 2025-11-05

**Full Changelog**: https://github.com/pixelworxio/livewire-workflows/commits/0.1a
