@props([
    'value' => null,
    'currency' => '$',
])

@php
    $amount = is_numeric($value) ? (float) $value : null;

    if ($amount === null) {
        $formatted = null;
    } else {
        $decimals = match (true) {
            abs($amount) >= 1 => 2,
            abs($amount) >= 0.01 => 4,
            default => 6,
        };

        $number = rtrim(rtrim(number_format($amount, $decimals, '.', ''), '0'), '.');

        if (! str_contains($number, '.')) {
            $number .= '.00';
        } else {
            [$whole, $fraction] = explode('.', $number, 2);
            $number = $whole.'.'.str_pad($fraction, 2, '0');
        }

        $formatted = $currency.$number;
    }
@endphp

@if ($formatted !== null)
    <span {{ $attributes->merge(['title' => (string) $value]) }}>{{ $formatted }}</span>
@else
    <span {{ $attributes->class('text-zinc-400 dark:text-zinc-500') }}>—</span>
@endif
