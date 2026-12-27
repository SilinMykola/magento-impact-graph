<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Reads classes on demand and answers questions about inheritance. */
final class ClassRepository
{
    private readonly SourceReader $reader;
    private readonly Index $index;
    /** @var array<string, list<ClassInfo>> */
    private array $byFile = [];
    /** @var array<string, ClassInfo|null> */
    private array $byName = [];
    /** @var array<string, list<string>> */
    private array $ancestors = [];
    /** @var array<string, string> files that could not be parsed => reason */
    public array $parseErrors = [];

    public function __construct(private readonly Project $project)
    {
        $this->reader = new SourceReader();
        $this->index = new Index($project);
    }

    public function __destruct()
    {
        $this->index->save();
    }

    public function get(string $class): ?ClassInfo
    {
        $class = ltrim($class, '\\');
        if (!array_key_exists($class, $this->byName)) {
            $this->byName[$class] = null;
            $file = $this->project->locate($class);
            foreach ($file ? $this->inFile($file) : [] as $info) {
                $this->byName[$info->name] = $info;
            }
        }
        return $this->byName[$class];
    }

    /** @return list<ClassInfo> */
    public function inFile(string $file): array
    {
        if (!isset($this->byFile[$file])) {
            $code = (string)file_get_contents($file);
            $path = $this->project->relative($file);
            $classes = $this->index->get($path, $code);
            if ($classes === null) {
                $classes = $this->parse($code, $file);
                if (!isset($this->parseErrors[$path])) {
                    $this->index->set($path, $code, $classes);
                }
            }
            $this->byFile[$file] = $classes;
            foreach ($this->byFile[$file] as $info) {
                // Integration tests and similar files are outside Composer's autoloading.
                if (!isset($this->byName[$info->name]) && !$this->project->locate($info->name)) {
                    $this->byName[$info->name] = $info;
                }
            }
        }
        return $this->byFile[$file];
    }

    /** @return list<ClassInfo> */
    public function parse(string $code, string $file): array
    {
        try {
            return $this->reader->read($code, $file);
        } catch (\PhpParser\Error $e) {
            $this->parseErrors[$this->project->relative($file)] = $e->getMessage();
            return [];
        }
    }

    /** @return list<string> the class itself, then everything it inherits from */
    public function lineage(string $class): array
    {
        if (isset($this->ancestors[$class])) {
            return $this->ancestors[$class];
        }
        $seen = [$class => true];
        for ($queue = [$class]; $queue;) {
            foreach ($this->get(array_shift($queue))?->parents ?? [] as $parent) {
                if (!isset($seen[$parent])) {
                    $seen[$parent] = true;
                    $queue[] = $parent;
                }
            }
        }
        return $this->ancestors[$class] = array_keys($seen);
    }

    public function isA(string $class, string $ancestor): bool
    {
        return in_array($ancestor, $this->lineage($class), true);
    }

    /** The class in the lineage whose code runs when $method is called on $class. */
    public function declaring(string $class, string $method): ?ClassInfo
    {
        foreach ($this->lineage($class) as $name) {
            $info = $this->get($name);
            if ($info && isset($info->methods[strtolower($method)])) {
                return $info;
            }
        }
        return null;
    }

    /** @return array<string, int> classes named in code => first line */
    public function references(ClassInfo $class): array
    {
        $found = array_fill_keys($class->parents, $class->line);
        foreach ($class->methods as $method) {
            foreach ($method['name'] === '__construct' ? $method['params'] : [] as [$type, $line]) {
                $found[$type] ??= $line;
            }
            $found += $method['refs'];
        }
        $result = [];
        foreach ($found as $name => $line) {
            $name = preg_replace('/\\\\(Proxy|Interceptor)$/', '', $name);
            if (str_ends_with($name, 'Factory') && !$this->get($name)) {
                $name = substr($name, 0, -strlen('Factory'));
            }
            if ($name !== $class->name && !str_ends_with($name, 'Exception')) {
                $result[$name] ??= $line;
            }
        }
        return $result;
    }
}
