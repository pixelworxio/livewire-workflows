# Upgrade Guide

## Upgrading from v2.0.0

### Invalid workflows are reported

A workflow that could not be built used to be left out without any message, so its URLs returned 404. It now throws an `InvalidWorkflowConfigurationException` in the `testing` environment and on web requests in `local`, and is logged as an error and skipped everywhere else.

Run `php artisan workflows:audit` locally to find invalid definitions before your tests or pages fail. A workflow without `finishesAt()` is still treated as unfinished and is not reported.

## Upgrading from v1.0.0

### Laravel 11 is no longer supported

Every Laravel 11 release has open security advisories, and current Composer versions refuse to install it by default. Upgrade your application to Laravel 12 or 13 before updating this package.

### Step URLs now enforce step order

Opening a step URL such as `/checkout/payment` used to load the page even when earlier steps were unfinished. It now redirects to the first earlier step whose guard does not pass, keeping the URL's route parameters. This is on by default, including for apps with an older published config.

Finished steps, the current step, and steps without guards still load when nothing before them is unfinished.

**Check these before you upgrade:**

- **Links and tests that open a later step directly** are redirected unless the earlier guards pass.
- **Guards now also run on step requests**, not only on the entry route. Each step request calls `passes()` on the earlier guards, so keep it fast and free of side effects.
- **Guards that read `$request->user()`** run behind the requested step's middleware. If a later step can be opened by guests, earlier guards must handle a null user.
- **Guards that read a route parameter** may receive a bound model instead of a string when the requested step is a controller that type-hints the model.
- **Resume links opened in another browser by a guest** redirect to an earlier step if its guard depends on that browser's session.

**To keep the old behaviour**, set this in `.env`:

```env
WORKFLOWS_ENFORCE_STEP_ORDER=false
```

If your app caches config, run `php artisan config:cache` again. If it caches routes, run `php artisan route:cache` again so step routes include the check.

### Guest state has a new key and moves to the user on login

Guest state was keyed by the session ID, so it was lost when the session was regenerated or the guest logged in. Guests now get a random `guest-<uuid>` key kept in their session, and their state moves to their user ID when they log in through the default auth guard. See [Whose State Is Used](STATE_MANAGEMENT.md#whose-state-is-used).

You do not need to migrate anything. State held under a guest's session ID moves to the new key the next time they use a workflow. A guest whose first request after the update is the login itself cannot be matched, because Laravel has already replaced the session ID.

Check your application if it:

- **Reads `userKey` from workflow events.** For guests, the value is now `guest-<uuid>` instead of the session ID. State read directly from the repository with `session()->getId()` must use `workflowState($flow)->forRequest($request)->getUserKey()` instead.
- **Sends resume links to guests.** Links made with a guest's session ID no longer find that guest's step. Make them with the guest's key instead. See the next section.
- **Moves guest state on login itself.** Remove that code, or run it before login.

### Guest resume links copy the guest's state

A resume link for a guest key redirected to the right step, but the saved state did not load in another browser. Opening one now copies the guest's step, history, metadata and state to the visitor. See [Resume Links](README.md#resume-links).

Check your application if it sends resume links:

- **Progress on two devices diverges after a guest link is opened.** Neither device sees what is entered later on the other. A visitor who already has saved data for the workflow keeps it.
- **Anyone holding a guest link can read that guest's saved state until the link expires.** Before, the link revealed only the step and route parameters. Choose the expiry accordingly.
- **There is nothing to copy once the guest's state has moved to their account at login, or the guest has finished.** Such links continue the visitor's own progress, or start the workflow. The user who logged in can still resume through the link while signed in.
- **Links return 404 instead of 500** when the workflow needs route parameters and none are known.

### Workflows with route parameters keep a separate run for each URL

A user had one stored state per workflow, so opening `/u/BBB/checkout` while part-way through `/u/AAA/checkout` redirected them back to `AAA`. Each set of route parameters is now its own run, with its own step, history, metadata and state. See [Runs](STATE_MANAGEMENT.md#runs). Workflows without route parameters are stored exactly as before.

You do not need to migrate anything. State stored by v1.0.0 moves to the run it belongs to the next time that user uses the workflow, and pages that were open during the update keep working. After that, going back to v1.0.0 does not find the moved state.

Check your application if a workflow has route parameters and it:

- **Reads the `workflow_states` table.** `workflow_name` is now `{flow}#{hash}` for each run. A row with the plain name normally holds only the list of unfinished runs, and has no current step. To find all rows of a workflow, match both `checkout` and names that start with `checkout#`. The run's parameters are in its `_route_parameters` state once the user has passed through the entry route.
- **Calls the state repository with the plain workflow name.** That no longer reaches a run. Use `workflowState($flow)->forRequest($request)` in controllers and guards, or `getWorkflowState()` and the related methods in components.
- **Saves state from a route without the workflow's parameters.** The state goes to the run the user worked on last. Add the parameters to that route if users can have several runs.
- **Sends resume links.** Links now open the run they were made for. Pass `routeParameters` to choose it. Existing links open the user's most recent run. A link whose guest has logged in or finished opens the entry route instead of returning 404.
- **Binds models with `Route::model()` or `Route::bind()`.** `_route_parameters` now holds the values from the URL, not models.
- **Uses an optional parameter.** `WorkflowDefinition::$routeParameters` now lists `{coupon?}` as `coupon`, not `coupon?`, and the parameter is kept during navigation.

---

## Upgrading to v1.0.0

### Overview

v1.0.0 is the first stable release. It introduces **workflow resume links** and makes the **Eloquent state repository the default**. The session repository is deprecated and no longer recommended.

---

### Breaking Change: Eloquent is Now the Default Repository

The default `WORKFLOWS_REPOSITORY` has changed from `session` to `eloquent`.

**Who is affected:** Anyone using session-based state management (the previous default).

**Why:** Session state is tied to a browser session and cannot survive across devices or after cookies are cleared. This makes it incompatible with resume links and unreliable for production workflows. Eloquent state persists in the database and is the correct backend for production use.

---

### Upgrading an Existing Installation

Run the built-in upgrade command:

```bash
php artisan workflows:upgrade
```

The command will:

1. Warn you that in-progress session-based workflow state **cannot be migrated** to the database
2. Ask for your confirmation before making any changes
3. Publish the `workflow_states` migration (if not already published)
4. Run `php artisan migrate` automatically
5. Update your published `config/livewire-workflows.php` to default to `eloquent`

> **Important:** After running the upgrade command, set `WORKFLOWS_REPOSITORY=eloquent` in your `.env` file.

**Note on existing in-progress workflows:** Session state is keyed by the Laravel session ID, which has no association with a real user record. It cannot be automatically migrated. Any users who were mid-way through a workflow will restart from the beginning after this change.

---

### New Installation

`workflows:install` now always sets up the database. The `--with-db` flag has been removed.

```bash
php artisan workflows:install
php artisan migrate
```

---

### New Feature: Resume Links

Generate a signed URL that drops a user directly into their current incomplete workflow step — ideal for abandoned onboarding or checkout emails.

```php
// In a notification, mailable, or controller:
$url = workflow('onboarding')->resumeUrlFor(user: $user);
$url = workflow('onboarding')->resumeUrlFor(user: $user, expiresInMinutes: 2880); // 48h

// Guest / explicit key (Eloquent-persisted guest flows):
$url = workflow('checkout')->resumeUrlFor(userKey: 'guest-abc123', expiresInMinutes: 60);
```

**Requirements:**
- Must be using the Eloquent state repository (`WORKFLOWS_REPOSITORY=eloquent`)
- Requires `APP_KEY` to be set (used for HMAC signature)

The signed URL expires after 24 hours by default. Expired or tampered URLs return a 403.

> **Security:** A signed resume URL proves that the URL is valid. It does not identify the person who opens it. Apply authentication and authorization that match your workflow before you use a resume link for private data.

**Configure the default expiry:**
```env
WORKFLOWS_RESUME_EXPIRES=2880  # minutes (default: 1440 = 24h)
```

---

### Deprecated: Session Repository

The `SessionWorkflowStateRepository` class is still present in the codebase but is no longer documented or recommended. It will be removed in a future version.

If your use case genuinely requires short-lived session-only state, set `WORKFLOWS_REPOSITORY=session` explicitly. It remains supported for now, but it does not support resume links. Use `null` only when you do not need state persistence.

---

### Summary of Changes

| What | Before (0.x) | After (v1.0.0) |
|------|--------------|-----------------|
| Default repository | `session` | `eloquent` |
| `workflows:install` | Had `--with-db` flag | Always sets up DB |
| Resume links | Not available | `resumeUrlFor()` |
| `workflows:upgrade` | Not available | New command |
| Session repository | Documented, default | Deprecated |
