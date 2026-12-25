<?php
declare(strict_types=1);

namespace ImpactGraph;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/** Finds the callers of methods. Text search picks the files, the syntax tree decides. */
final class CallFinder
{
    private readonly TypeResolver $types;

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
                foreach ($class->methods as $method) {
                    $this->inMethod($class, $method, $byMethod, $calls, $unresolved);
                }
            }
        }
        return ['calls' => $calls, 'unresolved' => $unresolved];
    }

    private function inMethod(ClassInfo $class, Node\Stmt\ClassMethod $method, array $byMethod, array &$calls, array &$unresolved): void
    {
        $nodes = (new NodeFinder())->find($method->stmts ?? [], static fn(Node $n) =>
            ($n instanceof Expr\MethodCall || $n instanceof Expr\NullsafeMethodCall || $n instanceof Expr\StaticCall)
            && $n->name instanceof Node\Identifier && isset($byMethod[$n->name->toLowerString()]));
        foreach ($nodes as $call) {
            $name = $call->name->toString();
            $receivers = $call instanceof Expr\StaticCall
                ? ($call->class instanceof Node\Name ? [$this->types->className($call->class, $class)] : [])
                : $this->types->resolve($call->var, $class, $method);
            foreach ($byMethod[strtolower($name)] as $key => $target) {
                if (!$receivers) {
                    $unresolved[$key][] = $this->project->relative($class->file) . ':' . $call->getStartLine();
                    continue;
                }
                foreach ($receivers as $receiver) {
                    if ($match = $this->reaches($receiver, $target, $name)) {
                        $calls[] = ['target' => $key, 'class' => $class->name, 'method' => $method->name->toString(),
                            'file' => $this->project->relative($class->file), 'line' => $call->getStartLine()] + $match;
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
    private function reaches(string $receiver, string $target, string $method): ?array
    {
        $receiver = preg_replace('/\\\\(Proxy|Interceptor)$/', '', $receiver);
        if ($this->classes->isA($receiver, $target)) {
            // A subclass that overrides the method runs its own code.
            return $receiver === $target || $this->classes->declaring($receiver, $method)?->name === $target
                || !$this->classes->declaring($target, $method)
                ? ['via' => $receiver === $target ? null : $receiver, 'certain' => true] : null;
        }
        if (!$this->classes->isA($target, $receiver) || !$this->classes->declaring($receiver, $method)) {
            return null;
        }
        // The caller knows only a parent or an interface. It is certain when DI maps that type to the target.
        foreach ($this->wiring->preferenceFor[$receiver] ?? [] as $implementation) {
            if ($this->classes->isA($implementation, $target)
                && $this->classes->declaring($implementation, $method)?->name === $target
            ) {
                return ['via' => $receiver, 'certain' => true];
            }
        }
        return ['via' => $receiver, 'certain' => false];
    }
}
