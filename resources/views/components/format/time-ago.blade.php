@props([
    'value' => null,
    'short' => false,
])

@php
    $date = \App\Support\DateParser::parse($value);
@endphp

@if ($date)
    <time datetime="{{ $date->toIso8601String() }}" title="{{ $date->toDayDateTimeString() }}" {{ $attributes }}>{{ $date->diffForHumans(short: $short) }}</time>
@else
    <span {{ $attributes->class('text-zinc-400 dark:text-zinc-500') }}>—</span>
@endif
