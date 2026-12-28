<?php
declare(strict_types=1);

namespace ImpactGraph;

/** What a platform connects outside PHP code. The engine follows calls, the rules add the rest to the graph. */
abstract class Rules
{
    public function __construct(
        protected readonly Project $project,
        protected readonly ClassRepository $classes,
        protected readonly Graph $graph
    ) {
    }

    /** Adds what is attached to a changed method, for example code that runs before or after it. */
    abstract public function attached(string $id, string $class, string $method): void;

    /**
     * Adds what the platform, not PHP code, makes depend on an affected method.
     *
     * @return array<string, array{string, string}> methods to follow further: id => [class, method]
     */
    abstract public function spreadsTo(string $id, string $class, string $method, int $level): array;

    /**
     * Adds a changed declaration, see Project::declarations().
     *
     * @return array<string, array{string, string}> methods to follow further: id => [class, method]
     */
    abstract public function declaration(array $change): array;

    /** Is a call on the type $receiver known to run $target::$method, a class of that type? $caller is null in a template. */
    abstract public function isCertain(?string $caller, string $receiver, string $target, string $method): bool;

    /** @return list<string> how the platform starts a method */
    abstract protected function entryPoints(string $class, string $method): array;

    /** @return string kind of box in the graph */
    abstract protected function kind(string $class, string $method): string;

    /** @return array<string, string> file that could not be read => reason */
    abstract public function errors(): array;

    /** Adds a method to the graph. @return string its id */
    public function method(string $class, string $method, int $level, ?string $change = null, ?string $kind = null): string
    {
        $id = "$class::$method";
        $declaring = $this->classes->declaring($class, $method);
        $kind ??= $this->kind($class, $method);
        $this->graph->node($id, $level, $kind, ['label' => "$method()", 'change' => $change,
            'file' => $declaring ? $this->project->relative($declaring->file) : null,
            'line' => $declaring?->methods[strtolower($method)]['start'],
            'entry' => array_values(array_unique($this->entryPoints($class, $method)))] + $this->classData($class));
        return $id;
    }

    protected function classData(string $class): array
    {
        $info = $this->classes->get($class);
        $parts = explode('\\', $class);
        return ['label' => end($parts), 'context' => implode('\\', array_slice($parts, -2)), 'module' => implode('_', array_slice($parts, 0, 2)),
            'file' => $info ? $this->project->relative($info->file) : null, 'line' => $info?->line];
    }
}
