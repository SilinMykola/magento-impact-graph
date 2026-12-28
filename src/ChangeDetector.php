<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Turns a diff into changed methods, changed templates and changed XML declarations. */
final class ChangeDetector
{
    /** @var list<string> changed files that produce no symbols, with the reason */
    public array $skipped = [];
    /** @var array<string, array{path: ?string, classes: list<ClassInfo>}> changed PHP file or template => its path and classes before the change */
    public array $before = [];

    public function __construct(
        private readonly Project $project,
        private readonly ClassRepository $classes,
        private readonly Git $git
    ) {
    }

    /** @return list<array{type: string, class?: string, method?: ?string, change: string, declaration?: array, file?: string}> */
    public function detect(string $commit): array
    {
        $found = [];
        foreach ($this->git->changes($commit) as $path => $change) {
            $before = count($found);
            if (Project::isTest($path)) {
                $this->skipped[] = "$path: test";
                continue;
            }
            if (str_ends_with($path, '.php')) {
                $this->php($path, $change, $commit, $found);
                $reason = $change['hunks'] ? 'only comments, imports or code outside methods' : 'moved, the code is the same';
            } elseif (str_ends_with($path, '.phtml')) {
                $this->before[$path] = ['path' => $change['old'], 'classes' => []];
                $exists = is_file($this->project->root . '/' . $path);
                $found[$path] = ['type' => 'template', 'file' => $path, 'change' => !$exists ? 'removed' : ($change['old'] === null ? 'added' : 'changed')];
            } elseif (preg_match('~/etc/(.*/)?(di|events|crontab|webapi)\.xml$~', $path)) {
                $this->xml($path, $change, $commit, $found);
                $reason = 'no plugin, preference, observer, cron or route declaration changed';
            } else {
                $reason = 'file type is not analysed';
            }
            if (count($found) === $before) {
                $this->skipped[] = "$path: $reason";
            }
        }
        return array_values($found);
    }

    private function php(string $path, array $change, string $commit, array &$found): void
    {
        $file = $this->project->root . '/' . $path;
        $new = is_file($file) ? $this->classes->inFile(realpath($file)) : [];
        $old = $change['old'] ? $this->classes->parse($this->git->show($commit, $change['old']), $path) : [];
        $this->before[$path] = ['path' => $change['old'], 'classes' => $old];
        $exists = [];
        foreach ($new as $class) {
            foreach ($class->methods as $method) {
                $exists["$class->name::" . strtolower($method['name'])] = true;
            }
        }
        foreach ($change['hunks'] as [$oldStart, $oldCount, $newStart, $newCount]) {
            foreach ([[$new, $newStart, $newCount], [$old, $oldStart, $oldCount]] as [$classes, $start, $count]) {
                foreach ($classes as $class) {
                    foreach ($class->methods as $method) {
                        if ($count && $method['start'] < $start + $count && $method['end'] >= $start) {
                            $name = $method['name'];
                            $deleted = !isset($exists["$class->name::" . strtolower($name)]);
                            $found["$class->name::$name"] = ['type' => 'method', 'class' => $class->name, 'method' => $name,
                                'change' => $deleted ? 'removed' : 'changed'];
                        }
                    }
                }
            }
        }
    }

    private function xml(string $path, array $change, string $commit, array &$found): void
    {
        $file = $this->project->root . '/' . $path;
        [$new, $old] = [new Wiring(), new Wiring()];
        is_file($file) && $new->read((string)file_get_contents($file), $path);
        $change['old'] && $old->read($this->git->show($commit, $change['old']), $change['old']);
        $strip = static fn(array $d): array => array_diff_key($d, ['line' => 0, 'file' => 0]);
        [$after, $before] = [$new->declarations(), $old->declarations()];
        foreach ($after + $before as $key => $declaration) {
            $status = match (true) {
                !isset($before[$key]) => 'added',
                !isset($after[$key]) => 'removed',
                $strip($after[$key]) != $strip($before[$key]) => 'changed',
                default => null,
            };
            if ($status) {
                $found["$path $key"] = ['type' => 'declaration', 'class' => $declaration['class'], 'method' => null,
                    'change' => $status, 'declaration' => ['label' => $key, 'file' => $path] + $declaration];
            }
        }
    }
}
