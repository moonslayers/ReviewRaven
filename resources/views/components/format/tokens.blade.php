@props([
    'input' => null,
    'output' => null,
])

@php
    $abbreviate = function (int|float|null $value): string {
        if ($value === null) {
            return '—';
        }

        $value = (int) $value;

        if ($value < 1000) {
            return (string) $value;
        }

        $thousands = $value / 1000;

        if ($thousands < 999.95) {
            return rtrim(rtrim(number_format($thousands, 1, '.', ''), '0'), '.').'k';
        }

        return rtrim(rtrim(number_format($value / 1_000_000, 1, '.', ''), '0'), '.').'M';
    };

    $title = null;

    if ($input !== null) {
        $title = number_format((int) $input).' in';

        if ($output !== null) {
            $title .= ' / '.number_format((int) $output).' out';
        }
    }
@endphp

<span {{ $title ? $attributes->merge(['title' => $title]) : $attributes }}>{{ $abbreviate($input) }}@if ($output !== null)<span class="text-zinc-400 dark:text-zinc-500"> / </span>{{ $abbreviate($output) }}@endif</span>
