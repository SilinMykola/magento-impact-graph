<?php
declare(strict_types=1);

namespace ImpactGraph;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/** Reads PHP source into ClassInfo. */
final class SourceReader
{
    /** Change it when ClassInfo or the way it is filled changes: the index is then built again. */
    public const FORMAT = 6;

    private const MAX_DEPTH = 8;
    private const NOT_CLASSES = [
        'null', 'void', 'mixed', 'array', 'string', 'int', 'integer', 'float', 'double', 'bool', 'boolean',
        'false', 'true', 'object', 'callable', 'iterable', 'resource', 'never',
    ];
    /** These return the class they are given: object manager lookups and PHPUnit doubles. */
    private const LOOKUPS = ['get', 'create', 'createMock', 'createPartialMock', 'getObject', 'createStub'];

    private readonly Parser $parser;
    private readonly NodeFinder $finder;
    private string $namespace = '';
    /** @var array<string, string> */
    private array $imports = [];
    private string $class = '';
    private ?string $parent = null;

    public function __construct()
    {
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
        $this->finder = new NodeFinder();
    }

    /**
     * @return list<ClassInfo>
     * @throws \PhpParser\Error
     */
    public function read(string $code, string $file): array
    {
        $ast = (new NodeTraverser(new NameResolver()))->traverse($this->parser->parse($code) ?? []);
        $this->readImports($ast);
        $result = [];
        foreach ($this->finder->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $node) {
            if (isset($node->namespacedName)) {
                $result[] = $this->readClass($node, $file);
            }
        }
        return $result;
    }

    private function readClass(Node\Stmt\ClassLike $node, string $file): ClassInfo
    {
        $this->class = $node->namespacedName->toString();
        $this->parent = $node instanceof Node\Stmt\Class_ && $node->extends ? $node->extends->toString() : null;
        $parents = array_filter([$this->parent]);
        foreach ($node instanceof Node\Stmt\Interface_ ? $node->extends : ($node->implements ?? []) as $name) {
            $parents[] = $name->toString();
        }
        foreach ($node->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                $parents[] = $trait->toString();
            }
        }
        $types = $assigns = $methods = [];
        foreach ($node->getProperties() as $property) {
            $declared = $this->nativeTypes($property->type);
            if (!$declared && preg_match('/@var\s+(\S+)/', (string)$property->getDocComment()?->getText(), $m)) {
                $declared = $this->docTypes($m[1]);
            }
            foreach ($property->props as $prop) {
                $types[$prop->name->toString()] = $declared;
            }
        }
        foreach ($node->getMethods() as $method) {
            foreach ($method->params as $param) {
                if ($param->flags && $param->var instanceof Expr\Variable) {
                    $types[$param->var->name] = $this->nativeTypes($param->type);
                }
            }
            $methods[$method->name->toLowerString()] = $this->readMethod($method, $assigns);
        }
        return new ClassInfo($this->class, $file, $node->getStartLine(), array_values($parents), $methods, $types, $assigns,
            $this->parent, $node instanceof Node\Stmt\Interface_);
    }

    private function readMethod(Node\Stmt\ClassMethod $method, array &$assigns): array
    {
        $doc = (string)$method->getDocComment()?->getText();
        $params = $vars = $documented = $calls = $refs = [];
        foreach ($method->params as $param) {
            $name = $param->var instanceof Expr\Variable ? (string)$param->var->name : '';
            $types = $this->nativeTypes($param->type);
            foreach ($types as $type) {
                $params[] = [$type, $param->getStartLine(), $name];
                $refs[$type] ??= $param->getStartLine();
            }
            if (!$types && preg_match('/@param\s+(\S+)\s+\$' . preg_quote($name, '/') . '\b/', $doc, $m)) {
                $types = $this->docTypes($m[1]);
                foreach ($types as $type) {
                    $params[] = [rtrim($type, '[]'), $param->getStartLine(), $name];
                }
            }
            $vars[$name] = array_map(static fn($t) => ['type', $t], $types);
        }
        $returns = $this->nativeTypes($method->returnType);
        foreach (array_diff($returns, ['static']) as $type) {
            $refs[$type] ??= $method->getStartLine();
        }
        if (preg_match('/@return\s+(\S+)/', $doc, $m)) {
            $returns = $m[1] === '$this' ? ['static'] : ($returns ?: $this->docTypes($m[1]));
        }
        foreach ($this->finder->find($method->stmts ?? [], static fn() => true) as $node) {
            foreach ($node->getComments() as $comment) {
                if (preg_match('/@var\s+(\S+)\s+\$(\w+)/', $comment->getText(), $m)
                    || (preg_match('/@var\s+\$(\w+)\s+(\S+)/', $comment->getText(), $r) && $m = [$r[0], $r[2], $r[1]])
                ) {
                    $documented[$m[2]] = array_map(static fn($t) => ['type', $t], $this->docTypes($m[1]));
                }
            }
            if ($node instanceof Node\Stmt\ClassLike) {
                // Calls in an anonymous class belong to this method, but its $this is another object.
                foreach ($this->finder->find($node->stmts, static fn(Node $n) => $n instanceof Expr\Variable && $n->name === 'this') as $other) {
                    $other->setAttribute('other', true);
                }
            } elseif ($node instanceof Expr\Assign) {
                $this->readAssign($node, $method->name->toLowerString(), $vars, $assigns);
            } elseif ($node instanceof Node\Stmt\Foreach_ && $node->valueVar instanceof Expr\Variable && is_string($node->valueVar->name)) {
                $vars[$node->valueVar->name][] = ['element', $this->expression($node->expr)];
            } elseif ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
                foreach ($node->params as $param) {
                    if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                        foreach ($this->nativeTypes($param->type) as $type) {
                            $vars[$param->var->name][] = ['type', $type];
                        }
                    }
                }
            } elseif ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall) {
                if ($node->name instanceof Node\Identifier) {
                    $argument = ($node->args[0] ?? null) instanceof Node\Arg ? $node->args[0]->value : null;
                    $calls[] = [$node->name->toString(), $this->receiver($node, 0), $node->getStartLine(),
                        $argument instanceof Node\Scalar\String_ ? $argument->value : null];
                    if ($argument && $node->name->toLowerString() === 'dispatch') {
                        $calls[array_key_last($calls)][] = [$this->expression($argument), $this->eventName($node->args[1] ?? null)];
                    }
                }
            } elseif ($node instanceof Expr\FuncCall && $node->name instanceof Expr && $object = $this->expression($node->name)) {
                $calls[] = ['()', $object, $node->getStartLine(), null];
            }
            if (($node instanceof Expr\New_ || $node instanceof Expr\StaticCall || $node instanceof Expr\ClassConstFetch)
                && $node->class instanceof Node\Name && !$node->class->isSpecialClassName()
            ) {
                $refs[$node->class->toString()] ??= $node->getStartLine();
            }
        }
        return ['name' => $method->name->toString(), 'public' => $method->isPublic(), 'start' => $method->getStartLine(), 'end' => $method->getEndLine(),
            'params' => $params, 'returns' => $returns, 'vars' => array_filter(array_filter($documented) + $vars),
            'calls' => $calls, 'refs' => $refs];
    }

    private function readAssign(Expr\Assign $node, string $method, array &$vars, array &$assigns): void
    {
        $to = $node->var;
        if ($to instanceof Expr\Variable && is_string($to->name)) {
            $vars[$to->name][] = $this->expression($node->expr);
        } elseif ($to instanceof Expr\PropertyFetch && $to->name instanceof Node\Identifier
            && $to->var instanceof Expr\Variable && $to->var->name === 'this' && !$to->var->hasAttribute('other')
        ) {
            $assigns[$to->name->toString()][] = [$this->expression($node->expr), $method];
        }
    }

    private function expression(Expr $e, int $depth = 0): ?array
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }
        $next = fn(Expr $inner): ?array => $this->expression($inner, $depth + 1);
        return match (true) {
            $e instanceof Expr\Variable && $e->name === 'this' => $e->hasAttribute('other') ? null : ['type', $this->class],
            $e instanceof Expr\Variable && is_string($e->name) => ['var', $e->name],
            ($e instanceof Expr\PropertyFetch || $e instanceof Expr\NullsafePropertyFetch) && $e->name instanceof Node\Identifier
                => ['property', $next($e->var), $e->name->toString()],
            $e instanceof Expr\New_ && $e->class instanceof Node\Name => ['type', $this->className($e->class)],
            ($e instanceof Expr\MethodCall || $e instanceof Expr\NullsafeMethodCall || $e instanceof Expr\StaticCall)
                && $e->name instanceof Node\Identifier => $this->call($e, $depth),
            $e instanceof Expr\Clone_, $e instanceof Expr\Assign => $next($e->expr),
            $e instanceof Expr\Ternary => ['any', [$next($e->if ?? $e->cond), $next($e->else)]],
            $e instanceof Expr\BinaryOp\Coalesce => ['any', [$next($e->left), $next($e->right)]],
            $e instanceof Expr\ArrayDimFetch => ['element', $next($e->var)],
            default => null,
        };
    }

    /** @return array{string, string}|string|false|null text, [class, constant], false for another expression, or null without an argument */
    private function eventName(?Node $argument): array|string|false|null
    {
        $name = $argument instanceof Node\Arg ? $argument->value : $argument;
        return match (true) {
            $name === null => null,
            $name instanceof Node\Scalar\String_ => $name->value,
            $name instanceof Expr\ClassConstFetch && $name->class instanceof Node\Name && $name->name instanceof Node\Identifier
                => [$this->className($name->class), $name->name->toString()],
            default => false,
        };
    }

    private function call(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $e, int $depth): array
    {
        $argument = ($e->args[0] ?? null) instanceof Node\Arg ? $e->args[0]->value : null;
        if (in_array($e->name->toString(), self::LOOKUPS, true) && $argument instanceof Expr\ClassConstFetch
            && $argument->class instanceof Node\Name && $argument->name instanceof Node\Identifier
            && $argument->name->toLowerString() === 'class'
        ) {
            return ['type', $this->className($argument->class)];
        }
        return ['call', $this->receiver($e, $depth + 1), $e->name->toString()];
    }

    private function receiver(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $e, int $depth): ?array
    {
        if ($e instanceof Expr\StaticCall) {
            return $e->class instanceof Node\Name ? ['type', $this->className($e->class)] : null;
        }
        return $this->expression($e->var, $depth);
    }

    private function className(Node\Name $name): string
    {
        return match ($name->toLowerString()) {
            'self', 'static' => $this->class,
            'parent' => $this->parent ?? $this->class,
            default => $name->toString(),
        };
    }

    /** @return list<string> */
    private function nativeTypes(?Node $type): array
    {
        return match (true) {
            $type instanceof Node\NullableType => $this->nativeTypes($type->type),
            $type instanceof Node\UnionType, $type instanceof Node\IntersectionType
                => array_merge(...array_map($this->nativeTypes(...), $type->types)),
            $type instanceof Node\Name => [$type->toLowerString() === 'static' ? 'static' : $this->className($type)],
            default => [],
        };
    }

    /** @return list<string> class names in a doc comment type such as "Foo|Bar[]|null" */
    private function docTypes(string $doc): array
    {
        $types = [];
        foreach (explode('|', trim($doc)) as $type) {
            $suffix = str_ends_with($type, '[]') ? '[]' : '';
            $type = ltrim(rtrim($type, '[]'), '?');
            if (preg_match('/^\\\\?[A-Za-z_]\w*(\\\\\w+)*$/', $type) && !in_array(strtolower($type), self::NOT_CLASSES, true)) {
                $types[] = $this->docClass($type) . $suffix;
            }
        }
        return $types;
    }

    private function docClass(string $type): string
    {
        if ($type[0] === '\\') {
            return substr($type, 1);
        }
        if (in_array(strtolower($type), ['self', 'static'], true)) {
            // In a comment "self" often means the same as "$this".
            return 'static';
        }
        if (strtolower($type) === 'parent') {
            return $this->parent ?? $this->class;
        }
        [$first, $rest] = explode('\\', $type, 2) + [1 => null];
        $import = $this->imports[strtolower($first)] ?? null;
        if ($import !== null) {
            return $rest === null ? $import : "$import\\$rest";
        }
        return $this->namespace === '' ? $type : "$this->namespace\\$type";
    }

    /** @param array<Node> $ast */
    private function readImports(array $ast): void
    {
        $this->namespace = '';
        $this->imports = [];
        $statements = $this->finder->find($ast, static fn(Node $n) =>
            $n instanceof Node\Stmt\Namespace_ || $n instanceof Node\Stmt\Use_ || $n instanceof Node\Stmt\GroupUse);
        foreach ($statements as $node) {
            if ($node instanceof Node\Stmt\Namespace_) {
                $this->namespace = (string)$node->name;
                continue;
            }
            $prefix = $node instanceof Node\Stmt\GroupUse ? $node->prefix . '\\' : '';
            foreach ($node->uses as $use) {
                if (in_array(Node\Stmt\Use_::TYPE_NORMAL, [$node->type, $use->type], true)) {
                    $this->imports[$use->getAlias()->toLowerString()] = $prefix . $use->name;
                }
            }
        }
    }
}
