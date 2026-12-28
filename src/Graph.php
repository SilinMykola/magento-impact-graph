<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Nodes are pieces of code; an edge goes from a cause to what it affects. */
final class Graph
{
    /** @var array<string, array> */
    public array $nodes = [];
    /** @var array<string, array> */
    public array $edges = [];
    /** @var list<string> */
    public array $warnings = [];
    /** @var list<string> */
    public array $skipped = [];
    /** @var array<string, list<string>> call sites whose receiver type is unknown */
    public array $unresolved = [];
    /** @var array<string, array{node: string, method: string, variants: list<array>}> */
    public array $pluginOrder = [];
    /** @var array<string, array> types that several modules set, for each: type, area, winner and others */
    public array $conflicts = [];
    /** @var array|null see Checklist::build() */
    public ?array $check = null;
    public string $title = '';
    /** "impact", "module" or "project" */
    public string $view = 'impact';

    /** @return bool true if the node is new */
    public function node(string $id, int $level, string $kind, array $data = []): bool
    {
        if (isset($this->nodes[$id])) {
            $this->nodes[$id]['entry'] = array_values(array_unique([...$this->nodes[$id]['entry'], ...$data['entry'] ?? []]));
            return false;
        }
        $this->nodes[$id] = ['id' => $id, 'level' => $level, 'kind' => $kind] + $data
            + ['label' => $id, 'context' => null, 'module' => null, 'file' => null, 'line' => null, 'change' => null, 'entry' => []];
        return true;
    }

    public function edge(string $from, string $to, string $relation, array $data = []): void
    {
        $this->edges["$from|$to|$relation"] ??= ['from' => $from, 'to' => $to, 'relation' => $relation] + $data
            + ['file' => null, 'line' => null, 'via' => null, 'certain' => true, 'note' => null];
    }

    /** @param list<array> $variants areas and steps in the order in which they run */
    public function order(string $node, string $class, string $method, array $variants): void
    {
        if ($variants) {
            $this->pluginOrder["$class::$method"] = ['node' => $node, 'method' => "$class::$method", 'variants' => $variants];
        }
    }

    public function conflict(?array $conflict): void
    {
        if ($conflict) {
            $this->conflicts["{$conflict['for']} {$conflict['area']}"] = $conflict;
        }
    }

    public function toArray(): array
    {
        return [
            'title' => $this->title,
            'view' => $this->view,
            'nodes' => array_values($this->nodes),
            'edges' => array_values($this->edges),
            'check' => $this->check,
            'pluginOrder' => array_values($this->pluginOrder),
            'conflicts' => array_values($this->conflicts),
            'unresolved' => $this->unresolved ?: new \stdClass(),
            'skipped' => $this->skipped,
            'warnings' => $this->warnings,
        ];
    }
}
