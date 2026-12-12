<?php

namespace App\Services\AI;

use App\Enums\ReviewCommentStatus;
use App\Models\AgentSetting;
use App\Models\AiProvider;
use App\Models\PullRequest;
use App\Models\ReviewComment;
use App\Services\AI\Concerns\ChatsWithAi;
use App\Services\GitHub\GitHubFileService;
use App\Services\Reviews\ReviewMarkdownRenderer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class AiReviewService
{
    use ChatsWithAi;

    public function __construct(
        private ContextCompactor $compactor,
        private ReviewMarkdownRenderer $renderer,
    ) {}

    /**
     * @return Collection<int, AiProvider>
     */
    public function providersFor(PullRequest $pullRequest): Collection
    {
        $repository = $pullRequest->repository;
        $override = $repository->aiProvider;

        $active = AiProvider::query()
            ->where('is_active', true)
            ->when($repository->githubConnection?->user_id, fn ($q, $userId) => $q->where('user_id', $userId))
            ->orderBy('priority')
            ->get();

        if ($override && $override->is_active) {
            return collect([$override])->merge($active->reject(fn (AiProvider $p) => $p->id === $override->id));
        }

        return $active;
    }

    /**
     * Build the review context: the full PR diff, the diff since the last
     * reviewed commit and the findings already reported on this pull request.
     */
    public function buildContext(PullRequest $pullRequest, GitHubFileService $github): ReviewContext
    {
        $repository = $pullRequest->repository;
        [$owner, $repo] = explode('/', $repository->full_name, 2);
        $head = (string) $pullRequest->head_sha;
        $baseRef = (string) ($repository->default_branch ?: 'main');

        $full = $github->getCompareDiff($owner, $repo, $baseRef, $head);
        if ($full === null || trim($full) === '') {
            $full = $github->getPullRequestDiff($owner, $repo, $pullRequest->number);
        }
        $full = (string) $full;

        $incremental = '';
        $hasIncremental = false;
        $lastReviewed = (string) ($pullRequest->last_reviewed_sha ?? '');
        if ($lastReviewed !== '' && $lastReviewed !== $head) {
            $compare = $github->getCompareDiff($owner, $repo, $lastReviewed, $head);
            if ($compare !== null) {
                $incremental = $this->limitContext($compare, (int) config('reviewraven.context_max_incremental_diff_chars', 60000));
                $hasIncremental = true;
            }
        }

        $previous = ReviewComment::query()
            ->where('pull_request_id', $pullRequest->id)
            ->where('status', ReviewCommentStatus::Active)
            ->orderBy('id')
            ->limit((int) config('reviewraven.context_max_previous_findings', 50))
            ->get(['cause_hash', 'title', 'path', 'line', 'status'])
            ->map(fn (ReviewComment $comment): array => [
                'cause_hash' => $comment->cause_hash,
                'title' => $comment->title,
                'path' => (string) $comment->path,
                'line' => (int) $comment->line,
                'status' => $comment->status->value,
            ])
            ->all();

        return new ReviewContext($full, $incremental, $previous, $baseRef, $head, $hasIncremental);
    }

    /**
     * @return array{summary: string, findings: array<int, array<string, mixed>>, review: array<string, mixed>, tokens_in: int, tokens_out: int, model: mixed, meta?: array<string, mixed>}
     */
    public function review(PullRequest $pullRequest, AgentSetting $settings, AiProvider $provider, GitHubFileService $github): array
    {
        $deadline = $this->newDeadline();
        $context = $this->buildContext($pullRequest, $github);
        $budget = (int) config('reviewraven.context_max_full_diff_chars', 150000);

        if ($budget > 0 && mb_strlen($context->fullDiff) > $budget) {
            Log::warning('Context budget exceeded; switching to chunked review', [
                'pull_request_id' => $pullRequest->id,
                'provider_id' => $provider->id,
                'diff_chars' => mb_strlen($context->fullDiff),
                'budget' => $budget,
            ]);

            return $this->reviewChunked($pullRequest, $settings, $provider, $github, $context, $deadline);
        }

        try {
            return $this->reviewWithContext($pullRequest, $settings, $provider, $github, $context, $deadline);
        } catch (\Throwable $e) {
            $invalidJson = str_contains($e->getMessage(), 'Invalid LLM JSON response');
            if (! $this->isContextOverflow($e) && ! $invalidJson) {
                throw $e;
            }

            if ($invalidJson) {
                Log::warning('Invalid LLM JSON response; falling back to chunked review', [
                    'pull_request_id' => $pullRequest->id,
                    'provider_id' => $provider->id,
                ]);
            }

            Log::warning('Context overflow after compaction; falling back to chunked review', [
                'pull_request_id' => $pullRequest->id,
                'provider_id' => $provider->id,
            ]);

            return $this->reviewChunked($pullRequest, $settings, $provider, $github, $context, $deadline);
        }
    }

    /**
     * @return array{summary: string, findings: array<int, array<string, mixed>>, review: array<string, mixed>, tokens_in: int, tokens_out: int, model: mixed}
     */
    public function reviewWithContext(PullRequest $pullRequest, AgentSetting $settings, AiProvider $provider, GitHubFileService $github, ?ReviewContext $contextOverride = null, ?\DateTimeInterface $deadline = null): array
    {
        $repository = $pullRequest->repository;
        [$owner, $repo] = explode('/', $repository->full_name, 2);
        $context = $contextOverride ?? $this->buildContext($pullRequest, $github);

        $system = ReviewRavenPrompt::system($settings);

        $messages = [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $context->toPrompt((string) $pullRequest->number)],
        ];

        $toolReads = 0;
        $maxReads = (int) config('reviewraven.max_tool_reads', 10);
        $deadline ??= $this->newDeadline();

        $compacted = false;

        $maxIterations = 8;
        for ($i = 0; $i < $maxIterations; $i++) {
            if ($this->deadlineReached($deadline)) {
                throw new \RuntimeException('AI deadline exceeded');
            }

            $tools = $i === $maxIterations - 1 ? [] : [
                'read_file' => [
                    'name' => 'read_file',
                    'description' => 'Read a file from the PR head branch',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'path' => ['type' => 'string'],
                            'offset' => ['type' => 'integer'],
                            'limit' => ['type' => 'integer'],
                        ],
                        'required' => ['path'],
                    ],
                ],
            ];

            try {
                $response = $this->chat($provider, $messages, $tools, $deadline);
            } catch (\Throwable $e) {
                if (! $compacted && $this->isContextOverflow($e)) {
                    $compacted = true;
                    Log::info('Context compaction applied during review', [
                        'pull_request_id' => $pullRequest->id,
                        'provider_id' => $provider->id,
                    ]);
                    $summary = $this->compactor->summarize($provider, $messages, $deadline);
                    $messages = $this->compactionMessages($messages, $summary, $system);

                    $i--;

                    continue;
                }

                throw $e;
            }

            if ($provider->type->value === 'anthropic_compatible') {
                $content = is_array($response['content'] ?? null) ? $response['content'] : [];
                $toolUses = array_values(array_filter($content, fn ($b) => ($b['type'] ?? '') === 'tool_use'));
                if ($toolUses === [] || $tools === []) {
                    $text = collect($content)->firstWhere('type', 'text')['text'] ?? '';

                    return $this->parseResult($text, $response);
                }
                $messages[] = ['role' => 'assistant', 'content' => $content];
                $toolResults = [];
                foreach ($toolUses as $toolUse) {
                    if ($toolReads >= $maxReads) {
                        $toolResults[] = ['type' => 'tool_result', 'tool_use_id' => $toolUse['id'], 'content' => 'Tool read limit reached'];

                        continue;
                    }
                    $toolReads++;
                    $result = $github->readFileFromBranch($owner, $repo, $toolUse['input']['path'] ?? '', $pullRequest->head_sha, (int) ($toolUse['input']['offset'] ?? 1), (int) ($toolUse['input']['limit'] ?? 2000));
                    $toolResults[] = ['type' => 'tool_result', 'tool_use_id' => $toolUse['id'], 'content' => $result];
                }
                $messages[] = ['role' => 'user', 'content' => $toolResults];
            } else {
                $choice = $response['choices'][0]['message'] ?? [];
                $toolCalls = $choice['tool_calls'] ?? [];
                if ($toolCalls === [] || $tools === []) {
                    return $this->parseResult($choice['content'] ?? '', $response);
                }
                $messages[] = $choice;
                $toolMessages = [];
                foreach ($toolCalls as $call) {
                    if ($toolReads >= $maxReads) {
                        $toolMessages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => 'Tool read limit reached'];

                        continue;
                    }
                    $toolReads++;
                    $args = json_decode($call['function']['arguments'] ?? '{}', true) ?: [];
                    $result = $github->readFileFromBranch($owner, $repo, $args['path'] ?? '', $pullRequest->head_sha, (int) ($args['offset'] ?? 1), (int) ($args['limit'] ?? 2000));
                    $toolMessages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => $result];
                }
                array_push($messages, ...$toolMessages);
            }
        }

        throw new \RuntimeException('LLM did not return final JSON');
    }

    /**
     * Chunked fallback: split the PR diff by file and review each chunk.
     *
     * @return array{summary: string, findings: array<int, array<string, mixed>>, review: array<string, mixed>, tokens_in: int, tokens_out: int, model: mixed, meta: array<string, mixed>}
     */
    public function reviewChunked(PullRequest $pullRequest, AgentSetting $settings, AiProvider $provider, GitHubFileService $github, ?ReviewContext $contextOverride = null, ?\DateTimeInterface $deadline = null): array
    {
        $deadline ??= $this->newDeadline();
        $context = $contextOverride ?? $this->buildContext($pullRequest, $github);
        $chunks = $this->splitDiff($context->fullDiff, $this->chunkBudget());
        Log::info('Chunked review started', [
            'pull_request_id' => $pullRequest->id,
            'provider_id' => $provider->id,
            'chunks' => count($chunks) ?: 1,
        ]);
        if ($chunks === []) {
            $chunks = [$context->fullDiff];
        }

        $maxChunks = (int) config('reviewraven.context_max_chunks', 25);
        $maxChars = (int) config('reviewraven.context_max_total_chars', 400000);
        $total = count($chunks);
        $processedChars = 0;
        $allFindings = [];
        $summaries = [];
        $tokensIn = 0;
        $tokensOut = 0;
        $model = null;
        $review = [];
        $succeeded = 0;
        $lastError = null;
        $partial = false;
        $partialReason = null;

        foreach ($chunks as $index => $chunk) {
            if ($this->deadlineReached($deadline)) {
                $partial = true;
                $partialReason = 'deadline';
                break;
            }
            if ($maxChunks > 0 && $index >= $maxChunks) {
                $partial = true;
                $partialReason = 'max_chunks';
                break;
            }
            if ($maxChars > 0 && $processedChars >= $maxChars) {
                $partial = true;
                $partialReason = 'max_chars';
                break;
            }
            $processedChars += mb_strlen($chunk);

            $ctx = new ReviewContext($chunk, $context->incrementalDiff, $context->previousFindings, $context->baseRef, $context->headSha, $context->hasIncremental);
            Log::info('Chunk review started', [
                'pull_request_id' => $pullRequest->id,
                'provider_id' => $provider->id,
                'chunk' => $index + 1,
                'chunks' => $total,
                'chars' => mb_strlen($chunk),
            ]);
            try {
                $result = $this->reviewWithContext($pullRequest, $settings, $provider, $github, $ctx, $deadline);
            } catch (\Throwable $e) {
                $lastError = $e;
                Log::warning('Chunk review failed; continuing with the remaining chunks', [
                    'pull_request_id' => $pullRequest->id,
                    'provider_id' => $provider->id,
                    'chunk' => $index + 1,
                    'chunks' => $total,
                    'overflow' => $this->isContextOverflow($e),
                    'error' => $e->getMessage(),
                ]);

                continue;
            }
            $succeeded++;
            Log::info('Chunk review completed', [
                'pull_request_id' => $pullRequest->id,
                'provider_id' => $provider->id,
                'chunk' => $index + 1,
                'chunks' => $total,
                'tokens_in' => $result['tokens_in'],
                'tokens_out' => $result['tokens_out'],
            ]);
            $summaries[] = $result['summary'];
            foreach ($result['findings'] as $finding) {
                $allFindings[] = $finding;
            }
            $tokensIn += $result['tokens_in'];
            $tokensOut += $result['tokens_out'];
            $model = $result['model'] ?? $model;
            if ($review === []) {
                $review = $result['review'];
            }
        }

        if ($succeeded === 0) {
            $message = 'All chunked reviews failed: '.($lastError?->getMessage() ?? 'unknown error');
            if ($lastError !== null && $this->isContextOverflow($lastError)) {
                throw new \RuntimeException('CONTEXT_OVERFLOW after chunking: '.$message, 0, $lastError);
            }

            throw new \RuntimeException($message, 0, $lastError);
        }

        $deduped = $this->dedupeFindings($allFindings);

        return [
            'summary' => implode("\n\n", array_filter($summaries)),
            'findings' => $deduped,
            'review' => $review,
            'tokens_in' => $tokensIn,
            'tokens_out' => $tokensOut,
            'model' => $model,
            'meta' => [
                'chunked' => true,
                'chunks' => $total,
                'completed_chunks' => $succeeded,
                'partial' => $partial,
                'partial_reason' => $partialReason,
            ],
        ];
    }

    private function chunkBudget(): int
    {
        $budget = (int) config('reviewraven.context_chunk_max_chars', 0);
        if ($budget > 0) {
            return $budget;
        }

        return (int) config('reviewraven.context_max_full_diff_chars', 150000);
    }

    /**
     * Group whole files into chunks up to the budget and split a single file
     * that exceeds it by hunks/lines, so one giant file cannot produce an
     * unbounded prompt.
     *
     * @return array<int, string>
     */
    private function splitDiff(string $diff, int $budget): array
    {
        $files = $this->splitDiffByFile($diff);
        if ($budget <= 0) {
            return $files;
        }

        $chunks = [];
        $current = '';
        foreach ($files as $file) {
            if (mb_strlen($file) > $budget) {
                if ($current !== '') {
                    $chunks[] = $current;
                    $current = '';
                }
                foreach ($this->splitOversizedFile($file, $budget) as $piece) {
                    $chunks[] = $piece;
                }

                continue;
            }

            if ($current !== '' && mb_strlen($current) + mb_strlen($file) > $budget) {
                $chunks[] = $current;
                $current = '';
            }
            $current .= $file;
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * Split one oversized file, keeping its diff header on every piece.
     *
     * @return array<int, string>
     */
    private function splitOversizedFile(string $file, int $budget): array
    {
        $lines = preg_split('/(?<=\n)/', $file) ?: [$file];
        $header = [];
        $body = [];
        $inBody = false;
        foreach ($lines as $line) {
            if (! $inBody && ! str_starts_with($line, '@@')) {
                $header[] = $line;
            } else {
                $inBody = true;
                $body[] = $line;
            }
        }

        if ($body === []) {
            return $this->sliceByChars($file, $budget);
        }

        $prefix = implode('', $header);
        $prefixLength = mb_strlen($prefix);
        if ($prefixLength >= $budget || $budget - $prefixLength < 128) {
            return $this->sliceByChars($file, $budget);
        }

        $effective = $budget - $prefixLength;
        $pieces = [];
        $current = '';
        foreach ($body as $line) {
            while (mb_strlen($line) > $effective) {
                $pieces[] = $prefix.$current.mb_substr($line, 0, $effective);
                $current = '';
                $line = mb_substr($line, $effective);
            }
            if ($current !== '' && mb_strlen($current) + mb_strlen($line) > $effective) {
                $pieces[] = $prefix.$current;
                $current = '';
            }
            $current .= $line;
        }
        if ($current !== '') {
            $pieces[] = $prefix.$current;
        }

        return $pieces === [] ? [$file] : $pieces;
    }

    /**
     * @return array<int, string>
     */
    private function sliceByChars(string $text, int $budget): array
    {
        $budget = max(1, $budget);
        $pieces = [];
        $length = mb_strlen($text);
        for ($offset = 0; $offset < $length; $offset += $budget) {
            $pieces[] = mb_substr($text, $offset, $budget);
        }

        return $pieces === [] ? [$text] : $pieces;
    }

    /**
     * @return array<int, string>
     */
    private function splitDiffByFile(string $diff): array
    {
        $chunks = [];
        $current = '';
        foreach (preg_split('/(?=^diff --git )/m', $diff) ?: [] as $part) {
            if (trim($part) === '') {
                continue;
            }
            if (str_starts_with(trim($part), 'diff --git ')) {
                if ($current !== '') {
                    $chunks[] = $current;
                }
                $current = $part;
            } else {
                $current .= $part;
            }
        }
        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     * @return array<int, array<string, mixed>>
     */
    private function dedupeFindings(array $findings): array
    {
        $seen = [];
        $unique = [];
        foreach ($findings as $finding) {
            $cause = $this->renderer->findingCause($finding);
            if (isset($seen[$cause])) {
                continue;
            }
            $seen[$cause] = true;
            $unique[] = $finding;
        }

        return $unique;
    }

    private function newDeadline(): \DateTimeInterface
    {
        return now()->addSeconds((int) config('reviewraven.ai_deadline_seconds', 540));
    }

    private function deadlineReached(?\DateTimeInterface $deadline): bool
    {
        return $deadline !== null && $deadline->getTimestamp() <= now()->getTimestamp();
    }

    /**
     * Rebuild the conversation after compaction: keep the summary and only the
     * small trailing messages (tool results). The full diff is never re-injected.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    private function compactionMessages(array $messages, string $summary, string $system): array
    {
        $rebuilt = [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => "## COMPACTION SUMMARY\n".$summary."\n\nContinue the review from where you left off. Do not restart from scratch."],
        ];

        $max = (int) config('reviewraven.context_compaction_tail_chars', 8000);
        foreach (array_slice($messages, 2) as $message) {
            if (($message['role'] ?? '') === 'system') {
                continue;
            }
            $content = $message['content'] ?? '';
            $size = is_string($content) ? mb_strlen($content) : mb_strlen((string) json_encode($content));
            if ($size > $max) {
                continue;
            }
            $rebuilt[] = $message;
        }

        return $rebuilt;
    }

    /**
     * Keep a diff inside the configured character budget without splitting it
     * into an unbounded prompt.
     */
    private function limitContext(string $diff, int $limit): string
    {
        if ($limit <= 0 || mb_strlen($diff) <= $limit) {
            return $diff;
        }

        return mb_substr($diff, 0, $limit)."\n… (diff truncated to {$limit} characters)";
    }

    /**
     * Decode the first valid JSON object found in the model output, tolerating
     * prose or code fences around it.
     *
     * @return array<string, mixed>|null
     */
    private function decodeJson(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        $data = json_decode($text, true);
        if (is_array($data)) {
            return $data;
        }

        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        while ($start !== false && $end !== false && $end > $start) {
            $data = json_decode(substr($text, $start, $end - $start + 1), true);
            if (is_array($data)) {
                return $data;
            }
            $end = strrpos(substr($text, 0, $end), '}');
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array{summary: string, findings: array<int, array<string, mixed>>, review: array<string, mixed>, tokens_in: int, tokens_out: int, model: mixed}
     */
    private function parseResult(string $text, array $response): array
    {
        $data = $this->decodeJson($text);
        if (! is_array($data)) {
            Log::warning('Invalid LLM JSON response', [
                'finish_reason' => $response['choices'][0]['finish_reason'] ?? $response['stop_reason'] ?? null,
                'content_length' => mb_strlen($text),
                'content_start' => mb_substr($text, 0, 200),
            ]);

            throw new \RuntimeException('Invalid LLM JSON response');
        }

        $findings = [];
        foreach ((array) ($data['findings'] ?? []) as $finding) {
            if (is_array($finding)) {
                $findings[] = $finding;
            }
        }

        return [
            'summary' => (string) ($data['summary'] ?? ''),
            'findings' => $findings,
            'review' => $this->parseReviewGuide($data),
            'tokens_in' => (int) ($response['usage']['prompt_tokens'] ?? $response['usage']['input_tokens'] ?? 0),
            'tokens_out' => (int) ($response['usage']['completion_tokens'] ?? $response['usage']['output_tokens'] ?? 0),
            'model' => $response['model'] ?? null,
        ];
    }

    /**
     * Accepts the flat JSON contract or a nested `review` object (PR-Agent style YAML keys).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function parseReviewGuide(array $data): array
    {
        $review = is_array($data['review'] ?? null) ? $data['review'] : [];
        $value = fn (string ...$keys): mixed => collect($keys)
            ->map(fn (string $key): mixed => $review[$key] ?? $data[$key] ?? null)
            ->first(fn (mixed $candidate): bool => $candidate !== null && $candidate !== '');

        $score = $value('score');
        $effort = $value('estimated_effort', 'estimated_effort_to_review');

        return [
            'score' => is_numeric($score) ? max(0, min(100, (int) $score)) : null,
            'estimated_effort' => is_numeric($effort) ? max(1, min(5, (int) $effort)) : null,
            'relevant_tests' => (string) ($value('relevant_tests') ?? ''),
            'possible_issues' => (string) ($value('possible_issues') ?? ''),
            'security_concerns' => (string) ($value('security_concerns') ?? ''),
            'ticket_compliance' => (string) ($value('ticket_compliance') ?? ''),
            'key_issues_to_review' => array_values((array) ($value('key_issues_to_review') ?? [])),
        ];
    }
}
