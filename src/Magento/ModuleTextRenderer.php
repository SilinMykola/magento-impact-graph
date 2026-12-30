<?php
declare(strict_types=1);

namespace ImpactGraph\Magento;

use ImpactGraph\{Graph, Sections};

/** The module graph as text: starts, classes, needed modules. */
final class ModuleTextRenderer
{
    public function render(Graph $graph): string
    {
        $last = max(array_column($graph->nodes, 'level') ?: [0]);
        $from = [];
        foreach ($graph->edges as $edge) {
            $from[$edge['from']][] = $edge;
        }
        $sections = ['What starts it' => [], 'Classes' => []];
        foreach ($graph->nodes as $id => $node) {
            if (empty($from[$id]) && $node['level'] !== 0) {
                continue;
            }
            $lines = [($node['level'] === 0 ? "- {$node['context']}: {$node['label']}" : "- $id")
                . ($node['level'] === 0 && !in_array($node['kind'], ['event', 'route', 'xml', 'module'], true) ? " ($id)" : '')
                . ($node['entry'] ? ' [' . implode('; ', $node['entry']) . ']' : '')];
            foreach ($from[$id] ?? [] as $edge) {
                $to = $graph->nodes[$edge['to']];
                $lines[] = "  - {$edge['relation']} " . ($to['level'] === $last ? $to['label'] : $edge['to'])
                    . ($edge['note'] ? " [{$edge['note']}]" : '') . ($edge['file'] ? " ({$edge['file']}:{$edge['line']})" : '');
            }
            $sections[$node['level'] === 0 ? 'What starts it' : 'Classes'][] = implode("\n", $lines);
        }
        $sections += Sections::of($graph);
        $sections['Classes without found links'] = array_map(static fn($c) => "- $c", $graph->skipped);
        $sections['Notes'] = array_map(static fn($w) => "- $w", $graph->warnings);
        $out = "# $graph->title\n";
        foreach (array_filter($sections) as $title => $lines) {
            $out .= "\n## $title\n" . implode("\n", $lines) . "\n";
        }
        return $out;
    }
}
