<?php
declare(strict_types=1);

namespace ImpactGraph;

use PhpParser\Node;

final class ClassInfo
{
    /** @var array<string, Node\Stmt\ClassMethod> lower-case name => node */
    public array $methods = [];
    /** @var array<string, list<string>> property => declared types */
    public array $propertyTypes = [];
    /** @var array<string, list<array{Node\Expr, string}>> property => [assigned expression, method] */
    public array $propertyAssigns = [];

    /**
     * @param list<string> $parents parent class, interfaces and traits
     * @param \Closure(string): list<string> $docTypes resolves a doc type string against the file's imports
     */
    public function __construct(
        public readonly string $name,
        public readonly string $file,
        public readonly int $line,
        public readonly array $parents,
        public readonly ?string $extends,
        public readonly \Closure $docTypes
    ) {
    }

    public function methodAt(int $line): ?string
    {
        foreach ($this->methods as $method) {
            if ($line >= $method->getStartLine() && $line <= $method->getEndLine()) {
                return $method->name->toString();
            }
        }
        return null;
    }
}
