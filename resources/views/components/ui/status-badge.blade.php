@props([
    'status' => 'pending',
    'label' => null,
    'size' => 'sm',
    'dot' => true,
])

@php
    $normalized = strtolower((string) ($status instanceof \BackedEnum ? $status->value : $status));

    $color = match ($normalized) {
        'pending', 'queued' => 'amber',
        'running' => 'blue',
        'completed', 'reviewed', 'active' => 'green',
        'failed' => 'red',
        'paused' => 'orange',
        default => 'zinc',
    };

    $label ??= __(\Illuminate\Support\Str::headline($normalized));
@endphp

<flux:badge :color="$color" :size="$size" {{ $attributes->class('gap-1.5') }}>
    @if ($dot)
        <span @class([
            'size-1.5 shrink-0 rounded-full bg-current',
            'animate-pulse' => $normalized === 'running',
        ]) aria-hidden="true"></span>
    @endif

    {{ $label }}
</flux:badge>
