<?php

namespace App\Services\AI;

use App\Models\AiProvider;
use App\Services\AI\Concerns\ChatsWithAi;

class ContextCompactor
{
    use ChatsWithAi;

    /**
     * Produce a compact progress summary (no raw code) for a review conversation.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return string JSON-ish summary: status, paths_touched, decisions, blockers
     */
    public function summarize(AiProvider $provider, array $messages, ?\DateTimeInterface $deadline = null): string
    {
        $compactionMessages = [
            ['role' => 'system', 'content' => 'You are a compaction assistant. Summarize the review progress so far. Respond ONLY with a JSON object with keys: status, paths_touched (array of file paths), decisions (array of strings), blockers (array of strings). No raw code, no diffs.'],
            ['role' => 'user', 'content' => "Summarize the following conversation progress into the required JSON:\n".$this->transcript($messages)],
        ];

        $response = $this->chat($provider, $compactionMessages, [], $deadline);

        $type = $provider->type instanceof \BackedEnum ? $provider->type->value : (string) $provider->type;
        if ($type === 'anthropic_compatible') {
            $content = is_array($response['content'] ?? null) ? $response['content'] : [];
            $text = collect($content)->firstWhere('type', 'text')['text'] ?? '';
        } else {
            $text = $response['choices'][0]['message']['content'] ?? '';
        }

        if (preg_match('/\{.*\}/s', (string) $text, $m)) {
            $text = $m[0];
        }

        return (string) $text;
    }

    /**
     * Render a size-bounded transcript for the compaction call. Raw diffs are
     * replaced by the list of touched paths so the summary prompt can never
     * overflow the same context it is meant to relieve.
     *
     * @param  array<int, array<string, mixed>>  $messages
     */
    private function transcript(array $messages): string
    {
        $budget = (int) config('reviewraven.context_compaction_input_chars', 20000);
        $perMessage = (int) config('reviewraven.context_compaction_message_chars', 2000);
        $parts = [];
        $used = 0;

        foreach ($messages as $message) {
            $role = (string) ($message['role'] ?? 'unknown');
            if ($role === 'system') {
                continue;
            }

            $text = $this->messageText($message);
            if (trim($text) === '') {
                continue;
            }

            if (preg_match_all('/^diff --git a\/(\S+)/m', $text, $matches)) {
                $files = array_slice(array_values(array_unique($matches[1])), 0, 50);
                $text = 'DIFF OMITTED (raw diff not summarized). Files: '.implode(', ', $files);
            }

            if (mb_strlen($text) > $perMessage) {
                $text = mb_substr($text, 0, $perMessage).'…';
            }

            $entry = "\n[{$role}] {$text}";
            $length = mb_strlen($entry);

            if ($budget > 0 && $used + $length > $budget) {
                $remaining = $budget - $used;
                if ($remaining > 0) {
                    $parts[] = mb_substr($entry, 0, $remaining);
                }
                $parts[] = "\n… (transcript truncated)";

                break;
            }

            $parts[] = $entry;
            $used += $length;
        }

        return implode('', $parts);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function messageText(array $message): string
    {
        $content = $message['content'] ?? '';

        if (is_string($content)) {
            return $content;
        }

        if (! is_array($content)) {
            return $this->stringify($content);
        }

        $pieces = [];
        foreach ($content as $block) {
            if (is_string($block)) {
                $pieces[] = $block;

                continue;
            }
            if (! is_array($block)) {
                $pieces[] = $this->stringify($block);

                continue;
            }

            $type = (string) ($block['type'] ?? '');
            $pieces[] = match ($type) {
                'text' => (string) ($block['text'] ?? ''),
                'tool_result' => 'tool_result: '.$this->stringify($block['content'] ?? ''),
                'tool_use' => 'tool_use '.($block['name'] ?? '').': '.$this->stringify($block['input'] ?? []),
                default => $this->stringify($block),
            };
        }

        return implode("\n", $pieces);
    }

    private function stringify(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_array($value)) {
            if (($value['type'] ?? null) === 'text') {
                return (string) ($value['text'] ?? '');
            }

            $pieces = [];
            foreach ($value as $item) {
                $pieces[] = $this->stringify($item);
            }

            return implode("\n", $pieces);
        }

        return (string) json_encode($value);
    }
}
