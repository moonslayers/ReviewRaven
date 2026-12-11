<?php

return [
    'costs' => [
        'input_per_1k' => env('REVIEWRAVEN_COST_INPUT', 0.002),
        'output_per_1k' => env('REVIEWRAVEN_COST_OUTPUT', 0.008),
    ],
    'auto_review' => filter_var(env('REVIEWRAVEN_AUTO_REVIEW', true), FILTER_VALIDATE_BOOLEAN),
    'max_tool_reads' => 10,
    'max_diff_lines' => 2000,
    'ai_deadline_seconds' => 540,
    'ai_call_timeout' => 300,
    'context_max_full_diff_chars' => 150000,
    'context_max_incremental_diff_chars' => 60000,
    'context_max_previous_findings' => 50,
];
