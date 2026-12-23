# Workflow State Management

The package provides powerful state management capabilities for persisting data throughout multi-step workflows. State is automatically scoped to the workflow and user, making it perfect for storing form data, user preferences, or temporary workflow context.

## Quick Start

### Automatic State Persistence with Attributes

Mark component properties with `#[WorkflowState]` to automatically persist them:

```php
use Pixelworxio\LivewireWorkflows\Attributes\WorkflowName;
use Pixelworxio\LivewireWorkflows\Attributes\WorkflowState;
use Pixelworxio\LivewireWorkflows\Livewire\Concerns\InteractsWithWorkflows;

#[WorkflowName('onboarding')]
class ProfileStep extends Component
{
    use InteractsWithWorkflows;
    
    #[WorkflowState]
    public ?string $fullName = null;
    
    #[WorkflowState]
    public ?string $email = null;
    
    #[WorkflowState(encrypt: true)]
    public ?string $ssn = null;
    
    #[WorkflowState(namespace: 'preferences')]
    public ?string $theme = null;
    
    public function save()
    {
        // State is automatically persisted
        $this->continue('onboarding');
    }
}
```

Properties are:
- **Hydrated** when the component mounts
- **Synced** automatically on every update
- **Scoped** to the workflow and current user/session

### Manual State Management

Use helper methods for programmatic state control:

```php
#[WorkflowName('checkout')]
class PaymentStep extends Component
{
    use InteractsWithWorkflows;
    
    public function savePaymentMethod($method)
    {
        $this->putWorkflowState('payment_method', $method);
        $this->putWorkflowState('payment_date', now());
    }
    
    public function loadSavedMethod()
    {
        return $this->getWorkflowState('payment_method', 'card');
    }
    
    public function hasPaymentInfo()
    {
        return $this->hasWorkflowState('payment_method');
    }
    
    public function clearPaymentData()
    {
        $this->clearWorkflowState('payment');
    }
}
```

## Attribute Options

### Encryption

Encrypt sensitive data in storage:

```php
#[WorkflowState(encrypt: true)]
public ?string $creditCard = null;

#[WorkflowState(encrypt: true)]
public ?array $sensitiveData = null;
```

Encrypted values are automatically decrypted on hydration.

### Namespacing

Group related state keys:

```php
#[WorkflowState(namespace: 'billing')]
public ?string $address = null;

#[WorkflowState(namespace: 'billing')]
public ?string $zipCode = null;

#[WorkflowState(namespace: 'shipping')]
public ?string $address = null;
```

This stores as:
- `billing.address`
- `billing.zipCode`
- `shipping.address`

Clear an entire namespace:
```php
$this->clearWorkflowState('billing'); // Clears only billing.*
```

## Helper Methods

All methods are available in components using `InteractsWithWorkflows`:

### `putWorkflowState(string $key, mixed $value): void`
Store a value in workflow state:
```php
$this->putWorkflowState('user_preferences', ['theme' => 'dark']);
```

### `getWorkflowState(string $key, mixed $default = null): mixed`
Retrieve a value from workflow state:
```php
$theme = $this->getWorkflowState('theme', 'light');
```

### `hasWorkflowState(string $key): bool`
Check if a key exists:
```php
if ($this->hasWorkflowState('payment_method')) {
    // Process payment
}
```

### `forgetWorkflowState(string $key): void`
Remove a specific key:
```php
$this->forgetWorkflowState('temporary_token');
```

### `clearWorkflowState(?string $namespace = null): void`
Clear all state or a specific namespace:
```php
$this->clearWorkflowState();           // Clear all
$this->clearWorkflowState('shipping'); // Clear shipping.* only
```

### `allWorkflowState(): array`
Get all workflow state:
```php
$allData = $this->allWorkflowState();
```

## State Lifecycle

### Automatic Clearing

State is automatically cleared when:
1. A workflow completes (all guards pass)
2. The repository's `clear()` method is called

Before clearing, the `WorkflowStateClearing` event is fired with all state data, allowing you to archive or process it:

```php
Event::listen(WorkflowStateClearing::class, function ($event) {
    // Archive state data before it's deleted
    Archive::create([
        'workflow' => $event->flow,
        'user_id' => $event->userKey,
        'data' => $event->stateData,
    ]);
});
```

### Manual Clearing

Clear state programmatically:

```php
use Pixelworxio\LivewireWorkflows\Contracts\WorkflowStateRepository;

$repository = app(WorkflowStateRepository::class);
$repository->clearState('onboarding', $userKey);
```

For a workflow with route parameters, use `workflowState('user-checkout')->forRequest($request)->clear()` or `$this->clearWorkflowState()`, which find the right [run](#runs).

### Pruning Abandoned State

State of unfinished workflows, which may include personal data, is kept until you delete it. `php artisan workflows:prune` **permanently deletes** rows of the `workflow_states` table that have not been saved for longer than the retention period. There is no undo. A user who returns afterwards starts the workflow again, and their old progress and entered data are lost.

- The retention period is `livewire-workflows.prune.days` (`WORKFLOWS_PRUNE_DAYS`), 30 by default. `--days=` overrides it. It must be a whole number from 1 to 36500; with any other value the command fails and deletes nothing.
- Age is measured from the last save (`updated_at`), not from when the user started.
- The command only works with the Eloquent repository. With another repository it deletes nothing.
- Nothing runs automatically. Schedule it in your app, for example `Schedule::command('workflows:prune')->daily();` in `routes/console.php`.
- No events are fired, so `WorkflowStateClearing` listeners do not receive pruned data.
- Each [run](#runs) is pruned by its own age. The user's list of runs is kept while any run in it is still in use.
- A resume link to pruned state opens the start of the workflow. A link made by 1.0.0 for a workflow with route parameters returns 404.
- Rows are deleted in chunks of 1000. The published migration has no index on `updated_at`, so on a large table consider adding one.

## Runs

In a workflow whose entry path has route parameters, such as `/user/{user}/checkout/{product}`, each set of parameters is a separate run with its own current step, history, metadata and state. A workflow without route parameters has one run per user.

The run is found in this order:

1. The URL, on the workflow's own routes and on any route that has all of the workflow's parameters. Values are compared as they appear in the URL, so `{product:slug}` uses the slug. In a Livewire update, the URL is that of the page the component was loaded on.
2. The run the user worked on last, when the URL does not identify one. A controller that saves state should therefore have the workflow's parameters in its route if users can have several runs.
3. If the user has no runs yet, state is kept aside and goes to the first run they start.

### Storage

Each run is stored under the workflow name `{flow}#{hash}`, for example `user-checkout#5d41402abc4b2a76b9719d911017c592`. The plain workflow name holds a `_runs` list of the user's unfinished runs, and is removed with the last of them. The package manages this list. Do not change it.

Events always carry the plain workflow name. Workflows without route parameters are stored under the plain name.

## Whose State Is Used

State belongs to a workflow and a user key. The key is the first of these that applies:

1. The authenticated user's ID
2. A random `guest-<uuid>` key kept in the session, so guest progress survives session regeneration
3. A fingerprint of the IP address and user agent, for requests without a session

When a guest logs in through your default auth guard, their current step, history, metadata and state move to their user ID for every registered workflow and each of its [runs](#runs). If the user already has state for a run, the user's state is kept. The guest's state is left in storage, but that session can no longer reach it.

A storage error during the move is reported through your exception handler and does not stop the login.

Read the current key with `workflowState('onboarding')->forRequest($request)->getUserKey()`.

### Guest Resume Links

Opening a [resume link](README.md#resume-links) for a guest key copies that guest's current step, history, metadata and state for the linked [run](#runs) to the visitor's own key. The guest's other runs are not copied. The two copies are separate from then on, so progress on two devices diverges after the link is opened. Encrypted values are copied as stored.

Nothing is copied if the visitor already has saved data for the same run. A visitor whose stored values are all `null`, empty strings or empty arrays has no saved data: their step, history and metadata are replaced by those of the link. A property with any other default value, including `false` or `0`, counts as saved data once its step has been viewed.

## State Repositories

State persistence depends on your configured repository:

### Eloquent (Default)
```php
'repository' => 'eloquent',
```
- Stored in `workflow_states` table
- Survives sessions and deploys
- Required for resume links
- Supports both guest keys and user IDs

### Null
```php
'repository' => 'null',
```
- No persistence
- Useful for stateless workflows

## Migration

The state management feature requires the `data` column. If you're upgrading:

```bash
php artisan make:migration add_data_column_to_workflow_states

# In migration:
public function up()
{
    Schema::table('workflow_states', function (Blueprint $table) {
        $table->json('data')->nullable()->after('metadata');
    });
}
```

## Examples

### Multi-Step Form with State

```php
// Step 1: Personal Info
#[WorkflowName('registration')]
class PersonalInfoStep extends Component
{
    use InteractsWithWorkflows;
    
    #[WorkflowState]
    public ?string $firstName = null;
    
    #[WorkflowState]
    public ?string $lastName = null;
    
    #[WorkflowState]
    public ?string $email = null;
    
    public function submit()
    {
        $this->validate([
            'firstName' => 'required',
            'lastName' => 'required',
            'email' => 'required|email',
        ]);
        
        // State auto-saved, move to next step
        $this->continue('registration');
    }
}

// Step 2: Account Security
#[WorkflowName('registration')]
class SecurityStep extends Component
{
    use InteractsWithWorkflows;
    
    #[WorkflowState(encrypt: true)]
    public ?string $password = null;
    
    public function submit()
    {
        $this->validate(['password' => 'required|min:8']);
        
        // Access previous step's data
        $email = $this->getWorkflowState('email');
        
        // Create user with all collected data
        User::create([
            'first_name' => $this->getWorkflowState('firstName'),
            'last_name' => $this->getWorkflowState('lastName'),
            'email' => $email,
            'password' => Hash::make($this->password),
        ]);
        
        $this->continue('registration');
    }
}
```

### Preserving Cart Data

```php
#[WorkflowName('checkout')]
class CheckoutFlow extends Component
{
    use InteractsWithWorkflows;
    
    #[WorkflowState(namespace: 'cart')]
    public array $items = [];
    
    #[WorkflowState(namespace: 'shipping')]
    public ?string $address = null;
    
    #[WorkflowState(namespace: 'payment', encrypt: true)]
    public ?array $cardDetails = null;
    
    // Runs after saved state is restored; mount() runs before
    public function booted()
    {
        // Load existing cart
        if (empty($this->items)) {
            $this->items = session('cart', []);
        }
    }
    
    public function clearCart()
    {
        $this->clearWorkflowState('cart');
        session()->forget('cart');
    }
}
```

### Capturing State on Completion

```php
use Pixelworxio\LivewireWorkflows\Events\WorkflowStateClearing;

// In a service provider or listener
Event::listen(WorkflowStateClearing::class, function ($event) {
    if ($event->flow === 'onboarding') {
        // Save onboarding analytics
        OnboardingAnalytics::create([
            'user_id' => $event->userKey,
            'completed_at' => now(),
            'form_data' => $event->stateData,
        ]);
    }
});
```

## Best Practices

1. **Declare the workflow name**: Add `#[WorkflowStep]` or `#[WorkflowName]` to components using state, see [Setting Workflow Name](README.md#setting-workflow-name)
2. **Use Encryption**: Encrypt sensitive data with `encrypt: true`
3. **Namespace Related Data**: Group related keys with `namespace`
4. **Validate Before Storage**: Validate data before persisting it
5. **Clear When Done**: State auto-clears on completion, but clear manually if workflow is abandoned
6. **Listen to Events**: Use `WorkflowStateClearing` to archive important data

## Troubleshooting

**State not persisting?**
- Ensure your component has `#[WorkflowStep]` or `#[WorkflowName]`, or is rendered on a workflow step route
- Verify `WORKFLOWS_REPOSITORY=eloquent` is set in your `.env`
- Confirm the `workflow_states` table exists: run `php artisan migrate`

**State not hydrating?**
- Confirm properties have the `#[WorkflowState]` attribute
- Make sure `bootInteractsWithWorkflows()` is being called
- Check property visibility (public properties work best)

**Encryption errors?**
- Ensure `APP_KEY` is set in your `.env`
- Verify Laravel's encryption is working: `Crypt::encrypt('test')`
