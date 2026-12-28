<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Follows a change outwards, level by level. */
final class Analyzer
{
    public const DEFAULT_DEPTH = 2;
    /** Callers shown per method. More than this is reported, not hidden. */
    private const CALLER_LIMIT = 25;
    private const LIMITS = 'Static analysis: variable method names and event names '
        . 'built at runtime are not followed.';

    private readonly ClassRepository $classes;
    private Graph $graph;

    public function __construct(private readonly Project $project)
    {
        $this->classes = new ClassRepository($project);
    }

    public function diff(string $base, int $depth = self::DEFAULT_DEPTH, ?CoverageReport $coverage = null): Graph
    {
        $git = new Git($this->project->root);
        $commit = $git->mergeBase($base);
        $detector = new ChangeDetector($this->project, $this->classes, $git);
        $changes = $detector->detect($commit);
        $graph = $this->analyze($changes, $depth, $detector->skipped);
        $graph->title = 'Changes since ' . substr($commit, 0, 10);
        if ($coverage) {
            (new EndToEndTests($coverage, $this->classes, $this->project, $git, $detector->before, $commit))->addTo($graph);
        }
        return $graph;
    }

    public function symbol(string $symbol, int $depth = self::DEFAULT_DEPTH, ?CoverageReport $coverage = null): Graph
    {
        [$class, $method] = explode('::', ltrim($symbol, '\\')) + [1 => null];
        $info = $this->classes->get($class) ?? throw new \InvalidArgumentException("Class not found: $class");
        $methods = array_map(static fn($m) => $m['name'], $info->methods);
        if ($method !== null) {
            $method = rtrim($method, '()');
            $methods = [$methods[strtolower($method)]
                ?? throw new \InvalidArgumentException("$class does not declare $method()")];
        }
        $changes = array_map(static fn($m) => ['type' => 'method', 'class' => $info->name, 'method' => $m, 'change' => 'changed'],
            array_filter(array_values($methods), static fn($m) => $method !== null || $m !== '__construct'));
        $graph = $this->analyze($changes, $depth);
        $graph->title = "Impact of $symbol";
        if ($coverage) {
            $git = new Git($this->project->root);
            $detector = new ChangeDetector($this->project, $this->classes, $git);
            $commit = null;
            try {
                $commit = $git->mergeBase('HEAD');
                $detector->detect($commit);
            } catch (\RuntimeException) {
                // Without git the current code is all there is.
            }
            (new EndToEndTests($coverage, $this->classes, $this->project, $git, $detector->before, $commit))->addTo($graph);
        }
        return $graph;
    }

    private function analyze(array $changes, int $depth, array $skipped = []): Graph
    {
        $this->graph = $graph = new Graph();
        $graph->skipped = $skipped;
        $rules = $this->project->rules($this->classes, $graph, $changes);
        $frontier = [];
        foreach ($changes as $change) {
            if ($change['type'] === 'method') {
                $id = $rules->method($change['class'], $change['method'], 0, $change['change']);
                $frontier[$id] = [$change['class'], $change['method']];
            } elseif ($change['type'] === 'template') {
                $this->template($change['file'], 0, 1, $change['change']);
                $templates = true;
            } else {
                $frontier = array_replace($frontier, $rules->declaration($change));
            }
        }
        foreach ($frontier as $id => [$class, $method]) {
            if ($graph->nodes[$id]['level'] === 0) {
                $rules->attached($id, $class, $method);
            }
        }
        $finder = new CallFinder($this->project, $this->classes, $rules);
        for ($level = 1; $level <= $depth && $frontier; $level++) {
            $next = [];
            foreach ($frontier as $id => [$class, $method]) {
                $next = array_replace($next, $rules->spreadsTo($id, $class, $method, $level));
            }
            // "new Foo" is not searched, so constructors have no callers except parent::__construct().
            $found = $finder->find($frontier);
            $shown = [];
            foreach ($found['calls'] as $call) {
                $test = Project::isTest($call['file']);
                $bucket = $call['target'] . ($test ? '|test' : '');
                $caller = $call['method'] === null ? $call['class'] : "{$call['class']}::{$call['method']}";
                if ($caller === $call['target']) {
                    continue;
                }
                if (!isset($shown[$bucket][$caller]) && count($shown[$bucket] ?? []) >= self::CALLER_LIMIT) {
                    $hidden[$bucket][$caller] = true;
                    continue;
                }
                $shown[$bucket][$caller] = true;
                if ($call['method'] === null) {
                    $this->template($caller, $level, $call['line']);
                } else {
                    $rules->method($call['class'], $call['method'], $level, null, $test ? 'test' : null);
                    if (!$test && $graph->nodes[$caller]['level'] === $level) {
                        $next[$caller] = [$call['class'], $call['method']];
                    }
                }
                $graph->edge($call['target'], $caller, 'called by',
                    ['file' => $call['file'], 'line' => $call['line'], 'via' => $call['via'], 'certain' => $call['certain']]);
            }
            foreach ($found['unresolved'] as $target => $places) {
                $graph->unresolved[$target] = array_values(array_unique($places));
            }
            $frontier = $next;
        }
        foreach ($hidden ?? [] as $bucket => $callers) {
            [$target, $test] = explode('|', $bucket) + [1 => ''];
            $graph->warnings[] = "$target: " . count($callers) . ' more ' . ($test ? 'tests' : 'callers') . ' not shown';
        }
        foreach ($this->classes->parseErrors + $rules->errors() as $file => $error) {
            $graph->warnings[] = "$file could not be read: $error";
        }
        if (isset($templates)) {
            $graph->warnings[] = 'The graph does not follow what renders a changed template.';
        }
        $graph->warnings[] = self::LIMITS;
        $graph->check = (new Checklist($this->project))->build($graph);
        return $graph;
    }

    private function template(string $file, int $level, int $line, ?string $change = null): void
    {
        $this->graph->node($file, $level, 'template', ['label' => basename($file), 'context' => dirname($file),
            'file' => $change === 'removed' ? null : $file, 'line' => $line, 'change' => $change]);
    }
}
