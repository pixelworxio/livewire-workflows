<?php

declare(strict_types=1);

namespace Pixelworxio\LivewireWorkflows\Support;

use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Pixelworxio\LivewireWorkflows\Contracts\WorkflowStateRepository;
use Pixelworxio\LivewireWorkflows\Registrar\WorkflowRegistrar;

/**
 * Decides whose workflow state a request reads and writes.
 *
 * Guests get a random key kept in their session, so their state survives
 * session regeneration and moves to their account when they log in.
 */
class UserKeyResolver
{
    public const SESSION_KEY = 'livewire-workflows.guest_key';

    /**
     * Get the user key: the authenticated user's ID, the session's guest key,
     * or an IP and user agent fingerprint when there is no session.
     */
    public function resolve(Request $request): string|int
    {
        if ($user = $request->user()) {
            return $user->getAuthIdentifier();
        }

        if ($request->hasSession()) {
            return $this->guestKey($request->session());
        }

        return 'guest-'.md5($request->ip().($request->userAgent() ?? 'unknown'));
    }

    /**
     * Move the guest's workflow state to the user who just logged in.
     */
    public function claimGuestState(Login $event): void
    {
        // Another guard's user IDs can match those of the guard workflows read.
        if ($event->guard !== Auth::getDefaultDriver() || ! request()->hasSession()) {
            return;
        }

        // Forget the key even if state stays behind, so the next user of this browser cannot claim it.
        $guestKey = request()->session()->pull(self::SESSION_KEY);

        if ($guestKey === null) {
            return;
        }

        try {
            foreach ($this->flows() as $flow) {
                app(WorkflowRuns::class)->moveAll($flow, $guestKey, $event->user->getAuthIdentifier());
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Copy a run of a guest's workflow to a visitor who has no saved data of their own for it.
     *
     * The visitor never takes over the guest's key: whoever made the link could
     * then read what the visitor enters.
     *
     * @param  array<string, string>|null  $run  Route parameters of the run; defaults to the guest's most recent one
     */
    public function copyGuestState(string $flow, string $guestKey, string|int $visitorKey, ?array $run = null): void
    {
        $runs = app(WorkflowRuns::class);
        $latest = $runs->latest($flow, $guestKey); // Also moves v1.0.0 state to its run, so call it either way.
        $run ??= $latest;

        if ($run !== null) {
            $runs->open($flow, $visitorKey, $run);
        }

        $visitorState = app(WorkflowStateRepository::class)->getAllState($runs->keyFor($flow, $run), $visitorKey);
        unset($visitorState['_route_parameters']);

        // Viewing a step stores its untouched properties, so empty values are not saved data.
        if (array_filter($visitorState, filled(...))) {
            return;
        }

        $runs->copy($flow, $guestKey, $visitorKey, $run);
    }

    protected function guestKey(Session $session): string
    {
        if ($guestKey = $session->get(self::SESSION_KEY)) {
            return $guestKey;
        }

        $guestKey = 'guest-'.Str::uuid();

        // Up to v1.0.0, guest state was keyed by session ID.
        foreach ($this->flows() as $flow) {
            foreach ($this->sessionIdKeys($session, $flow) as $sessionId) {
                app(WorkflowRuns::class)->moveAll($flow, $sessionId, $guestKey);
            }
        }

        // Stored last, so a failed move is tried again on the next request.
        $session->put(self::SESSION_KEY, $guestKey);

        return $guestKey;
    }

    /**
     * Get the session IDs that may hold this guest's state for a workflow.
     *
     * The session repository keeps earlier IDs inside the session. It also keeps
     * the keys of users who logged out, which a guest must not take over.
     *
     * @return array<int, string>
     */
    protected function sessionIdKeys(Session $session, string $flow): array
    {
        $stored = array_filter(
            array_keys((array) $session->get('workflows.'.$flow)),
            fn (string|int $key) => strlen((string) $key) === 40 && ctype_alnum((string) $key),
        );

        return array_unique([...$stored, $session->getId()]);
    }

    /**
     * @return array<int, string>
     */
    protected function flows(): array
    {
        return array_map('strval', array_keys(app(WorkflowRegistrar::class)->all()));
    }
}
