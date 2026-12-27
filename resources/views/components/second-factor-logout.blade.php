<form method="POST" action="{{ route('logout') }}">
    @csrf
    <flux:button type="submit" variant="ghost" class="w-full">{{ __('Log Out') }}</flux:button>
</form>
