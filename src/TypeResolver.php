<?php
declare(strict_types=1);

namespace ImpactGraph;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/** Works out which classes an expression can hold, from declarations only. */
final class TypeResolver
{
    private const MAX_DEPTH = 8;
    /** @var array<int, array<string, list<string|Expr>>> */
    private array $locals = [];

    public function __construct(private readonly ClassRepository $classes)
    {
    }

    /** @return list<string> class names; "Foo[]" for a list of Foo */
    public function resolve(Expr $expr, ClassInfo $class, ?Node\Stmt\ClassMethod $method, int $depth = 0): array
    {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }
        $next = fn(Expr $e): array => $this->resolve($e, $class, $method, $depth + 1);
        return match (true) {
            $expr instanceof Expr\Variable && $expr->name === 'this' => [$class->name],
            $expr instanceof Expr\Variable && is_string($expr->name) => $method
                ? $this->local($expr->name, $class, $method, $depth) : [],
            $expr instanceof Expr\PropertyFetch && $expr->name instanceof Node\Identifier
                => $this->property($next($expr->var), $expr->name->toString(), $depth),
            $expr instanceof Expr\New_ && $expr->class instanceof Node\Name => [$this->className($expr->class, $class)],
            $expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier
                => $this->returnTypes($next($expr->var), $expr->name->toString(), $expr->args),
            $expr instanceof Expr\StaticCall && $expr->class instanceof Node\Name && $expr->name instanceof Node\Identifier
                => $this->returnTypes([$this->className($expr->class, $class)], $expr->name->toString(), $expr->args),
            $expr instanceof Expr\Clone_, $expr instanceof Expr\Assign => $next($expr->expr),
            $expr instanceof Expr\Ternary => array_values(array_unique(
                array_merge($next($expr->if ?? $expr->cond), $next($expr->else))
            )),
            $expr instanceof Expr\BinaryOp\Coalesce => array_values(array_unique(
                array_merge($next($expr->left), $next($expr->right))
            )),
            $expr instanceof Expr\ArrayDimFetch => $this->elements($next($expr->var)),
            default => [],
        };
    }

    public function className(Node\Name $name, ClassInfo $class): string
    {
        return match ($name->toLowerString()) {
            'self', 'static' => $class->name,
            'parent' => $class->extends ?? $class->name,
            default => $name->toString(),
        };
    }

    private function local(string $name, ClassInfo $class, Node\Stmt\ClassMethod $method, int $depth): array
    {
        $types = [];
        foreach ($this->locals($class, $method)[$name] ?? [] as $source) {
            $types = array_merge($types, match (true) {
                is_string($source) => [$source],
                $source->getAttribute('impactElement') === $name
                    => $this->elements($this->resolve($source, $class, $method, $depth + 1)),
                default => $this->resolve($source, $class, $method, $depth + 1),
            });
        }
        return array_values(array_unique($types));
    }

    /** @return array<string, list<string|Expr>> */
    private function locals(ClassInfo $class, Node\Stmt\ClassMethod $method): array
    {
        $key = spl_object_id($method);
        if (isset($this->locals[$key])) {
            return $this->locals[$key];
        }
        $vars = [];
        $doc = (string)$method->getDocComment()?->getText();
        foreach ($method->params as $param) {
            $name = $param->var instanceof Expr\Variable ? (string)$param->var->name : '';
            $types = ClassRepository::nativeTypes($param->type);
            if (!$types && preg_match('/@param\s+(\S+)\s+\$' . preg_quote($name, '/') . '\b/', $doc, $m)) {
                $types = ($class->docTypes)($m[1]);
            }
            $vars[$name] = $types;
        }
        $documented = [];
        $nodes = (new NodeFinder())->find($method->stmts ?? [], static fn(Node $n) => true);
        foreach ($nodes as $node) {
            foreach ($node->getComments() as $comment) {
                if (preg_match('/@var\s+(\S+)\s+\$(\w+)/', $comment->getText(), $m)
                    || (preg_match('/@var\s+\$(\w+)\s+(\S+)/', $comment->getText(), $r) && $m = [$r[0], $r[2], $r[1]])
                ) {
                    $documented[$m[2]] = ($class->docTypes)($m[1]);
                }
            }
            if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
                $vars[$node->var->name][] = $node->expr;
            } elseif ($node instanceof Node\Stmt\Foreach_ && $node->valueVar instanceof Expr\Variable) {
                $list = clone $node->expr;
                $list->setAttribute('impactElement', $node->valueVar->name);
                $vars[$node->valueVar->name][] = $list;
            } elseif ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
                foreach ($node->params as $param) {
                    if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                        $vars[$param->var->name] = array_merge(
                            $vars[$param->var->name] ?? [], ClassRepository::nativeTypes($param->type)
                        );
                    }
                }
            }
        }
        return $this->locals[$key] = array_filter($documented) + $vars;
    }

    private function property(array $owners, string $name, int $depth): array
    {
        $types = [];
        foreach ($owners as $owner) {
            foreach ($this->classes->lineage($owner) as $ancestor) {
                $info = $this->classes->get($ancestor);
                if (!$info || (!isset($info->propertyTypes[$name]) && !isset($info->propertyAssigns[$name]))) {
                    continue;
                }
                $found = $info->propertyTypes[$name] ?? [];
                if (!$found) {
                    foreach ($info->propertyAssigns[$name] ?? [] as [$expr, $method]) {
                        $found = array_merge($found, $this->resolve($expr, $info, $info->methods[$method], $depth + 1));
                    }
                }
                if ($found) {
                    $types = array_merge($types, $found);
                    break;
                }
            }
        }
        return array_values(array_unique($types));
    }

    private function returnTypes(array $owners, string $method, array $args): array
    {
        // Object manager lookups, and PHPUnit doubles, return the class they are given.
        $arg = ($args[0] ?? null) instanceof Node\Arg ? $args[0]->value : null;
        if (in_array($method, ['get', 'create', 'createMock', 'createPartialMock', 'getObject', 'createStub'], true)
            && $arg instanceof Expr\ClassConstFetch && $arg->class instanceof Node\Name
            && $arg->name instanceof Node\Identifier && $arg->name->toLowerString() === 'class'
        ) {
            return [$arg->class->toString()];
        }
        $types = [];
        foreach ($owners as $owner) {
            // Generated factories have no source file.
            if ($method === 'create' && str_ends_with($owner, 'Factory') && !$this->classes->get($owner)) {
                $types[] = substr($owner, 0, -strlen('Factory'));
                continue;
            }
            $declaring = $this->classes->declaring($owner, $method);
            $node = $declaring?->methods[strtolower($method)];
            if (!$node) {
                continue;
            }
            $found = ClassRepository::nativeTypes($node->returnType);
            $doc = (string)$node->getDocComment()?->getText();
            if (preg_match('/@return\s+(\S+)/', $doc, $m)) {
                if ($m[1] === '$this') {
                    $found = [$owner];
                } elseif (!$found) {
                    $found = ($declaring->docTypes)($m[1]);
                }
            }
            foreach ($found as $type) {
                $types[] = in_array(strtolower($type), ['self', 'static'], true) ? $owner : $type;
            }
        }
        return array_values(array_unique($types));
    }

    private function elements(array $types): array
    {
        $result = [];
        foreach ($types as $type) {
            if (str_ends_with($type, '[]')) {
                $result[] = substr($type, 0, -2);
            }
        }
        return $result;
    }
}
