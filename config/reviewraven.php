<?php

return [
    'costs' => [
        'input_per_1k' => env('REVIEWRAVEN_COST_INPUT', 0.002),
        'output_per_1k' => env('REVIEWRAVEN_COST_OUTPUT', 0.008),
    ],
    'max_tool_reads' => 10,
    'max_diff_lines' => 2000,
    'ai_deadline_seconds' => 540,
    'ai_call_timeout' => 300,
];
