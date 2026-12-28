<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Adds the E2E tests that ran the changed code to the list of what to check. */
final class EndToEndTests
{
    /** Why no test is known to have run a method. */
    public const NOT_RUN = 'Measured, but no E2E test ran it';
    public const NOT_IN_REPORT = 'Not in the report: the file was not measured, or nothing in it ran';
    public const IS_NEW = 'New, so the report cannot know it';

    /** @var array<string, array{string, int, int}> method in a changed file, before the change => file, first and last line */
    private array $before = [];
    /** @var array<string, true> files whose lines were looked up in the report */
    private array $used = [];

    /**
     * The report knows line numbers, so methods are looked up as they were before the change.
     *
     * @param array<string, array{path: ?string, classes: list<ClassInfo>}> $changed see ChangeDetector::$before
     * @param string|null $commit the base of the change; null if there is no change
     */
    public function __construct(
        private readonly CoverageReport $report,
        private readonly ClassRepository $classes,
        private readonly Project $project,
        private readonly Git $git,
        private readonly array $changed = [],
        private readonly ?string $commit = null
    ) {
        foreach ($changed as ['path' => $path, 'classes' => $infos]) {
            foreach ($infos as $class) {
                foreach ($class->methods as $name => $method) {
                    $this->before["$class->name::$name"] = [$path, $method['start'], $method['end']];
                }
            }
        }
    }

    public function addTo(Graph $graph): void
    {
        $next = $exact = $users = $without = [];
        foreach ($graph->edges as $edge) {
            $next[$edge['from']][] = $edge['to'];
        }
        foreach ($graph->nodes as $id => $node) {
            if ($node['level'] !== 0) {
                continue;
            }
            $place = $this->place($id, $node);
            $tests = $place ? $this->report->tests(...$place) : null;
            if ($tests) {
                $this->collect($exact, $tests, $id);
                continue;
            }
            if ($node['kind'] !== 'xml') {
                $without[] = ['method' => $id, 'reason' => $place === null ? self::IS_NEW : ($tests === null ? self::NOT_IN_REPORT : self::NOT_RUN)];
            }
            if ($tests === null) {
                $this->users($graph, $next, $id, $users);
            }
        }
        $tests = [];
        foreach ([[$exact, true], [array_diff_key($users, $exact), false]] as [$found, $isExact]) {
            foreach ($found as ['test' => $test, 'methods' => $methods]) {
                $tests[] = $test + ['exact' => $isExact, 'methods' => array_keys($methods)];
            }
        }
        $graph->check['e2e'] = [
            'startedAt' => $this->report->startedAt,
            'comparedWith' => $this->commit === null ? 'the current code' : 'commit ' . substr($this->commit, 0, 10),
            'tests' => $tests,
            'without' => $without,
            'changedAfterRun' => $this->changedAfterRun(),
        ];
        $ran = array_merge([], ...array_map(static fn($t) => array_keys($t['methods']), array_values($exact)));
        $graph->check['untested'] = array_values(array_diff($graph->check['untested'], $ran));
    }

    /** Tests of the nearest code that uses a method which the report does not know. */
    private function users(Graph $graph, array $next, string $id, array &$users): void
    {
        for ($queue = [$id], $seen = [$id => true]; $queue;) {
            foreach ($next[array_shift($queue)] ?? [] as $to) {
                if (isset($seen[$to])) {
                    continue;
                }
                $seen[$to] = true;
                $place = $this->place($to, $graph->nodes[$to]);
                $tests = $place ? $this->report->tests(...$place) : null;
                if ($tests === null) {
                    $queue[] = $to;
                } else {
                    $this->collect($users, $tests, $to);
                }
            }
        }
    }

    private function collect(array &$found, array $tests, string $id): void
    {
        foreach ($tests as $test) {
            $key = implode("\n", $test);
            $found[$key]['test'] = $test;
            $found[$key]['methods'][$id] = true;
        }
    }

    /** @return array{string, int, int}|null file, first and last line for the report; null for a new method and for what is not code */
    private function place(string $id, array $node): ?array
    {
        $place = null;
        if ($node['kind'] === 'template') {
            $place = [$node['file'], 1, PHP_INT_MAX];
        } elseif ($node['kind'] !== 'xml' && str_contains($id, '::')) {
            [$class, $method] = explode('::', $id);
            $method = strtolower($method);
            $info = $this->classes->declaring($class, $method);
            $place = $this->before["$class::$method"] ?? $this->before["$info?->name::$method"] ?? null;
            if (!$place && $info && !isset($this->changed[$file = $this->project->relative($info->file)])) {
                $place = [$file, $info->methods[$method]['start'], $info->methods[$method]['end']];
            }
        }
        if ($place) {
            $this->used[$place[0]] = true;
        }
        return $place;
    }

    /** @return list<string> files whose line numbers in the report may be wrong */
    private function changedAfterRun(): array
    {
        $run = strtotime($this->report->startedAt);
        return array_values(array_filter(array_keys($this->used), fn($file) => $this->report->tests($file, 0, 0) !== null
            && strtotime($this->git->lastChange($this->commit ?? 'HEAD', $file) ?? '@0') > $run));
    }
}
