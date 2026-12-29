<?php
declare(strict_types=1);

namespace ImpactGraph;

/** A short report for a terminal or a language model. */
final class TextRenderer
{
    public const NO_CHANGES = 'No changed methods, templates or XML declarations were found.';
    private const UNRESOLVED_SHOWN = 10;

    public function render(Graph $graph): string
    {
        $out = ["# $graph->title", ''];
        $roots = array_filter($graph->nodes, static fn($n) => $n['level'] === 0);
        if (!$roots) {
            $out[] = self::NO_CHANGES;
        }
        if ($checklist = $this->checklist($graph)) {
            array_push($out, ...[...$checklist, '']);
        }
        $children = [];
        foreach ($graph->edges as $edge) {
            $children[$edge['from']][] = $edge;
        }
        $printed = [];
        foreach ($roots as $id => $node) {
            $out[] = '## ' . ucfirst($node['change'] ?? 'changed') . ": $id" . $this->place($node);
            if ($node['entry']) {
                $out[] = 'Entry point: ' . implode(', ', $node['entry']);
            }
            $this->branch($graph, $children, $id, 0, $printed, $out);
            if (empty($children[$id]) && $node['kind'] !== 'template') {
                $out[] = '- nothing found that depends on it';
            }
            $out[] = '';
        }
        foreach (Sections::of($graph) as $title => $lines) {
            array_push($out, "## $title", ...$lines);
            $out[] = '';
        }
        if ($graph->unresolved) {
            $out[] = '## Not certain: calls with the same method name on a receiver of unknown type';
            foreach ($graph->unresolved as $id => $places) {
                $more = count($places) - self::UNRESOLVED_SHOWN;
                $out[] = "- $id: " . implode(', ', array_slice($places, 0, self::UNRESOLVED_SHOWN)) . ($more > 0 ? " and $more more" : '');
            }
            $out[] = '';
        }
        foreach (['Changed files that are not followed' => $graph->skipped, 'Notes' => $graph->warnings] as $title => $lines) {
            if ($lines) {
                array_push($out, "## $title", ...array_map(static fn($l) => "- $l", $lines));
                $out[] = '';
            }
        }
        return implode("\n", $out);
    }

    /** @return list<string> "- " starts an item, two spaces continue it, other lines are titles */
    public function checklist(Graph $graph): array
    {
        $check = array_filter($graph->check ?? []);
        if (!$check) {
            return [];
        }
        $out = ['## What to check'];
        if ($entryPoints = $check['entryPoints'] ?? []) {
            array_push($out, 'Ways into the affected code:', ...array_map(static fn($e) => "- {$e['label']} ({$e['node']})", $entryPoints));
        }
        if ($commands = $check['commands'] ?? []) {
            array_push($out, 'Tests that reach it, to run from the root of the project:',
                ...array_map(static fn($c) => "- {$c['kind']}: " . ($c['command'] ?? $c['file']), $commands));
        }
        if ($untested = $check['untested'] ?? []) {
            array_push($out, 'No test was found that reaches:', ...array_map(static fn($id) => "- $id", $untested));
        }
        if ($e2e = $check['e2e'] ?? null) {
            array_push($out, '', ...$this->endToEnd($e2e));
        }
        return $out;
    }

    /** @return list<string> */
    private function endToEnd(array $e2e): array
    {
        $out = ['## E2E tests, from the MageLens run of ' . substr($e2e['startedAt'], 0, 10)];
        foreach ([[true, 'Ran the changed code:'], [false, 'Ran code that uses it, less exact:']] as [$exact, $title]) {
            if ($tests = array_filter($e2e['tests'], static fn($t) => $t['exact'] === $exact)) {
                $out[] = $title;
                foreach ($tests as $test) {
                    $out[] = "- {$test['runner']}" . ($test['project'] === null ? '' : " ({$test['project']})") . ": {$test['spec']}: {$test['title']}";
                    $out[] = '  ran ' . implode(', ', $test['methods']);
                }
            }
        }
        if (!$e2e['tests']) {
            $out[] = 'No E2E test of that run was found for this code.';
        }
        foreach (array_unique(array_column($e2e['without'], 'reason')) as $reason) {
            $without = array_filter($e2e['without'], static fn($w) => $w['reason'] === $reason);
            array_push($out, "$reason:", ...array_map(static fn($w) => "- {$w['method']}", array_values($without)));
        }
        if ($e2e['changedAfterRun']) {
            array_push($out, 'Changed after the run, so the tests above may be wrong for:', ...array_map(static fn($f) => "- $f", $e2e['changedAfterRun']));
        }
        $out[] = "The report shows that the code ran, not that a test checked the result. Its line numbers were compared with {$e2e['comparedWith']}.";
        return $out;
    }

    private function branch(Graph $graph, array $children, string $id, int $indent, array &$printed, array &$out): void
    {
        if (isset($printed[$id])) {
            return;
        }
        $printed[$id] = true;
        foreach ($children[$id] ?? [] as $edge) {
            $node = $graph->nodes[$edge['to']];
            $details = array_filter([$edge['note'], $edge['via'] ? "through {$edge['via']}" : null,
                $edge['certain'] ? null : 'POSSIBLE', $node['kind'] === 'test' ? 'test' : null, ...$node['entry']]);
            $seen = isset($printed[$edge['to']]) && !empty($children[$edge['to']]);
            $out[] = str_repeat('  ', $indent) . "- {$edge['relation']} {$edge['to']}" . $this->place($edge)
                . ($details ? ' [' . implode('; ', $details) . ']' : '') . ($seen ? ' (see above)' : '');
            $this->branch($graph, $children, $edge['to'], $indent + 1, $printed, $out);
        }
    }

    private function place(array $item): string
    {
        return $item['file'] ? " ({$item['file']}:{$item['line']})" : '';
    }
}
