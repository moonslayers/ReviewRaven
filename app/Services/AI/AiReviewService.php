<?php

namespace App\Services\AI;

use App\Models\AgentSetting;
use App\Models\AiProvider;
use App\Models\PullRequest;
use App\Models\ReviewComment;
use App\Services\GitHub\GitHubFileService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

class AiReviewService
{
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
        $full = $this->limitContext($full, (int) config('reviewraven.context_max_full_diff_chars', 150000));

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
            ->where('status', 'active')
            ->orderBy('id')
            ->limit((int) config('reviewraven.context_max_previous_findings', 50))
            ->get(['cause_hash', 'title', 'path', 'line', 'status'])
            ->map(fn (ReviewComment $comment): array => [
                'cause_hash' => $comment->cause_hash,
                'title' => $comment->title,
                'path' => (string) $comment->path,
                'line' => (int) $comment->line,
                'status' => (string) $comment->status,
            ])
            ->all();

        return new ReviewContext($full, $incremental, $previous, $baseRef, $head, $hasIncremental);
    }

    /**
     * @return array{summary: string, findings: array<int, array<string, mixed>>, review: array<string, mixed>, tokens_in: int, tokens_out: int, model: mixed}
     */
    public function review(PullRequest $pullRequest, AgentSetting $settings, AiProvider $provider, GitHubFileService $github): array
    {
        $repository = $pullRequest->repository;
        [$owner, $repo] = explode('/', $repository->full_name, 2);
        $context = $this->buildContext($pullRequest, $github);

        $system = ReviewRavenPrompt::system($settings);

        $messages = [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $context->toPrompt((string) $pullRequest->number)],
        ];

        $toolReads = 0;
        $maxReads = (int) config('reviewraven.max_tool_reads', 10);
        $deadline = now()->addSeconds((int) config('reviewraven.ai_deadline_seconds', 540));

        for ($i = 0; $i < 8; $i++) {
            $response = $this->chat($provider, $messages, [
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
            ], $deadline);

            if ($provider->type === 'anthropic_compatible') {
                $content = is_array($response['content'] ?? null) ? $response['content'] : [];
                $toolUses = array_values(array_filter($content, fn ($b) => ($b['type'] ?? '') === 'tool_use'));
                if ($toolUses === []) {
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
                if ($toolCalls === []) {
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
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<string, array<string, mixed>>  $tools
     * @return array<string, mixed>
     */
    private function chat(AiProvider $provider, array $messages, array $tools, ?\DateTimeInterface $deadline = null): array
    {
        $base = rtrim($provider->base_url, '/');
        $headers = array_merge(['Content-Type' => 'application/json'], $provider->extra_headers ?? []);
        $timeout = $this->timeoutFor($deadline);

        if ($provider->type === 'anthropic_compatible') {
            $anthropicTools = [];
            foreach ($tools as $tool) {
                $anthropicTools[] = [
                    'name' => $tool['name'],
                    'description' => $tool['description'],
                    'input_schema' => $tool['parameters'],
                ];
            }
            $response = Http::withToken($provider->api_key)
                ->timeout($timeout)
                ->withHeaders(array_merge($headers, ['anthropic-version' => '2023-06-01']))
                ->post("{$base}/messages", [
                    'model' => $provider->model,
                    'max_tokens' => 4096,
                    'system' => collect($messages)->firstWhere('role', 'system')['content'] ?? '',
                    'messages' => array_values(array_filter($messages, fn ($m) => $m['role'] !== 'system')),
                    'tools' => $anthropicTools,
                ]);
            $response->throw();

            $data = $response->json();

            return is_array($data) ? $data : [];
        }

        $openaiTools = [];
        foreach ($tools as $tool) {
            $openaiTools[] = ['type' => 'function', 'function' => $tool];
        }

        $response = Http::withToken($provider->api_key)
            ->timeout($timeout)
            ->withHeaders($headers)
            ->post("{$base}/chat/completions", [
                'model' => $provider->model,
                'messages' => $messages,
                'tools' => $openaiTools,
                'tool_choice' => 'auto',
            ]);
        $response->throw();

        $data = $response->json();

        return is_array($data) ? $data : [];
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
     * Keep every HTTP call inside the overall review deadline so the worker
     * timeout can never kill a request mid-spend.
     */
    private function timeoutFor(?\DateTimeInterface $deadline): int
    {
        if ($deadline === null) {
            return 60;
        }

        $remaining = $deadline->getTimestamp() - now()->getTimestamp();
        if ($remaining <= 0) {
            throw new \RuntimeException('AI review deadline exceeded');
        }

        return max(1, min((int) config('reviewraven.ai_call_timeout', 300), $remaining));
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array{summary: string, findings: array<int, array<string, mixed>>, review: array<string, mixed>, tokens_in: int, tokens_out: int, model: mixed}
     */
    private function parseResult(string $text, array $response): array
    {
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $text = $m[0];
        }
        $data = json_decode($text, true);
        if (! is_array($data)) {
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
