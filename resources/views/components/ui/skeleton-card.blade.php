@props([
    'lines' => 3,
    'title' => true,
])

@php
    $lineWidths = ['w-full', 'w-full', 'w-2/3'];
@endphp

<div {{ $attributes->class('rounded-xl border border-zinc-200 p-4 dark:border-zinc-700') }} aria-hidden="true" aria-busy="true">
    <div class="space-y-3">
        @if ($title)
            <flux:skeleton class="h-4 w-1/3" animate="pulse" />
        @endif

        @for ($line = 0; $line < $lines; $line++)
            @php $lineClass = 'h-3 '.$lineWidths[$line % count($lineWidths)]; @endphp
            <flux:skeleton :class="$lineClass" animate="pulse" />
        @endfor
    </div>
</div>
