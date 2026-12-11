@props([
    'title' => null,
    'description' => null,
])

<section {{ $attributes->class('space-y-4') }}>
    @if ($title || isset($actions))
        <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
            <div class="space-y-1">
                @if ($title)
                    <flux:heading level="3" size="lg">{{ $title }}</flux:heading>
                @endif

                @if ($description)
                    <flux:text>{{ $description }}</flux:text>
                @endif
            </div>

            @if (isset($actions) && ! $actions->isEmpty())
                <div class="flex flex-wrap items-center gap-2">
                    {{ $actions }}
                </div>
            @endif
        </div>
    @endif

    {{ $slot }}
</section>
