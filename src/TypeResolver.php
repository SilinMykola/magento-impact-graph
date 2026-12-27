<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Works out which classes an expression can hold, from declarations only. See ClassInfo for the expressions. */
final class TypeResolver
{
    private const MAX_DEPTH = 8;

    public function __construct(private readonly ClassRepository $classes)
    {
    }

    /** @return list<string> class names; "Foo[]" for a list of Foo */
    public function resolve(?array $expression, ClassInfo $class, string $method, int $depth = 0): array
    {
        if ($expression === null || $depth > self::MAX_DEPTH) {
            return [];
        }
        $next = fn(?array $e): array => $this->resolve($e, $class, $method, $depth + 1);
        return match ($expression[0]) {
            'type' => [$expression[1] === 'static' ? $class->name : $expression[1]],
            'var' => self::merge(array_map($next, $class->methods[$method]['vars'][$expression[1]] ?? [])),
            'property' => $this->property($next($expression[1]), $expression[2], $depth),
            'call' => $this->returnTypes($next($expression[1]), $expression[2]),
            'any' => self::merge(array_map($next, $expression[1])),
            'element' => $this->elements($next($expression[1])),
        };
    }

    private function property(array $owners, string $name, int $depth): array
    {
        $types = [];
        foreach ($owners as $owner) {
            foreach ($this->classes->lineage($owner) as $ancestor) {
                $info = $this->classes->get($ancestor);
                $found = $info?->propertyTypes[$name] ?? [];
                foreach ($found ? [] : $info?->propertyAssigns[$name] ?? [] as [$expression, $method]) {
                    $found = array_merge($found, $this->resolve($expression, $info, $method, $depth + 1));
                }
                if ($found) {
                    $types[] = array_map(static fn($type) => $type === 'static' ? $owner : $type, $found);
                    break;
                }
            }
        }
        return self::merge($types);
    }

    private function returnTypes(array $owners, string $method): array
    {
        $types = [];
        foreach ($owners as $owner) {
            // Generated factories have no source file.
            if ($method === 'create' && str_ends_with($owner, 'Factory') && !$this->classes->get($owner)) {
                $types[] = substr($owner, 0, -strlen('Factory'));
                continue;
            }
            $declaring = $this->classes->declaring($owner, $method);
            foreach ($declaring?->methods[strtolower($method)]['returns'] ?? [] as $type) {
                $types[] = $type === 'static' ? $owner : $type;
            }
        }
        return array_values(array_unique($types));
    }

    /** @param list<list<string>> $lists */
    private static function merge(array $lists): array
    {
        return array_values(array_unique(array_merge(...$lists)));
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
