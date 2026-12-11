<?php

namespace App\Services\Reviews;

use App\Models\ReviewComment;
use Illuminate\Support\Str;

class ReviewMarkdownRenderer
{
    private const SECTIONS = [
        'outside' => ['title' => '⚪ Outside diff', 'icon' => '⚪'],
        'duplicate' => ['title' => '🔁 Duplicate', 'icon' => '🔁'],
        'minor' => ['title' => '🟡 Minor', 'icon' => '🟡'],
        'nitpick' => ['title' => '🟣 Nitpick', 'icon' => '🟣'],
    ];

    /**
     * @param  array<int, array<string, mixed>>  $findings
     * @param  array{previous: int, new: array<int, string>, persistent: array<int, string>, resolved: array<int, string>}|null  $changeSet
     * @param  array<string, mixed>  $guide
     */
    public function composeBody(int $version, string $sha, string $summary, array $findings, ?array $changeSet = null, array $guide = []): string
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
    public function renderGuide(array $guide): string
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
     * @param  array<int, array<string, mixed>>  $findings
     */
    public function renderGlobalPrompt(array $findings): string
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

    // helpers
    /**
     * @param  array<string, mixed>  $finding
     */
    public function findingKey(array $finding): string
    {
        return ((string) ($finding['path'] ?? '')).':'.((int) ($finding['line'] ?? 0));
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    public function findingCause(array $finding): string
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
    public function findingTitle(array $finding): string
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
     * @param  array<string, mixed>  $finding
     */
    public function findingDetail(array $finding): string
    {
        $body = trim((string) ($finding['body'] ?? ''));

        return $body !== '' ? $body : 'Sin detalle adicional.';
    }

    public function commentKey(ReviewComment $comment): string
    {
        return $comment->path.':'.((int) $comment->line);
    }

    public function hashBody(string $body): string
    {
        return hash('sha256', $body);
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

    private function cell(string $value): string
    {
        $value = trim((string) preg_replace('/\s+/', ' ', $value));

        return Str::limit(str_replace('|', '\|', $value), 180);
    }

    private function oneLine(string $text): string
    {
        return Str::limit(trim((string) preg_replace('/\s+/', ' ', $text)), 240);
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
}
