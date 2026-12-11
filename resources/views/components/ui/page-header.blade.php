@props([
    'title' => null,
    'description' => null,
    'level' => 2,
])

<div {{ $attributes->class('flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between') }}>
    <div class="min-w-0 space-y-1">
        @if ($title)
            <flux:heading :level="$level" size="xl">{{ $title }}</flux:heading>
        @endif

        @if ($description)
            <flux:text class="max-w-2xl">{{ $description }}</flux:text>
        @endif
    </div>

    @if (isset($actions) && ! $actions->isEmpty())
        <div class="flex shrink-0 flex-wrap items-center gap-2">
            {{ $actions }}
        </div>
    @endif
</div>
