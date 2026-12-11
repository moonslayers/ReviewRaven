<?php

use Illuminate\Support\Carbon;

afterEach(function () {
    Carbon::setTestNow();
});

test('status badges render a human label for every known status', function () {
    $this->blade('<x-ui.status-badge status="running" />')->assertSee('Running');
    $this->blade('<x-ui.status-badge status="failed" />')->assertSee('Failed');
    $this->blade('<x-ui.status-badge status="completed" />')->assertSee('Completed');
    $this->blade('<x-ui.status-badge status="paused" />')->assertSee('Paused');
    $this->blade('<x-ui.status-badge status="active" />')->assertSee('Active');
    $this->blade('<x-ui.status-badge status="inactive" />')->assertSee('Inactive');
});

test('cost keeps precision for tiny amounts and pads normal ones', function () {
    $this->blade('<x-format.cost :value="0.0042" />')->assertSee('$0.0042');
    $this->blade('<x-format.cost :value="0.000123" />')->assertSee('$0.000123');
    $this->blade('<x-format.cost :value="1.5" />')->assertSee('$1.50');
    $this->blade('<x-format.cost :value="0" />')->assertSee('$0.00');
    $this->blade('<x-format.cost :value="null" />')->assertSee('—');
});

test('tokens abbreviate thousands and millions', function () {
    $this->blade('<x-format.tokens :input="12345" :output="6789" />')
        ->assertSee('12.3k')
        ->assertSee('6.8k');

    $this->blade('<x-format.tokens :input="950" />')->assertSee('950');
    $this->blade('<x-format.tokens :input="2000000" />')->assertSee('2M');
    $this->blade('<x-format.tokens :input="999999" />')->assertSee('1M');
    $this->blade('<x-format.tokens />')->assertSee('—');
});

test('dates render absolute and relative values', function () {
    Carbon::setTestNow('2026-12-10 12:00:00');

    $this->blade('<x-format.date :value="now()" />')->assertSee('Dec 10, 2026');

    $this->blade('<x-format.time-ago :value="now()->subMinutes(5)" />')
        ->assertSee('5 minutes ago');

    $this->blade('<x-format.date :value="null" />')->assertSee('—');
});

test('duration renders compact elapsed time', function () {
    Carbon::setTestNow('2026-12-10 12:00:00');

    $this->blade('<x-format.duration :from="$start" :to="$end" />', [
        'start' => now()->subSeconds(90),
        'end' => now(),
    ])->assertSee('1m 30s');
});
