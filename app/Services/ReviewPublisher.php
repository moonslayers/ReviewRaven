<?php

namespace App\Services;

use App\Models\PullRequest;
use App\Services\GitHub\GitHubFileService;
use Illuminate\Support\Facades\Http;

class ReviewPublisher
{
    public function anchorableLines(string $diff): array
    {
        $lines = [];
        $file = null;
        $newLine = 0;
        foreach (preg_split('/\r\n|\r|\n/', $diff) as $raw) {
            if (preg_match('#^diff --git a/(.+) b/(.+)$#', $raw, $m)) {
                $file = $m[2];
                $newLine = 0;

                continue;
            }
            if (preg_match('/^@@ -\d+(?:,\d+)? \+(\d+)(?:,\d+)? @@/', $raw, $m)) {
                $newLine = (int) $m[1] - 1;

                continue;
            }
            if (str_starts_with($raw, '+++') || str_starts_with($raw, '---')) {
                continue;
            }
            if (str_starts_with($raw, '+')) {
                $newLine++;
                if ($file) {
                    $lines[$file][] = $newLine;
                }
            } elseif (str_starts_with($raw, '-')) {
                // removed line does not advance new file line
            } else {
                if ($file && $raw !== '') {
                    $newLine++;
                    $lines[$file][] = $newLine;
                }
            }
        }

        return $lines;
    }

    public function publish(PullRequest $pullRequest, string $token, string $summary, array $findings, string $event, int $maxInline): array
    {
        [$owner, $repo] = explode('/', $pullRequest->repository->full_name, 2);
        $diff = (new GitHubFileService($token))->getPullRequestDiff($owner, $repo, $pullRequest->number);
        $anchorable = $this->anchorableLines($diff);

        $severityRank = ['info' => 1, 'warning' => 2, 'error' => 3];
        // sort findings by severity desc for prioritization
        $sorted = $findings;
        usort($sorted, fn ($a, $b) => ($severityRank[$b['severity'] ?? 'info'] ?? 1) <=> ($severityRank[$a['severity'] ?? 'info'] ?? 1));

        $inline = [];
        $bodyFindings = [];
        $totalInline = 0;

        foreach ($sorted as $finding) {
            $path = $finding['path'] ?? '';
            $line = (int) ($finding['line'] ?? 0);
            $severity = $finding['severity'] ?? 'info';
            $canAnchor = isset($anchorable[$path]) && in_array($line, $anchorable[$path], true);
            if ($canAnchor && $totalInline < $maxInline) {
                $inline[] = [
                    'path' => $path,
                    'line' => $line,
                    'body' => $this->formatFinding($finding),
                ];
                $totalInline++;
            } else {
                $bodyFindings[] = $finding;
            }
        }

        $body = $summary;
        if ($bodyFindings !== []) {
            $body .= "\n\n### Additional findings\n";
            foreach ($bodyFindings as $finding) {
                $body .= "\n- `{$finding['path']}`: {$finding['body']}";
                if (! empty($finding['suggestion'])) {
                    $body .= " Suggestion: {$finding['suggestion']}";
                }
            }
        }

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->timeout(30)
            ->retry(2, 200, throw: false)
            ->post("https://api.github.com/repos/{$owner}/{$repo}/pulls/{$pullRequest->number}/reviews", [
                'body' => $body,
                'event' => $event,
                'comments' => $inline,
            ]);
        $response->throw();

        return $response->json();
    }

    private function formatFinding(array $finding): string
    {
        $body = $finding['body'] ?? '';
        if (! empty($finding['suggestion'])) {
            $body .= "\n\nSuggestion:\n```suggestion\n{$finding['suggestion']}\n```";
        }

        return $body;
    }
}
