<?php

use Livewire\Component;

new class extends Component {}; ?>

<section class="space-y-4">
    <x-ui.section :title="__('Delete account')" :description="__('Delete your account and all of its resources')">
        <flux:modal.trigger name="confirm-user-deletion">
            <flux:button variant="danger" icon="trash" data-test="delete-user-button">
                {{ __('Delete account') }}
            </flux:button>
        </flux:modal.trigger>
    </x-ui.section>

    <livewire:pages::settings.delete-user-modal />
</section>
