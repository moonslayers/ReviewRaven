<?php

namespace App\Services\AI;

final class ReviewContext
{
    /**
     * @param  array<int, array{cause_hash: string|null, title: string|null, path: string, line: int, status: string}>  $previousFindings
     */
    public function __construct(
        public readonly string $fullDiff,
        public readonly string $incrementalDiff,
        public readonly array $previousFindings,
        public readonly string $baseRef,
        public readonly string $headSha,
        public readonly bool $hasIncremental,
    ) {}

    /**
     * Render the context blocks the model receives next to the PR number.
     */
    public function toPrompt(string $prNumber): string
    {
        $lines = ["PR #{$prNumber}", ''];

        $lines[] = "## FULL DIFF (base {$this->baseRef} ... head {$this->headSha})";
        $lines[] = 'This is the complete change set of the pull request. Use it to validate every finding.';
        $lines[] = '```diff';
        $lines[] = $this->fullDiff !== '' ? $this->fullDiff : '(empty diff)';
        $lines[] = '```';
        $lines[] = '';

        $lines[] = '## INCREMENTAL DIFF (since the last reviewed commit)';
        if ($this->hasIncremental) {
            $lines[] = 'Only what changed since the previous Review Raven run. Line moves and reindentation appear here.';
            $lines[] = '```diff';
            $lines[] = $this->incrementalDiff !== '' ? $this->incrementalDiff : '(empty diff)';
            $lines[] = '```';
        } else {
            $lines[] = 'No incremental range is available (first review or the previous commit is unknown).';
        }
        $lines[] = '';

        $lines[] = '## PREVIOUS FINDINGS (already reported, do not duplicate)';
        if ($this->previousFindings === []) {
            $lines[] = 'None.';
        } else {
            foreach ($this->previousFindings as $finding) {
                $cause = $finding['cause_hash'] !== null ? substr($finding['cause_hash'], 0, 12) : 'legacy';
                $title = $finding['title'] ?? '(untitled)';
                $lines[] = "- [{$cause}] {$title} · {$finding['path']}:{$finding['line']} ({$finding['status']})";
            }
        }

        return implode("\n", $lines);
    }
}
