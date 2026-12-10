<?php

return [
    /*
     * Smoke-test marker for PR polling/review validation.
     * This comment is intentionally harmless and reversible.
     * It exists only to provide a small, reviewable diff.
     * Remove once the polling + review flow is verified.
     */
    'costs' => [
        'input_per_1k' => env('REVIEWRAVEN_COST_INPUT', 0.002),
        'output_per_1k' => env('REVIEWRAVEN_COST_OUTPUT', 0.008),
    ],
    'max_tool_reads' => 10,
    'max_diff_lines' => 2000,
];
