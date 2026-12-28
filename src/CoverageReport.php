<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Which E2E tests ran which PHP lines: the per-test attribution of a MageLens coverage report. */
final class CoverageReport
{
    private const SCHEMA = 1;

    /** When the first test of the run started. */
    public readonly string $startedAt;
    /** @var list<array{runner: string, spec: string, title: string, project: ?string}> position of an attempt => its test; retries have the same test */
    private array $tests = [];
    /** @var array<string, array<int, array<int|string, int>>> file => line => position of an attempt, or "unattributed" => hits */
    private readonly array $files;
    /** @var array<string, array<int, int>> every measured file => line that can run => 1 if it ran */
    private readonly array $lines;

    public function __construct(string $directory)
    {
        $index = $this->attribution($directory, 'index.json');
        $php = $this->attribution($directory, 'php.json');
        $this->files = $php['files'];
        $this->lines = $this->read("$directory/php/line-coverage.json");
        $unknown = array_filter($this->files, fn($lines, $file) => array_diff_key($lines, $this->lines[$file] ?? []), ARRAY_FILTER_USE_BOTH);
        if ($php['run'] !== $index['run'] || $unknown) {
            throw new \RuntimeException("The files in $directory are from different runs. Try again when MageLens has finished.");
        }
        $this->startedAt = $index['attempts'][0]['startedAt'];
        foreach ($index['attempts'] as $attempt) {
            $this->tests[] = ['runner' => $attempt['runner'], 'spec' => $attempt['spec'], 'title' => implode(' > ', $attempt['test']),
                'project' => $attempt['project'] === '' ? null : $attempt['project']];
        }
    }

    public function has(string $file): bool
    {
        return isset($this->lines[$file]);
    }

    /** @return array<int, array>|null tests that ran these lines; null if the report has no lines there that can run */
    public function tests(string $file, int $start, int $end): ?array
    {
        if (!$this->between($this->lines[$file] ?? [], $start, $end)) {
            return null;
        }
        $found = [];
        foreach ($this->between($this->files[$file] ?? [], $start, $end) as $owners) {
            $found += array_intersect_key($this->tests, $owners);
        }
        return $found;
    }

    /** @return array{tests: int, lines: int, of: int}|null how many tests ran how many of the lines that can run; null as in tests() */
    public function counts(string $file, int $start, int $end): ?array
    {
        $tests = $this->tests($file, $start, $end);
        return $tests === null ? null : [
            'tests' => count(array_unique(array_map(static fn($test) => implode("\n", $test), $tests))),
            'lines' => count(array_filter($this->between($this->files[$file] ?? [], $start, $end), static fn($owners) => array_intersect_key($tests, $owners))),
            'of' => count($this->between($this->lines[$file], $start, $end)),
        ];
    }

    private function between(array $lines, int $start, int $end): array
    {
        return array_filter($lines, static fn($line) => $line >= $start && $line <= $end, ARRAY_FILTER_USE_KEY);
    }

    private function attribution(string $directory, string $name): array
    {
        $data = $this->read($file = "$directory/attribution/$name");
        if (($data['schemaVersion'] ?? null) !== self::SCHEMA) {
            throw new \RuntimeException("$file has schemaVersion " . json_encode($data['schemaVersion'] ?? null) . ', this tool reads ' . self::SCHEMA . '.');
        }
        return $data;
    }

    private function read(string $file): array
    {
        if (!is_file($file)) {
            throw new \RuntimeException("Not found: $file. --coverage needs the \"coverage\" folder of a MageLens run, version 1.10 or newer.");
        }
        return json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }
}
