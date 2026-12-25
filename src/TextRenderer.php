<?php
declare(strict_types=1);

namespace ImpactGraph;

/** A short report for a terminal or a language model. */
final class TextRenderer
{
    private const UNRESOLVED_SHOWN = 10;

    public function render(Graph $graph): string
    {
        $out = ["# $graph->title", ''];
        $roots = array_filter($graph->nodes, static fn($n) => $n['level'] === 0);
        if (!$roots) {
            $out[] = 'No changed methods or XML declarations were found.';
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
            if (empty($children[$id])) {
                $out[] = '- nothing found that depends on it';
            }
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
        foreach (['Changed files without symbols' => $graph->skipped, 'Notes' => $graph->warnings] as $title => $lines) {
            if ($lines) {
                array_push($out, "## $title", ...array_map(static fn($l) => "- $l", $lines));
                $out[] = '';
            }
        }
        return implode("\n", $out);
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
