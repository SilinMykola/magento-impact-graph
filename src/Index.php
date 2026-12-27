<?php
declare(strict_types=1);

namespace ImpactGraph;

/**
 * Remembers what was read from PHP files, in var/impact-graph of the Magento project. Parsing takes most of the time.
 *
 * Every entry carries a hash of the file it came from, so it is never out of date: not after an edit, not after a branch
 * switch. The index grows as files are needed and can be deleted at any time.
 */
final class Index
{
    private readonly ?string $file;
    /** @var array<string, array{string, string}> relative path => [hash, facts] */
    private array $entries = [];
    private bool $changed = false;

    public function __construct(private readonly Project $project)
    {
        $directory = "$project->root/var/impact-graph";
        $usable = $project->useIndex && is_dir("$project->root/var") && (is_dir($directory) || @mkdir($directory)) && is_writable($directory);
        $this->file = $usable ? "$directory/index" : null;
        if ($this->file && is_file($this->file)) {
            $data = @gzinflate((string)file_get_contents($this->file));
            $data = $data ? @unserialize($data, ['allowed_classes' => false]) : null;
            if (is_array($data) && ($data['format'] ?? null) === SourceReader::FORMAT && is_array($data['entries'] ?? null)) {
                $this->entries = $data['entries'];
            }
        }
    }

    /** @return list<ClassInfo>|null */
    public function get(string $path, string $code): ?array
    {
        [$hash, $facts] = $this->entries[$path] ?? [null, null];
        if ($hash !== self::hash($code)) {
            return null;
        }
        $classes = @unserialize($facts, ['allowed_classes' => false]);
        try {
            return is_array($classes)
                ? array_map(fn(array $class) => ClassInfo::fromArray($class, $this->absolute($path)), $classes) : null;
        } catch (\TypeError) {
            // A damaged entry is read again from the source.
            return null;
        }
    }

    /** Files outside the project have an absolute path in the index. */
    private function absolute(string $path): string
    {
        return str_starts_with($path, '/') ? $path : "{$this->project->root}/$path";
    }

    /** @param list<ClassInfo> $classes */
    public function set(string $path, string $code, array $classes): void
    {
        if ($this->file) {
            $this->entries[$path] = [self::hash($code), serialize(array_map(static fn(ClassInfo $c) => $c->toArray(), $classes))];
            $this->changed = true;
        }
    }

    public function save(): void
    {
        if (!$this->file || !$this->changed) {
            return;
        }
        $this->changed = false;
        foreach (array_keys($this->entries) as $path) {
            if (!is_file($this->absolute($path))) {
                unset($this->entries[$path]);
            }
        }
        // The project's own .gitignore may not cover var.
        @file_put_contents(dirname($this->file) . '/.gitignore', "*\n");
        $temporary = $this->file . '.' . getmypid();
        $data = gzdeflate(serialize(['format' => SourceReader::FORMAT, 'entries' => $this->entries]), 1);
        if (@file_put_contents($temporary, $data) === strlen($data)) {
            @rename($temporary, $this->file);
        } else {
            @unlink($temporary);
        }
    }

    private static function hash(string $code): string
    {
        return hash('xxh128', $code, true);
    }
}
