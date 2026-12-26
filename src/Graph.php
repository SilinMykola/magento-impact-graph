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
    public string $title = '';
    /** "impact" or "module" */
    public string $view = 'impact';

    /** @return bool true if the node is new */
    public function node(string $id, int $level, string $kind, array $data = []): bool
    {
        if (isset($this->nodes[$id])) {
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

    public function toArray(): array
    {
        return [
            'title' => $this->title,
            'view' => $this->view,
            'nodes' => array_values($this->nodes),
            'edges' => array_values($this->edges),
            'unresolved' => $this->unresolved ?: new \stdClass(),
            'skipped' => $this->skipped,
            'warnings' => $this->warnings,
        ];
    }
}
