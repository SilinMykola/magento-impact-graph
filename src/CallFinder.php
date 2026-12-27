<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Finds the callers of methods. Text search picks the files, the types decide. */
final class CallFinder
{
    private readonly TypeResolver $types;
    /** @var array<string, array<string, string>>|null class => classes passed to it in di.xml */
    private ?array $configured = null;

    public function __construct(
        private readonly Project $project,
        private readonly ClassRepository $classes,
        private readonly Wiring $wiring
    ) {
        $this->types = new TypeResolver($classes);
    }

    /**
     * @param array<string, array{string, string}> $targets key => [class, method]
     * @return array{calls: list<array>, unresolved: array<string, list<string>>}
     */
    public function find(array $targets): array
    {
        $calls = $unresolved = $byMethod = [];
        foreach ($targets as $key => [$class, $method]) {
            $byMethod[strtolower($method)][$key] = $class;
        }
        if (!$byMethod) {
            return ['calls' => [], 'unresolved' => []];
        }
        $names = implode('|', array_map(static fn($m) => preg_quote($m, '/'), array_keys($byMethod)));
        $pattern = "/(?:->|::)\\s*(?:$names)\\s*\\(/i";
        foreach ($this->project->files() as $file) {
            if (str_ends_with($file, '.xml')) {
                continue;
            }
            $code = (string)file_get_contents($file);
            if (!preg_match($pattern, $code)) {
                continue;
            }
            if (str_ends_with($file, '.phtml')) {
                $this->inTemplate($code, $file, $byMethod, $calls, $unresolved);
                continue;
            }
            foreach ($this->classes->inFile(realpath($file) ?: $file) as $class) {
                foreach (array_keys($class->methods) as $method) {
                    $this->inMethod($class, $method, $byMethod, $calls, $unresolved);
                }
            }
        }
        return ['calls' => $calls, 'unresolved' => $unresolved];
    }

    private function inMethod(ClassInfo $class, string $method, array $byMethod, array &$calls, array &$unresolved): void
    {
        foreach ($class->methods[$method]['calls'] as [$name, $expression, $line]) {
            if (!isset($byMethod[strtolower($name)])) {
                continue;
            }
            $receivers = $this->types->resolve($expression, $class, $method);
            foreach ($byMethod[strtolower($name)] as $key => $target) {
                if (!$receivers) {
                    $unresolved[$key][] = $this->project->relative($class->file) . ':' . $line;
                    continue;
                }
                foreach ($receivers as $receiver) {
                    if ($match = $this->reaches($receiver, $target, $name, $class->name)) {
                        $calls[] = ['target' => $key, 'class' => $class->name, 'method' => $class->methods[$method]['name'],
                            'file' => $this->project->relative($class->file), 'line' => $line] + $match;
                        break;
                    }
                }
            }
        }
    }

    /** Templates only tell their types through "@var Class $variable" comments. */
    private function inTemplate(string $code, string $file, array $byMethod, array &$calls, array &$unresolved): void
    {
        preg_match_all('/@var\s+\\\\?([\w\\\\]+)\s+\$(\w+)/', $code, $m, PREG_SET_ORDER);
        $types = array_column($m, 1, 2);
        foreach (explode("\n", $code) as $i => $line) {
            preg_match_all('/(\$\w+)?\s*->\s*(\w+)\s*\(/', $line, $found, PREG_SET_ORDER);
            foreach ($found as [, $variable, $name]) {
                foreach ($byMethod[strtolower($name)] ?? [] as $key => $target) {
                    $receiver = $types[ltrim($variable, '$')] ?? null;
                    $path = $this->project->relative($file);
                    if (!$receiver) {
                        $unresolved[$key][] = $path . ':' . ($i + 1);
                    } elseif ($match = $this->reaches($receiver, $target, $name)) {
                        $calls[] = ['target' => $key, 'class' => $path, 'method' => null, 'file' => $path, 'line' => $i + 1] + $match;
                    }
                }
            }
        }
    }

    /**
     * Can a call on $receiver run $target::$method?
     *
     * @return array{via: ?string, certain: bool}|null
     */
    private function reaches(string $receiver, string $target, string $method, ?string $caller = null): ?array
    {
        $receiver = preg_replace('/\\\\(Proxy|Interceptor)$/', '', $receiver);
        if ($this->classes->isA($receiver, $target)) {
            if ($receiver !== $target && $this->classes->get($target)?->interface) {
                // What changes for an interface, for example a plugin on it, changes for every class that implements it.
                return ['via' => $receiver, 'certain' => true];
            }
            // A subclass that overrides the method runs its own code.
            return $receiver === $target || $this->classes->declaring($receiver, $method)?->name === $target
                || !$this->classes->declaring($target, $method)
                ? ['via' => $receiver === $target ? null : $receiver, 'certain' => true] : null;
        }
        if (!$this->classes->isA($target, $receiver) || !$this->classes->declaring($receiver, $method)) {
            return null;
        }
        // The caller knows only a parent or an interface. It is certain when di.xml gives this caller the target...
        if ($caller && $this->isGiven($caller, $receiver, $target, $method)) {
            return ['via' => $receiver, 'certain' => true];
        }
        // ...or maps that type to the target.
        foreach ($this->wiring->preferenceFor[$receiver] ?? [] as $implementation) {
            $implementation = $this->wiring->base($implementation);
            if ($this->classes->isA($implementation, $target)
                && $this->classes->declaring($implementation, $method)?->name === $target
            ) {
                return ['via' => $receiver, 'certain' => true];
            }
        }
        return ['via' => $receiver, 'certain' => false];
    }

    /** Does di.xml pass the target to every constructor parameter of the caller that has the receiver's type? */
    private function isGiven(string $caller, string $receiver, string $target, string $method): bool
    {
        $constructor = $this->classes->declaring($caller, '__construct')?->methods['__construct']['params'] ?? [];
        $sameType = array_unique(array_column(array_filter($constructor, static fn($param) => $param[0] === $receiver), 2));
        $hits = $matching = 0;
        foreach ($this->given($caller) as $parameter => $values) {
            if ($sameType && !in_array($parameter, $sameType, true)) {
                continue;
            }
            $values = array_filter($values, fn($value) => $this->classes->isA($value, $receiver));
            $matching += $values ? 1 : 0;
            $hits += array_filter($values, fn($value) => $this->classes->isA($value, $target)
                && $this->classes->declaring($value, $method)?->name === $target) ? 1 : 0;
        }
        return $hits > 0 && $hits === $matching && count($sameType) <= $matching;
    }

    /** @return array<string, array<string, string>> constructor parameter => classes that di.xml passes to a class or to a virtual type of it */
    private function given(string $class): array
    {
        if ($this->configured === null) {
            $this->configured = [];
            foreach ($this->wiring->arguments as $receiver => $arguments) {
                foreach ($arguments as $argument) {
                    $value = $this->wiring->base($argument['value']);
                    if (str_contains($value, '\\')) {
                        $this->configured[$this->wiring->base($receiver)][explode('/', $argument['path'])[0]][$value] = $value;
                    }
                }
            }
        }
        return $this->configured[$class] ?? [];
    }
}
