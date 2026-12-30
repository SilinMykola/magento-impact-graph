<?php
declare(strict_types=1);

namespace ImpactGraph\Magento;

use ImpactGraph\{Graph, Sections};

/** The map of a project as text. Core modules are only counted: their links would fill thousands of lines. */
final class ProjectTextRenderer
{
    private const MOST_USED = 15;

    public function render(Graph $graph): string
    {
        $own = array_filter($graph->nodes, static fn($n) => $n['kind'] === 'module');
        $from = $users = $undeclared = [];
        foreach ($graph->edges as $edge) {
            $from[$edge['from']][] = $edge;
            $users[$edge['to']][$edge['from']] = true;
            if ($edge['undeclared']) {
                $undeclared[$edge['from']][] = $edge['to'];
            }
        }
        $out = ["# $graph->title", '', count($graph->nodes) . ' enabled modules, ' . count($own) . ' of them not from Magento.', ''];
        if ($own) {
            $out[] = '## Modules that are not from Magento';
            foreach ($own as $id => $node) {
                $out[] = "- $id [{$node['entry'][0]}; used by " . count($users[$id] ?? []) . ' modules]';
                foreach ($from[$id] ?? [] as $edge) {
                    $out[] = "  - {$edge['relation']} {$edge['to']}: {$edge['note']}";
                }
            }
            $out[] = '';
        }
        uasort($users, static fn($a, $b) => count($b) <=> count($a));
        $out[] = '## Modules that most others depend on';
        foreach (array_slice($users, 0, self::MOST_USED) as $id => $list) {
            $out[] = "- $id: " . count($list);
        }
        $out[] = '';
        if ($own) {
            // In a real project the preferences between core modules are not news.
            $graph = clone $graph;
            $graph->conflicts = array_filter($graph->conflicts, static fn($c) => array_filter([$c['winner'], ...$c['others']],
                static fn($p) => isset($own[$p['module']])) !== []);
        }
        $sections = Sections::of($graph);
        foreach ($undeclared as $module => $list) {
            if (isset($own[$module])) {
                $sections['Used in code, but not named in composer.json'][] = "- $module: " . implode(', ', $list);
            }
        }
        $sections['Notes'] = array_map(static fn($w) => "- $w", $graph->warnings);
        foreach ($sections as $title => $lines) {
            array_push($out, "## $title", ...$lines);
            $out[] = '';
        }
        return implode("\n", $out);
    }
}
