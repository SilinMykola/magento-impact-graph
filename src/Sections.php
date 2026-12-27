<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Parts of the text report that both graphs have. */
final class Sections
{
    /** @return array<string, list<string>> title => lines */
    public static function of(Graph $graph): array
    {
        $order = $conflicts = [];
        foreach ($graph->pluginOrder as $item) {
            foreach ($item['variants'] as ['areas' => $areas, 'steps' => $steps]) {
                $order[] = "- {$item['method']} (" . implode(', ', $areas) . ')';
                foreach ($steps ?: [['plugin' => null, 'kind' => 'no plugins']] as $i => $step) {
                    $order[] = '  ' . ($i + 1) . ". {$step['kind']}" . ($step['plugin'] === null ? ''
                        : ": {$step['plugin']} [sortOrder {$step['sortOrder']}" . ($step['module'] ? ", {$step['module']}" : '') . ']');
                }
            }
        }
        foreach ($graph->conflicts as $c) {
            $conflicts[] = "- {$c['for']} ({$c['area']}): Magento uses " . self::preference($c['winner']) . ', loaded last. Not used: '
                . implode(', ', array_map(self::preference(...), $c['others']));
        }
        return array_filter(['Plugin order' => $order, 'Several preferences for the same type' => $conflicts]);
    }

    private static function preference(array $p): string
    {
        return "{$p['type']} from {$p['module']} ({$p['file']}:{$p['line']})";
    }
}
