# Changelog

All notable changes to `livewire-workflows` will be documented in this file.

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

## \[Unreleased\]

### Changed

- **Step order is now enforced on step URLs**: opening a later step directly redirects to the first unfinished earlier step, keeping route parameters. This changes default behaviour. Set `WORKFLOWS_ENFORCE_STEP_ORDER=false` to opt out. See [UPGRADE.md](UPGRADE.md).
- State of workflows with route parameters is stored under `{flow}#{hash}` instead of the plain workflow name. This affects code that reads `workflow_states` or calls the repository directly. See [UPGRADE.md](UPGRADE.md).

### Removed

- **Laravel 11 support**: every Laravel 11 release has open security advisories, and current Composer versions refuse to install it by default. Laravel 12 or 13 is now required.

### Fixed

- **Back navigation with `historyMode('stack')`**: repeated `back()` calls now walk to the first step instead of bouncing between two steps. Returning to a step already in the history unwinds to it, and refreshing the entry route no longer adds duplicates. Histories stored by 1.0.0 need no migration.
- **Guest progress is kept through session regeneration and login**: guests now have a random key kept in their session instead of the session ID, and their workflow state moves to their account when they log in. State the user already has is never overwritten. Guests who are part-way through a workflow keep their progress.
- **Guest resume links restore saved state**: opening one in another browser copies the guest's step, history, metadata and state to the visitor, unless they already have saved data. Progress on the two devices is separate from then on.
- Resume links return 404 instead of 500 when the workflow's required route parameters are not known.
- **Workflows with route parameters can run in parallel**: each set of parameters keeps its own step, history, metadata and state, and the URL decides which one a request uses. Before, a user on `/u/BBB/checkout` could be redirected to `/u/AAA/checkout`, and both shared their saved data. In-progress state from 1.0.0 is kept.
- An optional route parameter such as `{coupon?}` is no longer dropped during navigation.

### Added

- `resumeUrlFor()` accepts `routeParameters` to choose the run a link opens. The default is the most recent run, and a link always opens the run it was made for.

### Changed

- For guests, `userKey` in workflow events is now `guest-<uuid>` instead of the session ID. See [UPGRADE.md](UPGRADE.md).
- Anyone holding a guest resume link can now read that guest's saved state until the link expires. See [UPGRADE.md](UPGRADE.md).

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
