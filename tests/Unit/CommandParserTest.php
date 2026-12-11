<?php

use App\Services\Commands\CommandParser;

it('parses help command', function () {
    $p = new CommandParser;
    expect($p->parse('/help'))->toBe(['command' => 'help', 'args' => '']);
});

it('parses ask with args', function () {
    $p = new CommandParser;
    expect($p->parse('/ask what is this?'))->toBe(['command' => 'ask', 'args' => 'what is this?']);
});

it('returns null for non-command', function () {
    $p = new CommandParser;
    expect($p->parse('hello world'))->toBeNull();
});
