<div class="flex w-full flex-col gap-8 md:flex-row">
    <aside class="w-full shrink-0 md:sticky md:top-6 md:w-56 md:self-start">
        <flux:navlist aria-label="{{ __('Settings') }}">
            <flux:navlist.item :href="route('profile.edit')" wire:navigate>{{ __('Profile') }}</flux:navlist.item>
            <flux:navlist.item :href="route('security.edit')" wire:navigate>{{ __('Security') }}</flux:navlist.item>
            <flux:navlist.item :href="route('appearance.edit')" wire:navigate>{{ __('Appearance') }}</flux:navlist.item>
        </flux:navlist>
    </aside>

    <flux:separator class="md:hidden" />

    <div class="min-w-0 flex-1">
        <x-ui.page-header :title="$heading ?? ''" :description="$subheading ?? ''" />

        <div class="mt-6 w-full max-w-2xl">
            {{ $slot }}
        </div>
    </div>
</div>
