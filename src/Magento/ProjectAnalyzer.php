<?php
declare(strict_types=1);

namespace ImpactGraph\Magento;

use ImpactGraph\{ClassRepository, Graph};

/** A map of the whole project: every enabled module is one node, with everything that ties it to other modules. */
final class ProjectAnalyzer
{
    private const EXAMPLES = 5;

    private readonly ClassRepository $classes;
    private Graph $graph;
    private Wiring $wiring;
    /** @var array<string, string> directory => module */
    private array $directories = [];
    /** @var array<string, ?string> */
    private array $moduleOf = [];
    /** @var array<string, array{place: array, names: array<string, true>}> */
    private array $links = [];

    public function __construct(private readonly Project $project)
    {
        $this->classes = new ClassRepository($project);
    }

    public function project(): Graph
    {
        $this->graph = $graph = new Graph();
        $graph->view = 'project';
        $graph->title = 'Modules of ' . basename($this->project->root);
        $this->links = $this->moduleOf = [];
        $modules = $this->project->modules();
        $this->directories = array_flip($modules);
        $order = $this->project->moduleOrder();
        $disabled = array_diff_key($modules, array_filter($order));
        $sizes = array_fill_keys(array_keys($modules), 0);
        $dispatchers = $this->code($sizes);
        $this->xml($dispatchers);
        foreach (array_diff_key($modules, $disabled) as $module => $directory) {
            [$vendor] = explode('_', $module);
            $graph->node($module, 0, $vendor === 'Magento' ? 'core' : 'module', ['label' => $module, 'context' => $vendor, 'module' => $module,
                'file' => $this->project->relative("$directory/etc/module.xml"), 'line' => 1, 'entry' => ["{$sizes[$module]} classes"]]);
        }
        $undeclared = $this->undeclared($modules);
        foreach ($this->links as $key => ['place' => $place, 'names' => $names]) {
            [$from, $to, $relation] = explode('|', $key);
            if (!isset($graph->nodes[$from], $graph->nodes[$to])) {
                continue;
            }
            $shown = array_slice(array_keys($names), 0, self::EXAMPLES);
            $more = count($names) - count($shown);
            $graph->edge($from, $to, $relation, $place + ['count' => count($names),
                'note' => implode(', ', $shown) . ($more ? " and $more more" : ''), 'undeclared' => isset($undeclared[$from][$to]) && $relation === 'uses']);
        }
        foreach ($this->wiring->preferenceDeclarations as $for => $areas) {
            foreach (array_keys($areas) as $area) {
                $graph->conflict($this->wiring->preferenceConflict((string)$for, $area));
            }
        }
        if ($disabled) {
            $graph->warnings[] = (count($disabled) === 1 ? '1 disabled module is' : count($disabled) . ' disabled modules are') . ' not drawn: ' . implode(', ', array_keys($disabled));
        }
        $graph->warnings[] = 'Observers are linked to the modules that dispatch the event, if its name is written in the code.';
        return $graph;
    }

    /**
     * What the PHP code of a module uses from other modules.
     *
     * @param array<string, int> $sizes classes per module
     * @return array<string, array<string, true>> event => modules that dispatch it
     */
    private function code(array &$sizes): array
    {
        $dispatchers = [];
        foreach ($this->project->files() as $file) {
            $relative = $this->project->relative($file);
            if (!str_ends_with($file, '.php') || Project::isTest($relative) || !($module = $this->moduleOfFile($file))) {
                continue;
            }
            foreach ($this->classes->inFile(realpath($file) ?: $file) as $class) {
                $sizes[$module]++;
                foreach ($this->classes->references($class) as $name => $line) {
                    $this->link($module, $this->moduleOfClass($name), 'uses', $name, ['file' => $relative, 'line' => $line]);
                }
                foreach ($class->methods as $method) {
                    foreach ($method['calls'] as [$call, , , $argument]) {
                        if (strtolower($call) === 'dispatch' && $argument !== null) {
                            $dispatchers[strtolower($argument)][$module] = true;
                        }
                    }
                }
            }
        }
        return $dispatchers;
    }

    private function xml(array $dispatchers): void
    {
        $this->wiring = $wiring = Wiring::fromProject($this->project);
        foreach ($wiring->plugins as $target => $plugins) {
            foreach ($plugins as $plugin) {
                if (!$plugin['disabled'] && $plugin['module']) {
                    $this->link($plugin['module'], $this->moduleOfClass($wiring->base($target)), 'plugin on', $target, $plugin);
                }
            }
        }
        foreach ($wiring->preferences as $type => $preferences) {
            foreach ($preferences as $preference) {
                if ($preference['module']) {
                    $this->link($preference['module'], $this->moduleOfClass($preference['for']), 'preference for', $preference['for'], $preference);
                }
            }
        }
        foreach ($wiring->arguments as $receiver => $arguments) {
            foreach ($arguments as $argument) {
                if ($argument['module']) {
                    $this->link($argument['module'], $this->moduleOfClass($wiring->base($receiver)), 'configures', $receiver, $argument);
                    $value = $wiring->base($argument['value']);
                    str_contains($value, '\\') && $this->link($argument['module'], $this->moduleOfClass($value), 'configures', $value, $argument);
                }
            }
        }
        foreach ($wiring->virtualTypes as $name => $virtual) {
            if ($virtual['module']) {
                $this->link($virtual['module'], $this->moduleOfClass($wiring->base($name)), 'configures', $wiring->base($name), $virtual);
            }
        }
        foreach ($wiring->observers as $event => $observers) {
            foreach ($observers as $observer) {
                foreach ($observer['disabled'] || !$observer['module'] ? [] : array_keys($dispatchers[$event] ?? []) as $module) {
                    $this->link($observer['module'], $module, 'observes', $event, $observer);
                }
            }
        }
    }

    private function link(string $from, ?string $to, string $relation, string $name, array $place): void
    {
        if ($to !== null && $to !== $from) {
            $this->links["$from|$to|$relation"] ??= ['place' => ['file' => $place['file'], 'line' => $place['line']], 'names' => []];
            $this->links["$from|$to|$relation"]['names'][$name] = true;
        }
    }

    /** Modules whose code is used although composer.json does not name them. @return array<string, array<string, true>> */
    private function undeclared(array $modules): array
    {
        $packages = $requires = [];
        foreach ($modules as $module => $directory) {
            // Packages often keep the module in a subfolder, for example "src".
            for ($path = $directory, $i = 0; $i < 3 && str_starts_with($path, $this->project->root . '/'); $path = dirname($path), $i++) {
                $composer = is_file("$path/composer.json") && $path !== $this->project->root
                    ? json_decode((string)file_get_contents("$path/composer.json"), true) : null;
                if (is_array($composer) && isset($composer['name'])) {
                    $packages[$composer['name']][$module] = true;
                    $requires[$module] = ($composer['require'] ?? []) + ($composer['suggest'] ?? []) + [$composer['name'] => '*'];
                    break;
                }
            }
        }
        $result = [];
        foreach (array_keys($this->links) as $key) {
            [$from, $to, $relation] = explode('|', $key);
            if ($relation !== 'uses' || !isset($requires[$from])) {
                continue;
            }
            $declared = $known = false;
            foreach ($packages as $package => $contains) {
                if (isset($contains[$to])) {
                    $known = true;
                    $declared = $declared || isset($requires[$from][$package]);
                }
            }
            if ($known && !$declared) {
                $result[$from][$to] = true;
            }
        }
        return $result;
    }

    private function moduleOfClass(string $class): ?string
    {
        if (!array_key_exists($class, $this->moduleOf)) {
            $file = $this->classes->get($class)?->file;
            $this->moduleOf[$class] = $file ? $this->moduleOfFile($file) : null;
        }
        return $this->moduleOf[$class];
    }

    private function moduleOfFile(string $file): ?string
    {
        $file = $this->project->root . '/' . $this->project->relative($file);
        for ($path = dirname($file); strlen($path) > strlen($this->project->root); $path = dirname($path)) {
            if (isset($this->directories[$path])) {
                return $this->directories[$path];
            }
        }
        return null;
    }
}
