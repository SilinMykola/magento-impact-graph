<?php
declare(strict_types=1);

namespace ImpactGraph;

/**
 * The facts about one class that the graphs need. Plain data, so that it can be kept in the index.
 *
 * An expression is a small array: ['type', class], ['var', name], ['property', expression, name], ['call', expression, method],
 * ['any', expressions] or ['element', expression]. Null means that its type cannot be known.
 */
final class ClassInfo
{
    /**
     * @param list<string> $parents parent class, interfaces and traits
     * @param array<string, array> $methods lower-case name => [
     *     'name' => string, 'public' => bool, 'start' => int, 'end' => int,
     *     'params' => list of [class, line], for classes named in the signature
     *     'returns' => list of classes, "static" for the object itself
     *     'vars' => variable => list of expressions
     *     'calls' => list of [method, receiver expression, line, first argument if it is a string]
     *     'refs' => class => first line]
     * @param array<string, list<string>> $propertyTypes property => declared types
     * @param array<string, list<array>> $propertyAssigns property => [assigned expression, method]
     */
    public function __construct(
        public readonly string $name,
        public readonly string $file,
        public readonly int $line,
        public readonly array $parents,
        public readonly array $methods,
        public readonly array $propertyTypes,
        public readonly array $propertyAssigns,
        public readonly ?string $extends = null,
        public readonly bool $interface = false
    ) {
    }

    public static function fromArray(array $data, string $file): self
    {
        return new self($data[0], $file, $data[1], $data[2], $data[3], $data[4], $data[5], $data[6], $data[7]);
    }

    /** Without the file: where a class is does not belong to its content. */
    public function toArray(): array
    {
        return [$this->name, $this->line, $this->parents, $this->methods, $this->propertyTypes, $this->propertyAssigns,
            $this->extends, $this->interface];
    }

    public function methodAt(int $line): ?string
    {
        foreach ($this->methods as $method) {
            if ($line >= $method['start'] && $line <= $method['end']) {
                return $method['name'];
            }
        }
        return null;
    }
}
