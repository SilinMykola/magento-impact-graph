<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Access to git. The methods with a name only read; {@see PullRequest} also writes, in its own copy. */
final class Git
{
    public function __construct(private readonly string $root)
    {
    }

    /** The commit the current work branched from. */
    public function mergeBase(string $base): string
    {
        if (str_starts_with($base, '-')) {
            throw new \InvalidArgumentException("Invalid base: $base");
        }
        return trim($this->run('merge-base', $base, 'HEAD'));
    }

    /**
     * Differences between a commit and the working tree.
     *
     * @return array<string, array{old: ?string, hunks: list<array{int,int,int,int}>}> new path (old path if deleted) => changes
     */
    public function changes(string $commit): array
    {
        $diff = $this->run('diff', '--unified=0', '--no-color', '--no-ext-diff', '--no-textconv', '--find-renames', '--relative',
            '--src-prefix=a/', '--dst-prefix=b/', $commit, '--');
        $changes = [];
        $old = $key = null;
        foreach (explode("\n", $diff) as $line) {
            if (str_starts_with($line, 'diff --git ')) {
                $old = $key = null;
            } elseif ($key === null && preg_match('~^rename (from|to) (.*)$~', $line, $m)) {
                // A file that only moved has no other lines, but in Magento its folder can mean an area.
                if ($m[1] === 'from') {
                    $old = $m[2];
                } else {
                    $changes[$m[2]] = ['old' => $old, 'hunks' => []];
                }
            } elseif ($key === null && preg_match('~^--- (?:a/(.*)|/dev/null)$~', $line, $m)) {
                $old = $m[1] ?? null;
            } elseif ($key === null && preg_match('~^\+\+\+ (?:b/(.*)|/dev/null)$~', $line, $m)) {
                $key = $m[1] ?? $old;
                $changes[$key] = ['old' => $old, 'hunks' => []];
            } elseif ($key !== null && preg_match('/^@@ -(\d+)(?:,(\d+))? \+(\d+)(?:,(\d+))? @@/', $line, $m)) {
                $changes[$key]['hunks'][] = [
                    (int)$m[1], ($m[2] ?? '') === '' ? 1 : (int)$m[2],
                    (int)$m[3], ($m[4] ?? '') === '' ? 1 : (int)$m[4],
                ];
            }
        }
        return $changes;
    }

    public function show(string $commit, string $path): string
    {
        return $this->run('show', '--no-textconv', "$commit:./$path");
    }

    /** @return string|null date of the last commit that changed a file; null if git does not know the file */
    public function lastChange(string $commit, string $path): ?string
    {
        try {
            return trim($this->run('log', '-1', '--format=%cI', $commit, '--', $path)) ?: null;
        } catch (\RuntimeException) {
            return null;
        }
    }

    public function run(string ...$args): string
    {
        $process = proc_open(['git', '-C', $this->root, '-c', 'core.quotePath=false', ...$args], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0) {
            throw new \RuntimeException('git ' . implode(' ', array_slice($args, 0, 1)) . ' failed (' . end($args) . ')');
        }
        return (string)$output;
    }
}
