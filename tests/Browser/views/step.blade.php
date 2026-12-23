<div>
    @if ($user)
        <p>Logged in as {{ $user->name }}</p>
    @endif

    <form wire:submit="save">
        <label for="{{ $field }}">{{ ucfirst($field) }}</label>
        <input id="{{ $field }}" type="text" wire:model.live="{{ $field }}">
        <p>Saved: {{ $this->{$field} }}</p>
        <button type="submit">Continue</button>
    </form>

    <button type="button" wire:click="goBack">Back</button>
    <p>Back pressed: {{ $backPresses }}</p>

    <button type="button" wire:click="share">Share</button>
    <p id="resume-link">{{ $resumeLink }}</p>
</div>
