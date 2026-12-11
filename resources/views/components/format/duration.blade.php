@props([
    'from' => null,
    'to' => null,
])

@php
    $start = \App\Support\DateParser::parse($from);

    $end = \App\Support\DateParser::parse($to);

    $seconds = $start ? (int) abs($start->diffInSeconds($end ?? now())) : null;

    $formatted = match (true) {
        $seconds === null => null,
        $seconds < 60 => $seconds.'s',
        $seconds < 3600 => intdiv($seconds, 60).'m '.($seconds % 60).'s',
        default => intdiv($seconds, 3600).'h '.intdiv($seconds % 3600, 60).'m',
    };

    $title = $start
        ? $start->toDayDateTimeString().' → '.($end ?? now())->toDayDateTimeString().($end ? '' : ' (running)')
        : null;
@endphp

@if ($formatted !== null)
    <span {{ $attributes->merge(['title' => $title]) }}>{{ $formatted }}</span>
@else
    <span {{ $attributes->class('text-zinc-400 dark:text-zinc-500') }}>—</span>
@endif
