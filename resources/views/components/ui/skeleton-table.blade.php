@props([
    'rows' => 5,
    'columns' => 4,
    'header' => true,
])

@php
    $cellWidths = ['w-1/3', 'flex-1', 'flex-1', 'flex-1', 'flex-1'];
@endphp

<div {{ $attributes->class('space-y-4') }} aria-hidden="true" aria-busy="true">
    @if ($header)
        <div class="flex items-center gap-4 border-b border-zinc-200 pb-3 dark:border-zinc-700">
            @for ($column = 0; $column < $columns; $column++)
                @php $headerClass = 'h-3 '.$cellWidths[$column % count($cellWidths)]; @endphp
                <flux:skeleton :class="$headerClass" animate="pulse" />
            @endfor
        </div>
    @endif

    @for ($row = 0; $row < $rows; $row++)
        <div class="flex items-center gap-4" wire:key="skeleton-row-{{ $row }}">
            @for ($column = 0; $column < $columns; $column++)
                @php $cellClass = 'h-4 '.$cellWidths[$column % count($cellWidths)]; @endphp
                <flux:skeleton :class="$cellClass" animate="pulse" />
            @endfor
        </div>
    @endfor
</div>
