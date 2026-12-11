<?php

namespace App\Services\AI;

use App\Models\AgentSetting;
use App\Models\AiProvider;
use App\Models\PullRequest;
use App\Services\GitHub\GitHubFileService;
use Illuminate\Support\Facades\Http;

class AiAskService
{
    public function ask(
        PullRequest $pullRequest,
        AgentSetting $settings,
        AiProvider $provider,
        GitHubFileService $github,
        string $question,
        string $commentThread = '',
    ): string {
        $repository = $pullRequest->repository;
        [$owner, $repo] = explode('/', $repository->full_name, 2);
        $context = app(AiReviewService::class)->buildContext($pullRequest, $github);

        $system = 'You are ReviewRaven, an assistant answering questions about a pull request. '
            .'Use the provided diff context and read_file tool to inspect code. '
            .'Answer concisely and accurately. Do not produce JSON; reply in plain markdown.';

        $user = $context->toPrompt((string) $pullRequest->number)."\n\n";
        if ($commentThread !== '') {
            if (mb_strlen($commentThread) > 8000) {
                $commentThread = mb_substr($commentThread, -8000);
            }
            $user .= "## PR COMMENT THREAD\n".$commentThread."\n\n";
        }
        $user .= "## QUESTION\n".$question;

        $messages = [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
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
                    return (string) (collect($content)->firstWhere('type', 'text')['text'] ?? '');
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
                    return (string) ($choice['content'] ?? '');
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

        throw new \RuntimeException('LLM did not return final answer');
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<string, mixed>  $tools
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

    private function timeoutFor(?\DateTimeInterface $deadline): int
    {
        if ($deadline === null) {
            return 60;
        }
        $remaining = $deadline->getTimestamp() - now()->getTimestamp();
        if ($remaining <= 0) {
            throw new \RuntimeException('AI ask deadline exceeded');
        }

        return max(1, min((int) config('reviewraven.ai_call_timeout', 300), $remaining));
    }
}
