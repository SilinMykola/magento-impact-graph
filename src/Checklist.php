<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Turns the graph of a change into a list of what to check: ways into the changed code, tests to run and methods without tests. */
final class Checklist
{
    public function __construct(private readonly Project $project)
    {
    }

    /** @return array{entryPoints: list<array>, commands: list<array>, untested: list<string>} EndToEndTests can add "e2e" */
    public function build(Graph $graph): array
    {
        $entryPoints = $tests = $untested = [];
        foreach ($graph->nodes as $id => $node) {
            foreach ($node['entry'] as $entry) {
                $entryPoints[] = ['label' => $entry, 'node' => $id];
            }
            if ($node['file'] && str_ends_with($node['file'], 'Test.php') && Project::isTest($node['file'])) {
                $tests[$node['file']] = true;
            }
        }
        foreach ($graph->skipped as $skipped) {
            // Tests that are part of the change.
            if (preg_match('/^(.+Test\.php): test$/', $skipped, $m)) {
                $tests[$m[1]] = true;
            }
        }
        $next = [];
        foreach ($graph->edges as $edge) {
            $next[$edge['from']][] = $edge['to'];
        }
        foreach ($graph->nodes as $id => $node) {
            if ($node['level'] === 0 && !in_array($node['kind'], ['xml', 'template'], true) && $node['change'] !== 'removed'
                && !Project::isTest((string)$node['file']) && !$this->reachesTest($graph, $next, $id)
            ) {
                $untested[] = $id;
            }
        }
        $tests = array_keys($tests);
        sort($tests);
        $commands = [];
        foreach ($tests as $test) {
            [$kind, $command] = $this->command($test);
            $commands[] = ['kind' => $kind, 'command' => $command, 'file' => $test];
        }
        return ['entryPoints' => $entryPoints, 'commands' => $commands, 'untested' => $untested];
    }

    private function reachesTest(Graph $graph, array $next, string $id): bool
    {
        for ($queue = [$id], $seen = [$id => true]; $queue;) {
            foreach ($next[array_pop($queue)] ?? [] as $to) {
                if ($graph->nodes[$to]['kind'] === 'test' && str_ends_with((string)$graph->nodes[$to]['file'], 'Test.php')) {
                    return true;
                }
                if (!isset($seen[$to])) {
                    $seen[$to] = true;
                    $queue[] = $to;
                }
            }
        }
        return false;
    }

    /** @return array{string, ?string} kind of test and the command that runs it from the Magento root */
    private function command(string $file): array
    {
        if (preg_match('~^dev/tests/(integration|api-functional|setup-integration)/(testsuite/.+)$~', $file, $m)) {
            $config = $m[1] !== 'api-functional' ? 'phpunit.xml'
                : (str_starts_with($m[2], 'testsuite/Magento/GraphQl') ? 'phpunit_graphql.xml' : 'phpunit_rest.xml');
            $config = $this->config("dev/tests/$m[1]", $config);
            return [$m[1], 'cd ' . escapeshellarg("dev/tests/$m[1]") . " && ../../../vendor/bin/phpunit -c $config " . escapeshellarg($m[2])];
        }
        if (str_contains($file, '/Test/Integration/')) {
            return ['integration', "cd 'dev/tests/integration' && ../../../vendor/bin/phpunit -c " . $this->config('dev/tests/integration', 'phpunit.xml')
                . ' ' . escapeshellarg("../../../$file")];
        }
        return preg_match('~/Test/Unit/|^(lib/internal|setup|dev/tests/unit)/~', $file)
            ? ['unit', 'vendor/bin/phpunit -c dev/tests/unit/' . $this->config('dev/tests/unit', 'phpunit.xml') . ' ' . escapeshellarg($file)]
            : ['other', null];
    }

    /** Your own configuration if there is one, otherwise the one from the distribution. */
    private function config(string $directory, string $name): string
    {
        return is_file("{$this->project->root}/$directory/$name") ? $name : "$name.dist";
    }
}
