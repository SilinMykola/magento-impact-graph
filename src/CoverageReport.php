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

    public function __construct(string $directory)
    {
        $index = $this->read($directory, 'index.json');
        $php = $this->read($directory, 'php.json');
        if ($php['run'] !== $index['run']) {
            throw new \RuntimeException("The files in $directory/attribution are from different runs. Try again when MageLens has finished.");
        }
        $this->files = $php['files'];
        $this->startedAt = $index['attempts'][0]['startedAt'];
        foreach ($index['attempts'] as $attempt) {
            $this->tests[] = ['runner' => $attempt['runner'], 'spec' => $attempt['spec'], 'title' => implode(' > ', $attempt['test']),
                'project' => $attempt['project'] === '' ? null : $attempt['project']];
        }
    }

    /** @return array<int, array>|null tests that ran these lines; null if the report does not name the file */
    public function tests(string $file, int $start, int $end): ?array
    {
        if (!isset($this->files[$file])) {
            return null;
        }
        $found = [];
        foreach ($this->files[$file] as $line => $owners) {
            if ($line >= $start && $line <= $end) {
                $found += array_intersect_key($this->tests, $owners);
            }
        }
        return $found;
    }

    private function read(string $directory, string $name): array
    {
        $file = "$directory/attribution/$name";
        if (!is_file($file)) {
            throw new \RuntimeException("Not found: $file. --coverage needs the \"coverage\" folder of a MageLens run, version 1.10 or newer.");
        }
        $data = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        if (($data['schemaVersion'] ?? null) !== self::SCHEMA) {
            throw new \RuntimeException("$file has schemaVersion " . json_encode($data['schemaVersion'] ?? null) . ', this tool reads ' . self::SCHEMA . '.');
        }
        return $data;
    }
}
