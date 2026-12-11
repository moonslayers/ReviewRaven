<?php

namespace App\Services;

use App\Models\PullRequest;
use App\Models\ReviewComment;
use App\Models\ReviewRun;
use App\Services\AI\ReviewRavenPrompt;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class ReviewPublisher
{
    private const API = 'https://api.github.com';

    /**
     * GitHub rejects review bodies above 65,536 characters; keep a safety margin.
     */
    private const MAX_BODY_LENGTH = 60000;

    /**
     * Set once GitHub accepted the review, so callers never retry publication
     * with another provider after a later (DB) failure.
     */
    public bool $published = false;

    private const SECTIONS = [
        'outside' => ['title' => '⚪ Outside diff', 'icon' => '⚪'],
        'duplicate' => ['title' => '🔁 Duplicate', 'icon' => '🔁'],
        'minor' => ['title' => '🟡 Minor', 'icon' => '🟡'],
        'nitpick' => ['title' => '🟣 Nitpick', 'icon' => '🟣'],
    ];

    /**
     * Backwards-compatible entry point. First publication creates the review.
     *
     * @param  array<int, array<string, mixed>>  $findings
     * @return array<string, mixed>
     */
    public function publish(PullRequest $pullRequest, string $token, string $summary, array $findings, string $event, int $maxInline): array
    {
        return $this->publishInitial($pullRequest, $token, $summary, $findings, $event, $maxInline);
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     * @param  array<string, mixed>  $guide
     * @return array<string, mixed>
     */
    public function publishInitial(PullRequest $pullRequest, string $token, string $summary, array $findings, string $event, int $maxInline, ?ReviewRun $run = null, ?int $version = null, array $guide = []): array
    {
        [$owner, $repo] = explode('/', $pullRequest->repository->full_name, 2);

        $this->published = false;
        $findings = $this->prepareFindings($findings);
        $version = $this->reserveVersion($pullRequest, false);

        [$body, $findings] = $this->fitBody(
            $findings,
            fn (array $subset): array => [
                $this->composeBody($version, (string) $pullRequest->head_sha, $summary, $subset, null, $guide),
                null,
            ],
        );

        $review = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->timeout(30)
            ->retry(2, 200, throw: false)
            ->post(self::API."/repos/{$owner}/{$repo}/pulls/{$pullRequest->number}/reviews", [
                'body' => $body,
                'event' => $event,
                'comments' => [],
            ])->throw()->json();

        $this->published = true;
        $this->persistReviewId($pullRequest, $review, $run);

        DB::transaction(function () use ($pullRequest, $findings, $run): void {
            foreach ($findings as $finding) {
                $this->createFindingComment($pullRequest, $finding, $run);
            }
        });

        return is_array($review) ? $review : [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     * @param  array<string, mixed>  $guide
     * @return array<string, mixed>
     */
    public function publishUpdate(PullRequest $pullRequest, string $token, string $summary, array $findings, string $event, int $maxInline, ?ReviewRun $run = null, ?int $version = null, array $guide = []): array
    {
        if (blank($pullRequest->github_review_id)) {
            return $this->publishInitial($pullRequest, $token, $summary, $findings, $event, $maxInline, $run, $version, $guide);
        }

        [$owner, $repo] = explode('/', $pullRequest->repository->full_name, 2);

        $this->published = false;
        $findings = $this->prepareFindings($findings);
        $version = $this->reserveVersion($pullRequest, true);

        $diff = [];
        [$body, $findings, $diff] = $this->fitBody(
            $findings,
            function (array $subset) use ($pullRequest, $version, $summary, $guide): array {
                $diff = $this->diffAgainstActive($pullRequest, $subset);

                return [
                    $this->composeBody($version, (string) $pullRequest->head_sha, $summary, $subset, [
                        'previous' => max(1, $version - 1),
                        'new' => array_map(fn (array $finding) => $this->findingKey($finding), $diff['new']),
                        'persistent' => array_map(fn (array $pair) => $this->findingKey($pair[1]), $diff['matched']),
                        'resolved' => $diff['resolved']->map(fn (ReviewComment $comment) => $this->commentKey($comment))->values()->all(),
                    ], $guide),
                    $diff,
                ];
            },
        );

        $review = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->timeout(30)
            ->retry(2, 200, throw: false)
            ->put(self::API."/repos/{$owner}/{$repo}/pulls/{$pullRequest->number}/reviews/{$pullRequest->github_review_id}", [
                'body' => $body,
            ])->throw()->json();

        $this->published = true;

        DB::transaction(function () use ($pullRequest, $diff, $run): void {
            $this->applyUpdate($pullRequest, $diff, $run);
        });

        return is_array($review) ? $review : [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     * @return array<int, array<string, mixed>>
     */
    private function sortFindings(array $findings): array
    {
        $severityRank = ['info' => 1, 'warning' => 2, 'error' => 3];
        usort($findings, fn (array $a, array $b) => ($severityRank[$b['severity'] ?? 'info'] ?? 1) <=> ($severityRank[$a['severity'] ?? 'info'] ?? 1));

        return $findings;
    }

    /**
     * Sort, deduplicate by root cause and path:line, then cap the list.
     *
     * @param  array<int, array<string, mixed>>  $findings
     * @return array<int, array<string, mixed>>
     */
    private function prepareFindings(array $findings): array
    {
        $seen = [];
        $unique = [];
        foreach ($this->sortFindings($findings) as $finding) {
            $cause = 'cause:'.$this->findingCause($finding);
            $key = 'key:'.$this->findingKey($finding);
            if (isset($seen[$cause]) || isset($seen[$key])) {
                continue;
            }
            $seen[$cause] = true;
            $seen[$key] = true;
            $unique[] = $finding;
        }

        return array_slice($unique, 0, ReviewRavenPrompt::MAX_FINDINGS);
    }

    /**
     * Reserve the next version atomically so concurrent or retried jobs can
     * never reuse or downgrade it. A failed publication leaves a gap.
     */
    private function reserveVersion(PullRequest $pullRequest, bool $isUpdate): int
    {
        return DB::transaction(function () use ($pullRequest, $isUpdate): int {
            $fresh = PullRequest::query()->whereKey($pullRequest->getKey())->lockForUpdate()->firstOrFail();
            $version = max($isUpdate ? 2 : 1, (int) $fresh->review_version + 1);
            $fresh->update(['review_version' => $version]);
            $pullRequest->setAttribute('review_version', $version);

            return $version;
        });
    }

    /**
     * Compose the body and drop the lowest-severity findings until it fits
     * GitHub's review body limit (or nothing is left).
     *
     * @param  array<int, array<string, mixed>>  $findings
     * @param  callable(array<int, array<string, mixed>>): array{0: string, 1: mixed}  $render
     * @return array{0: string, 1: array<int, array<string, mixed>>, 2: mixed}
     */
    private function fitBody(array $findings, callable $render): array
    {
        while (true) {
            [$body, $extra] = $render($findings);
            if (mb_strlen($body) <= self::MAX_BODY_LENGTH || $findings === []) {
                return [mb_substr($body, 0, self::MAX_BODY_LENGTH), $findings, $extra];
            }
            array_pop($findings);
        }
    }

    /**
     * @param  array<string, mixed>|null  $review
     */
    private function persistReviewId(PullRequest $pullRequest, ?array $review, ?ReviewRun $run): void
    {
        $reviewId = $review['id'] ?? null;
        if ($reviewId === null) {
            return;
        }

        $pullRequest->forceFill(['github_review_id' => (string) $reviewId])->save();
        $run?->update(['github_review_id' => $reviewId]);
    }

    /**
     * Match findings against the active comments by root cause first, then by
     * path:line and finally by body hash. Comments already resolved are never
     * reopened: a finding with the same cause is suppressed instead.
     *
     * @param  array<int, array<string, mixed>>  $findings
     * @return array{matched: array<int, array{0: ReviewComment, 1: array<string, mixed>}>, new: array<int, array<string, mixed>>, resolved: Collection<int, ReviewComment>, suppressed: array<int, array<string, mixed>>}
     */
    private function diffAgainstActive(PullRequest $pullRequest, array $findings): array
    {
        $active = ReviewComment::query()
            ->where('pull_request_id', $pullRequest->id)
            ->where('status', 'active')
            ->orderBy('id')
            ->get();

        $byCause = [];
        $byKey = [];
        $byBody = [];
        foreach ($active as $comment) {
            if (filled($comment->cause_hash)) {
                $byCause[(string) $comment->cause_hash][] = $comment;
            }
            $byKey[$this->commentKey($comment)][] = $comment;
            $byBody[(string) $comment->body_hash][] = $comment;
        }

        $resolvedCauses = ReviewComment::query()
            ->where('pull_request_id', $pullRequest->id)
            ->where('status', 'resolved')
            ->whereNotNull('cause_hash')
            ->pluck('cause_hash')
            ->flip();

        $claimed = [];
        $matched = [];
        $new = [];
        $suppressed = [];

        foreach ($findings as $finding) {
            $cause = $this->findingCause($finding);
            $comment = $this->takeIndexed($byCause, $cause, $claimed)
                ?? $this->takeIndexed($byKey, $this->findingKey($finding), $claimed)
                ?? $this->takeIndexed($byBody, $this->hashBody($this->findingDetail($finding)), $claimed);

            if ($comment instanceof ReviewComment) {
                $matched[] = [$comment, $finding];

                continue;
            }

            if ($resolvedCauses->has($cause)) {
                $suppressed[] = $finding;

                continue;
            }

            $new[] = $finding;
        }

        $resolved = $active->reject(fn (ReviewComment $comment): bool => isset($claimed[$comment->id]))->values();

        return ['matched' => $matched, 'new' => $new, 'resolved' => $resolved, 'suppressed' => $suppressed];
    }

    /**
     * @param  array<string, array<int, ReviewComment>>  $index
     * @param  array<int, bool>  $claimed
     */
    private function takeIndexed(array &$index, ?string $key, array &$claimed): ?ReviewComment
    {
        if ($key === null || $key === '' || empty($index[$key])) {
            return null;
        }

        $comment = array_shift($index[$key]);

        if (isset($claimed[$comment->id])) {
            return $this->takeIndexed($index, $key, $claimed);
        }

        $claimed[$comment->id] = true;

        return $comment;
    }

    /**
     * @param  array{matched: array<int, array{0: ReviewComment, 1: array<string, mixed>}>, new: array<int, array<string, mixed>>, resolved: Collection<int, ReviewComment>}  $diff
     */
    private function applyUpdate(PullRequest $pullRequest, array $diff, ?ReviewRun $run): void
    {
        foreach ($diff['matched'] as [$comment, $finding]) {
            $comment->update([
                'review_run_id' => $run?->id,
                'path' => (string) ($finding['path'] ?? $comment->path),
                'line' => (int) ($finding['line'] ?? $comment->line),
                'body_hash' => $this->hashBody($this->findingDetail($finding)),
                'cause_hash' => $this->findingCause($finding),
                'title' => $this->findingTitle($finding),
                'commit_sha' => (string) $pullRequest->head_sha,
            ]);
        }

        foreach ($diff['new'] as $finding) {
            $this->createFindingComment($pullRequest, $finding, $run);
        }

        foreach ($diff['resolved'] as $comment) {
            $comment->update(['status' => 'resolved']);
        }
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    private function createFindingComment(PullRequest $pullRequest, array $finding, ?ReviewRun $run): ReviewComment
    {
        return ReviewComment::create([
            'pull_request_id' => $pullRequest->id,
            'review_run_id' => $run?->id,
            'github_comment_id' => null,
            'path' => (string) ($finding['path'] ?? ''),
            'line' => (int) ($finding['line'] ?? 0),
            'body_hash' => $this->hashBody($this->findingDetail($finding)),
            'cause_hash' => $this->findingCause($finding),
            'title' => $this->findingTitle($finding),
            'commit_sha' => (string) $pullRequest->head_sha,
            'status' => 'active',
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     * @param  array{previous: int, new: array<int, string>, persistent: array<int, string>, resolved: array<int, string>}|null  $changeSet
     * @param  array<string, mixed>  $guide
     */
    private function composeBody(int $version, string $sha, string $summary, array $findings, ?array $changeSet = null, array $guide = []): string
    {
        $lines = [];
        $lines[] = "## 🐦‍⬛ Review Raven · Versión v{$version}";
        $lines[] = '';
        $lines[] = '> `'.substr($sha, 0, 7).'` · '.now()->utc()->format('Y-m-d H:i').' UTC · Accionables '.count($findings);
        $lines[] = '';

        if (trim($summary) !== '') {
            $lines[] = trim($summary);
            $lines[] = '';
        }

        $lines[] = $this->renderGuide($guide);
        $lines[] = '';

        if ($changeSet !== null) {
            $lines[] = "### 🔁 Cambios desde v{$changeSet['previous']}";
            $lines[] = '';
            $lines[] = '- 🆕 Nuevos: '.$this->formatKeys($changeSet['new']);
            $lines[] = '- ♻️ Persistentes: '.$this->formatKeys($changeSet['persistent']);
            $lines[] = '- ✅ Resueltos: '.$this->formatKeys($changeSet['resolved']);
            $lines[] = '';
        }

        $focus = array_values(array_filter($findings, fn (array $finding): bool => $this->sectionFor($finding) === null));
        if ($focus !== []) {
            $lines[] = '#### 🎯 Recommended focus areas';
            $lines[] = '';
            $lines[] = $this->renderFocusAreas($focus);
            $lines[] = '';
        }

        foreach (self::SECTIONS as $type => $section) {
            $group = array_values(array_filter($findings, fn (array $finding): bool => $this->sectionFor($finding) === $type));
            if ($group === []) {
                continue;
            }

            $lines[] = '### '.$section['title'].' ('.count($group).')';
            $lines[] = '';
            foreach ($group as $finding) {
                $lines[] = $this->renderSectionFinding($finding, $section['icon']);
                $lines[] = '';
            }
        }

        $structured = $this->renderStructuredData($guide, $findings);
        if ($structured !== '') {
            $lines[] = $structured;
            $lines[] = '';
        }

        if ($findings !== []) {
            $lines[] = '---';
            $lines[] = '';
            $lines[] = $this->renderGlobalPrompt($findings);
        }

        return rtrim(implode("\n", $lines));
    }

    /**
     * @param  array<string, mixed>  $guide
     */
    private function renderGuide(array $guide): string
    {
        $rows = [];
        $rows[] = '| ⏱️ Estimated effort | '.$this->effortDots($guide['estimated_effort'] ?? null).' |';
        $rows[] = '| 🧪 Relevant tests | '.$this->yesNo($guide['relevant_tests'] ?? null).' |';
        $rows[] = '| 🔒 Security concerns | '.$this->securityCell($guide['security_concerns'] ?? null).' |';
        $rows[] = '| 🎯 Score | '.$this->scoreCell($guide['score'] ?? null).' |';

        if (trim((string) ($guide['ticket_compliance'] ?? '')) !== '') {
            $rows[] = '| 🎫 Ticket compliance | '.$this->cell((string) $guide['ticket_compliance']).' |';
        }
        if (trim((string) ($guide['possible_issues'] ?? '')) !== '') {
            $rows[] = '| 🧩 Possible issues | '.$this->cell((string) $guide['possible_issues']).' |';
        }

        $lines = ['### 🧭 PR Reviewer Guide', '| Campo | Valor |', '| --- | --- |', ...$rows];

        $keyIssues = $guide['key_issues_to_review'] ?? [];
        if (is_array($keyIssues) && $keyIssues !== []) {
            $lines[] = '';
            $lines[] = $this->renderKeyIssues($keyIssues);
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<int, mixed>  $issues
     */
    private function renderKeyIssues(array $issues): string
    {
        $lines = ['**🔑 Key issues to review**', ''];
        $count = 0;

        foreach ($issues as $issue) {
            if (is_array($issue)) {
                $path = (string) ($issue['path'] ?? $issue['relevant_file'] ?? '');
                $line = (int) ($issue['line'] ?? 0);
                $title = (string) ($issue['title'] ?? $issue['issue_header'] ?? '');
                $why = (string) ($issue['why'] ?? $issue['issue_content'] ?? '');
                $location = $path !== '' ? '`'.$path.($line > 0 ? ':'.$line : '').'` · ' : '';
                $lines[] = '- '.$location.$this->cell($title).($why !== '' ? ' - '.$this->oneLine($why) : '');
            } elseif (is_string($issue) && trim($issue) !== '') {
                $lines[] = '- '.$this->cell($issue);
            } else {
                continue;
            }

            if (++$count >= 5) {
                break;
            }
        }

        return implode("\n", $lines);
    }

    private function effortDots(mixed $effort): string
    {
        if (! is_numeric($effort)) {
            return '—';
        }

        $effort = max(1, min(5, (int) $effort));

        return str_repeat('🔵', $effort).str_repeat('⚪', 5 - $effort)." ({$effort}/5)";
    }

    private function yesNo(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '✅ Yes' : 'No';
        }

        $text = strtolower(trim((string) $value));
        $first = strtok($text, ' ') ?: $text;

        return in_array($first, ['yes', 'y', 'true', '1', 'si', 'sí'], true) ? '✅ Yes' : 'No';
    }

    private function securityCell(mixed $value): string
    {
        $text = trim((string) $value);
        if ($text === '' || in_array(strtolower($text), ['no', 'none', 'nil', 'false'], true)) {
            return '✅ No';
        }

        return '⚠️ '.$this->cell($text);
    }

    private function scoreCell(mixed $score): string
    {
        if (! is_numeric($score)) {
            return '—';
        }

        return max(0, min(100, (int) $score)).'/100';
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     */
    private function renderFocusAreas(array $findings): string
    {
        $byPath = [];
        foreach ($findings as $finding) {
            $byPath[(string) ($finding['path'] ?? 'sin archivo')][] = $finding;
        }

        $blocks = [];
        foreach ($byPath as $path => $items) {
            $severity = $this->normalizeSeverity($items[0]['severity'] ?? 'info');

            $block = "<details>\n";
            $block .= '<summary>📁 '.$path.' · '.$this->severityIcon($severity).' '.strtoupper($severity).' · '.count($items)."</summary>\n\n";
            foreach ($items as $finding) {
                $block .= $this->renderFinding($finding)."\n\n";
            }
            $blocks[] = rtrim($block)."\n</details>";
        }

        return implode("\n\n", $blocks);
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    private function renderFinding(array $finding): string
    {
        $severity = $this->normalizeSeverity($finding['severity'] ?? 'info');
        $path = (string) ($finding['path'] ?? '');
        $line = (int) ($finding['line'] ?? 0);

        $block = '`'.$path.':'.$line.': '.$this->severityIcon($severity).' '.$this->typeLabel($finding).' | '.$severity.'`'."\n";
        $block .= '**'.$this->findingTitle($finding).'**'."\n";
        $block .= $this->findingDescription($finding);

        $fix = $this->renderProposedFix($finding);
        if ($fix !== '') {
            $block .= "\n\n".$fix;
        }

        return $block;
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    private function renderSectionFinding(array $finding, string $icon): string
    {
        $path = (string) ($finding['path'] ?? '');
        $line = (int) ($finding['line'] ?? 0);

        $block = "<details>\n";
        $block .= '<summary>'.$icon.' '.strtoupper($this->typeLabel($finding)).' · '.$path.':'.$line.' · '.$this->findingTitle($finding)."</summary>\n\n";
        $block .= $this->findingDescription($finding);

        $fix = $this->renderProposedFix($finding);
        if ($fix !== '') {
            $block .= "\n\n".$fix;
        }

        return $block."\n</details>";
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    private function renderProposedFix(array $finding): string
    {
        if (empty($finding['suggestion'])) {
            return '';
        }

        return "<details>\n<summary>🛠️ Proposed fix</summary>\n\n```suggestion\n".rtrim((string) $finding['suggestion'])."\n```\n</details>";
    }

    /**
     * @param  array<string, mixed>  $guide
     * @param  array<int, array<string, mixed>>  $findings
     */
    private function renderStructuredData(array $guide, array $findings): string
    {
        if ($guide === []) {
            return '';
        }

        $data = array_filter([
            'score' => $guide['score'] ?? null,
            'estimated_effort' => $guide['estimated_effort'] ?? null,
            'relevant_tests' => $guide['relevant_tests'] ?? null,
            'security_concerns' => $guide['security_concerns'] ?? null,
            'possible_issues' => $guide['possible_issues'] ?? null,
            'ticket_compliance' => $guide['ticket_compliance'] ?? null,
        ], fn (mixed $value): bool => $value !== null && $value !== '');

        $keyIssues = is_array($guide['key_issues_to_review'] ?? null) ? $guide['key_issues_to_review'] : [];

        $lines = [];
        foreach ($data as $key => $value) {
            $lines[] = $key.': '.$this->yamlValue($value);
        }
        if ($keyIssues !== []) {
            $lines[] = 'key_issues_to_review:';
            foreach ($keyIssues as $issue) {
                if (is_array($issue)) {
                    $lines[] = '  - path: '.$this->yamlValue($issue['path'] ?? $issue['relevant_file'] ?? '');
                    $lines[] = '    line: '.(int) ($issue['line'] ?? 0);
                    $lines[] = '    title: '.$this->yamlValue($issue['title'] ?? $issue['issue_header'] ?? '');
                } elseif (is_string($issue) && trim($issue) !== '') {
                    $lines[] = '  - '.$this->yamlValue($issue);
                }
            }
        }
        $lines[] = 'findings: '.count($findings);

        return "<details>\n<summary>🗂️ Datos estructurados</summary>\n\n```yaml\n".implode("\n", $lines)."\n```\n</details>";
    }

    private function yamlValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return (string) json_encode((string) $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     */
    private function renderGlobalPrompt(array $findings): string
    {
        $lines = [];
        $lines[] = '### 🤖 Prompt global';
        $lines[] = '';
        $lines[] = 'Copia el bloque siguiente en tu agente para corregir todos los puntos pendientes de una vez.';
        $lines[] = '';
        $lines[] = '```prompt';
        $lines[] = 'Corrige todos los hallazgos pendientes de esta review.';
        $lines[] = '';
        $lines[] = 'Instrucciones: corrige cada punto en orden, aplica la sugerencia cuando exista, conserva el estilo del proyecto y no modifiques código no relacionado.';
        $lines[] = '';
        $lines[] = 'Puntos a corregir:';

        $files = [];
        $items = [];
        foreach (array_values($findings) as $index => $finding) {
            $severity = $this->normalizeSeverity($finding['severity'] ?? 'info');
            $path = (string) ($finding['path'] ?? '');
            $line = (int) ($finding['line'] ?? 0);
            $files[$path] = true;

            $items[] = ($index + 1).'. '.$path.':'.$line.' ('.$severity.'): '.$this->findingTitle($finding);

            if (trim((string) ($finding['body'] ?? '')) !== '') {
                $items[] = '   Contexto: '.$this->oneLine((string) $finding['body']);
            }
            if (! empty($finding['suggestion'])) {
                $items[] = '   Sugerencia: '.$this->oneLine((string) $finding['suggestion']);
            }
        }

        array_push($lines, ...$items);

        $lines[] = '';
        $lines[] = 'Archivos implicados: '.implode(', ', array_keys($files));
        $lines[] = 'Al terminar, verifica cada corrección y resume los cambios.';
        $lines[] = '```';

        return implode("\n", $lines);
    }

    /**
     * @param  array<int, string>  $keys
     */
    private function formatKeys(array $keys): string
    {
        if ($keys === []) {
            return 'ninguno';
        }

        return implode(', ', array_map(fn (string $key) => "`{$key}`", $keys));
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    private function sectionFor(array $finding): ?string
    {
        $type = strtolower((string) ($finding['type'] ?? ''));

        return array_key_exists($type, self::SECTIONS) ? $type : null;
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    private function typeLabel(array $finding): string
    {
        $type = strtolower((string) ($finding['type'] ?? ''));

        return in_array($type, ['bug', 'security', 'performance', 'style', 'minor', 'nitpick', 'outside', 'duplicate'], true) ? $type : 'issue';
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    private function findingDescription(array $finding): string
    {
        $body = trim((string) ($finding['body'] ?? ''));
        if ($body === '') {
            return 'Sin detalle adicional.';
        }

        $lines = preg_split('/\R/', $body) ?: [];
        array_shift($lines);
        $description = trim(implode("\n", $lines));

        return $description !== '' ? $description : 'Sin detalle adicional.';
    }

    private function cell(string $value): string
    {
        $value = trim((string) preg_replace('/\s+/', ' ', $value));

        return Str::limit(str_replace('|', '\|', $value), 180);
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    private function findingKey(array $finding): string
    {
        return ((string) ($finding['path'] ?? '')).':'.((int) ($finding['line'] ?? 0));
    }

    private function commentKey(ReviewComment $comment): string
    {
        return $comment->path.':'.((int) $comment->line);
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    private function findingTitle(array $finding): string
    {
        $body = trim((string) ($finding['body'] ?? ''));
        $firstLine = trim((string) strtok($body, "\n"));
        $title = trim((string) preg_replace('/[`*_#>\[\]]+/', '', $firstLine));

        if ($title === '') {
            return 'Hallazgo';
        }

        return Str::limit($title, 80);
    }

    /**
     * Stable identity of a finding: type plus normalized title, never the
     * path or line, so a moved or reindented finding keeps its cause.
     *
     * @param  array<string, mixed>  $finding
     */
    private function findingCause(array $finding): string
    {
        $type = $this->typeLabel($finding);
        $title = mb_strtolower($this->findingTitle($finding));
        $title = (string) preg_replace('/[\p{P}\p{S}]+/u', ' ', $title);
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));

        return hash('sha256', $type.'|'.$title);
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    private function findingDetail(array $finding): string
    {
        $body = trim((string) ($finding['body'] ?? ''));

        return $body !== '' ? $body : 'Sin detalle adicional.';
    }

    private function oneLine(string $text): string
    {
        return Str::limit(trim((string) preg_replace('/\s+/', ' ', $text)), 240);
    }

    private function normalizeSeverity(mixed $severity): string
    {
        $severity = is_string($severity) ? strtolower($severity) : 'info';

        return in_array($severity, ['info', 'warning', 'error'], true) ? $severity : 'info';
    }

    private function severityIcon(string $severity): string
    {
        return match ($severity) {
            'error' => '🔴',
            'warning' => '🟠',
            default => '🔵',
        };
    }

    private function hashBody(string $body): string
    {
        return hash('sha256', $body);
    }
}
