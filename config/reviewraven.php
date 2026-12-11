<?php

return [
    'costs' => [
        'input_per_1k' => env('REVIEWRAVEN_COST_INPUT', 0.002),
        'output_per_1k' => env('REVIEWRAVEN_COST_OUTPUT', 0.008),
    ],
    'auto_review' => filter_var(env('REVIEWRAVEN_AUTO_REVIEW', true), FILTER_VALIDATE_BOOLEAN),
    'max_tool_reads' => (int) env('REVIEWRAVEN_MAX_TOOL_READS', 10),
    'max_findings' => (int) env('REVIEWRAVEN_MAX_FINDINGS', 20),
    'file_read_max_lines' => (int) env('REVIEWRAVEN_FILE_READ_MAX_LINES', 2000),
    'ai_deadline_seconds' => (int) env('REVIEWRAVEN_AI_DEADLINE_SECONDS', 540),
    'ai_call_timeout' => (int) env('REVIEWRAVEN_AI_CALL_TIMEOUT', 300),
    'ai_max_tokens' => (int) env('REVIEWRAVEN_AI_MAX_TOKENS', 4096),
    'context_max_full_diff_chars' => (int) env('REVIEWRAVEN_CONTEXT_MAX_FULL_DIFF_CHARS', 150000),
    'context_max_incremental_diff_chars' => (int) env('REVIEWRAVEN_CONTEXT_MAX_INCREMENTAL_DIFF_CHARS', 60000),
    'context_max_previous_findings' => (int) env('REVIEWRAVEN_CONTEXT_MAX_PREVIOUS_FINDINGS', 50),
    'http_timeout' => (int) env('REVIEWRAVEN_HTTP_TIMEOUT', 20),
    'http_retries' => (int) env('REVIEWRAVEN_HTTP_RETRIES', 2),
    'http_retry_delay_ms' => (int) env('REVIEWRAVEN_HTTP_RETRY_DELAY_MS', 200),
    'rate_limit_pause_minutes' => (int) env('REVIEWRAVEN_RATE_LIMIT_PAUSE_MINUTES', 10),
    'truncation_max_body_chars' => (int) env('REVIEWRAVEN_TRUNCATION_MAX_BODY_CHARS', 60000),
    'poll_interval_minutes_default' => (int) env('REVIEWRAVEN_POLL_INTERVAL_MINUTES', 1),
    'job_timeout' => (int) env('REVIEWRAVEN_JOB_TIMEOUT', 600),
    'job_tries' => (int) env('REVIEWRAVEN_JOB_TRIES', 1),
    'job_unique_for' => (int) env('REVIEWRAVEN_JOB_UNIQUE_FOR', 600),
    'poll_job_timeout' => (int) env('REVIEWRAVEN_POLL_JOB_TIMEOUT', 60),
    'poll_job_tries' => (int) env('REVIEWRAVEN_POLL_JOB_TRIES', 3),
];
