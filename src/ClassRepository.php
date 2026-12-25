<?php
declare(strict_types=1);

namespace ImpactGraph;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/** Parses classes on demand and answers questions about inheritance. */
final class ClassRepository
{
    private Parser $parser;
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
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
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
            $this->byFile[$file] = $this->parse((string)file_get_contents($file), $file);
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
            $ast = $this->parser->parse($code) ?? [];
        } catch (\PhpParser\Error $e) {
            $this->parseErrors[$this->project->relative($file)] = $e->getMessage();
            return [];
        }
        $resolver = new NameResolver();
        $ast = (new NodeTraverser($resolver))->traverse($ast);
        $context = $resolver->getNameContext();
        $docTypes = static function (string $doc) use ($context): array {
            $types = [];
            foreach (explode('|', trim($doc)) as $type) {
                $suffix = str_ends_with($type, '[]') ? '[]' : '';
                $type = ltrim(rtrim($type, '[]'), '?');
                if (preg_match('/^\\\\?[A-Za-z_]\w*(\\\\\w+)*$/', $type) && !self::isScalar($type)) {
                    $name = $type[0] === '\\'
                        ? substr($type, 1)
                        : (in_array(strtolower($type), ['self', 'static'], true)
                            ? strtolower($type)
                            : $context->getResolvedClassName(new Node\Name($type))->toString());
                    $types[] = $name . $suffix;
                }
            }
            return $types;
        };

        $result = [];
        foreach ((new NodeFinder())->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $node) {
            if (!isset($node->namespacedName)) {
                continue;
            }
            $extends = $node instanceof Node\Stmt\Class_ && $node->extends ? $node->extends->toString() : null;
            $parents = array_filter([$extends]);
            $interfaces = $node instanceof Node\Stmt\Interface_ ? $node->extends : ($node->implements ?? []);
            foreach ($interfaces as $name) {
                $parents[] = $name->toString();
            }
            foreach ($node->getTraitUses() as $use) {
                foreach ($use->traits as $trait) {
                    $parents[] = $trait->toString();
                }
            }
            $info = new ClassInfo(
                $node->namespacedName->toString(), $file, $node->getStartLine(), array_values($parents), $extends, $docTypes
            );
            $this->collectMembers($node, $info);
            $result[] = $info;
        }
        return $result;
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

    /** @return list<string> */
    public static function nativeTypes(?Node $type): array
    {
        return match (true) {
            $type instanceof Node\NullableType => self::nativeTypes($type->type),
            $type instanceof Node\UnionType, $type instanceof Node\IntersectionType
                => array_merge(...array_map(self::nativeTypes(...), $type->types)),
            $type instanceof Node\Name => [$type->toString()],
            default => [],
        };
    }

    private function collectMembers(Node\Stmt\ClassLike $node, ClassInfo $info): void
    {
        foreach ($node->getProperties() as $property) {
            $types = self::nativeTypes($property->type);
            if (!$types && preg_match('/@var\s+(\S+)/', (string)$property->getDocComment()?->getText(), $m)) {
                $types = ($info->docTypes)($m[1]);
            }
            foreach ($property->props as $prop) {
                $info->propertyTypes[$prop->name->toString()] = $types;
            }
        }
        foreach ($node->getMethods() as $method) {
            $info->methods[$method->name->toLowerString()] = $method;
            foreach ($method->params as $param) {
                if ($param->flags && $param->var instanceof Node\Expr\Variable) {
                    $info->propertyTypes[$param->var->name] = self::nativeTypes($param->type);
                }
            }
            foreach ((new NodeFinder())->findInstanceOf($method->stmts ?? [], Node\Expr\Assign::class) as $assign) {
                $var = $assign->var;
                if ($var instanceof Node\Expr\PropertyFetch && $var->name instanceof Node\Identifier
                    && $var->var instanceof Node\Expr\Variable && $var->var->name === 'this'
                ) {
                    $info->propertyAssigns[$var->name->toString()][] = [$assign->expr, $method->name->toLowerString()];
                }
            }
        }
    }

    private static function isScalar(string $type): bool
    {
        return in_array(strtolower($type), [
            'null', 'void', 'mixed', 'array', 'string', 'int', 'integer', 'float', 'double', 'bool', 'boolean',
            'false', 'true', 'object', 'callable', 'iterable', 'resource', 'never',
        ], true);
    }
}
