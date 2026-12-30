<?php
declare(strict_types=1);

namespace ImpactGraph\Magento;

use ImpactGraph\{ClassRepository, Graph};

/** Plugins, preferences, observers, virtual types, cron jobs and Web API routes. */
final class Rules extends \ImpactGraph\Rules
{
    private readonly Wiring $wiring;
    private readonly PluginOrder $order;
    /** @var array<string, list<array>>|null */
    private ?array $preferencesByClass = null;
    /** @var array<string, array<string, string>>|null class => classes passed to it in di.xml */
    private ?array $configured = null;

    /** @param list<array> $changes see ChangeDetector::detect() */
    public function __construct(private readonly Project $magento, ClassRepository $classes, Graph $graph, array $changes)
    {
        parent::__construct($magento, $classes, $graph);
        $this->wiring = Wiring::fromProject($magento, $this->disabledModules($changes));
        $this->order = new PluginOrder($classes, $this->wiring);
    }

    public function errors(): array
    {
        return $this->wiring->errors;
    }

    protected function entryPoints(string $class, string $method): array
    {
        $entry = array_map(static fn($e) => "{$e['kind']}: {$e['label']}", $this->wiring->entryPoints[Wiring::key($class, $method)] ?? []);
        // Web API routes name the interface, not the class that runs.
        foreach ($this->preferencesTo($class) as $preference) {
            foreach ($this->wiring->entryPoints[Wiring::key($preference['for'], $method)] ?? [] as $e) {
                $entry[] = "{$e['kind']}: {$e['label']}";
            }
        }
        if (strtolower($method) === 'execute' && $this->classes->isA($class, 'Magento\Framework\App\ActionInterface')) {
            $entry[] = 'controller';
        }
        return $entry;
    }

    protected function kind(string $class, string $method): string
    {
        return isset($this->wiring->pluginTargets[$class]) && preg_match('/^(before|around|after)/', $method) ? 'plugin'
            : (isset($this->wiring->observerEvents[$class]) && $method === 'execute' ? 'observer' : 'method');
    }

    /** di.xml gives this caller the target, or maps the type to the target. */
    public function isCertain(?string $caller, string $receiver, string $target, string $method): bool
    {
        if ($caller !== null && $this->isGiven($caller, $receiver, $target, $method)) {
            return true;
        }
        foreach ($this->wiring->preferenceFor[$receiver] ?? [] as $implementation) {
            $implementation = $this->wiring->base($implementation);
            if ($this->classes->isA($implementation, $target)
                && $this->classes->declaring($implementation, $method)?->name === $target
            ) {
                return true;
            }
        }
        return false;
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

    /** Changed code in a disabled module is analyzed as if the module were enabled. @return list<string> */
    private function disabledModules(array $changes): array
    {
        $disabled = array_diff_key($this->magento->modules(), array_filter($this->magento->moduleOrder()));
        $result = [];
        foreach ($changes as $change) {
            $file = $change['file'] ?? $change['declaration']['file'] ?? $this->classes->get($change['class'] ?? '')?->file;
            foreach ($file ? $disabled : [] as $module => $directory) {
                if (str_starts_with($this->project->relative($file) . '/', $this->project->relative($directory) . '/')) {
                    $result[$module] = $module;
                }
            }
        }
        foreach ($result as $module) {
            $this->graph->warnings[] = "$module is disabled in app/etc/config.php. The graph shows it as enabled.";
        }
        return array_values($result);
    }

    /** Plugins, preferences and observers of its events. */
    public function attached(string $id, string $class, string $method): void
    {
        $this->graph->order($id, $class, $method, $this->order->of($class, $method));
        foreach ($this->classes->lineage($class) as $type) {
            foreach ($this->wiring->plugins[$type] ?? [] as $plugin) {
                foreach (['before', 'around', 'after'] as $kind) {
                    if ($plugin['disabled'] || !$this->classes->declaring($plugin['type'], $kind . $method)) {
                        continue;
                    }
                    $to = $this->method($plugin['type'], $kind . ucfirst($method), 1, null, 'plugin');
                    $this->graph->edge($id, $to, 'intercepted by', ['file' => $plugin['file'], 'line' => $plugin['line'],
                        'via' => $type === $class ? null : $type,
                        'note' => "$kind plugin, {$plugin['area']}, sortOrder " . ($plugin['sortOrder'] ?? '0 (not set)')]);
                }
            }
        }
        foreach ($this->preferencesTo($class) as $preference) {
            if ($this->classes->declaring($preference['for'], $method)) {
                $this->graph->node($preference['for'], 1, 'interface', $this->classData($preference['for']));
                $this->graph->edge($id, $preference['for'], 'implements by DI',
                    ['file' => $preference['file'], 'line' => $preference['line'], 'note' => $preference['area']]);
                $this->graph->conflict($this->wiring->preferenceConflict($preference['for'], $preference['area']));
            }
        }
        $this->injectedInto($id, $class, 1);
        foreach ($this->classes->get($class)?->methods[strtolower($method)]['calls'] ?? [] as [$name, , , $argument]) {
            if (strtolower($name) !== 'dispatch' || $argument === null) {
                continue;
            }
            $event = strtolower($argument);
            $this->graph->node("event:$event", 1, 'event', ['label' => $event, 'context' => 'event']);
            $this->graph->edge($id, "event:$event", 'dispatches');
            foreach ($this->wiring->observers[$event] ?? [] as $observer) {
                if (!$observer['disabled']) {
                    $to = $this->method($observer['type'], 'execute', 2, null, 'observer');
                    $this->graph->edge("event:$event", $to, 'observed by',
                        ['file' => $observer['file'], 'line' => $observer['line'], 'note' => $observer['area']]);
                }
            }
        }
    }

    /** Who receives a class or a virtual type through di.xml, also as part of another virtual type. */
    private function injectedInto(string $id, string $type, int $level, array $seen = []): void
    {
        if (isset($seen[$type])) {
            return;
        }
        $seen[$type] = true;
        foreach ($this->wiring->virtualTypes as $name => $virtual) {
            if ($virtual['type'] === $type) {
                $this->diType($name, $level);
                $this->graph->edge($id, $name, 'base of virtual type', ['file' => $virtual['file'], 'line' => $virtual['line'], 'note' => $virtual['area']]);
                $this->injectedInto($name, $name, $level + 1, $seen);
            }
        }
        foreach ($this->wiring->argumentsWith[$type] ?? [] as $argument) {
            $receiver = $argument['receiver'];
            $this->diType($receiver, $level);
            $this->graph->edge($id, $receiver, 'passed by di.xml to',
                ['file' => $argument['file'], 'line' => $argument['line'], 'note' => "argument {$argument['path']}, {$argument['area']}"]);
            if (isset($this->wiring->virtualTypes[$receiver])) {
                $this->injectedInto($receiver, $receiver, $level + 1, $seen);
            }
        }
    }

    private function diType(string $type, int $level): void
    {
        $virtual = $this->wiring->virtualTypes[$type] ?? null;
        $this->graph->node($type, $level, 'interface', $virtual
            ? ['label' => $type, 'context' => 'virtual type of ' . $this->wiring->base($type), 'file' => $virtual['file'], 'line' => $virtual['line']]
            : $this->classData($type));
    }

    /** Plugin targets and events. */
    public function spreadsTo(string $id, string $class, string $method, int $level): array
    {
        $next = [];
        if (preg_match('/^(before|around|after)(.+)$/', $method, $m)) {
            foreach ($this->pluginsIn($class) as $plugin) {
                $target = $this->classes->declaring($plugin['target'], $m[2]);
                if ($plugin['disabled'] || !$target) {
                    continue;
                }
                $name = $target->methods[strtolower($m[2])]['name'];
                $to = $this->method($plugin['target'], $name, $level);
                $this->graph->edge($id, $to, 'changes result of', ['file' => $plugin['file'], 'line' => $plugin['line'],
                    'note' => "{$m[1]} plugin, {$plugin['area']}"]);
                $this->graph->order($to, $plugin['target'], $name, $this->order->of($plugin['target'], $name));
                if ($this->graph->nodes[$to]['level'] === $level) {
                    $next[$to] = [$plugin['target'], $name];
                }
            }
        }
        if (strtolower($method) === 'execute') {
            foreach ($this->wiring->observerEvents[$class] ?? [] as $observer) {
                if ($observer['disabled']) {
                    continue;
                }
                $event = "event:{$observer['event']}";
                $this->graph->node($event, $level, 'event', ['label' => $observer['event'], 'context' => 'event']);
                $this->graph->edge($id, $event, 'runs on',
                    ['file' => $observer['file'], 'line' => $observer['line'], 'note' => $observer['area']]);
                $this->dispatchers($observer['event'], $level + 1);
            }
        }
        return $next;
    }

    private function dispatchers(string $event, int $level): void
    {
        foreach ($this->project->files() as $file) {
            if (!str_ends_with($file, '.php') || Project::isTest($this->project->relative($file))) {
                continue;
            }
            $code = (string)file_get_contents($file);
            foreach (stripos($code, $event) !== false ? $this->classes->inFile(realpath($file) ?: $file) : [] as $class) {
                foreach ($class->methods as $method) {
                    foreach ($method['calls'] as [$name, , $line, $argument]) {
                        if (strtolower($name) === 'dispatch' && $argument !== null && strtolower($argument) === $event) {
                            $to = $this->method($class->name, $method['name'], $level);
                            $this->graph->edge("event:$event", $to, 'dispatched by',
                                ['file' => $this->project->relative($file), 'line' => $line]);
                        }
                    }
                }
            }
        }
    }

    public function declaration(array $change): array
    {
        $frontier = [];
        $d = $change['declaration'];
        if ($d['class'] === '' && in_array($d['kind'], ['plugin', 'observer'], true)) {
            // An area or another module can change a declaration without repeating its class.
            $declared = ($d['kind'] === 'plugin' ? $this->wiring->plugins : $this->wiring->observers)[$d['target']] ?? [];
            $d['class'] = $declared["{$d['area']}/{$d['name']}"]['type'] ?? $declared["global/{$d['name']}"]['type'] ?? '';
        }
        $id = "{$d['file']} {$d['label']}";
        $this->graph->node($id, 0, 'xml', ['label' => $d['label'], 'context' => $d['file'], 'file' => $d['file'],
            'line' => $d['line'], 'change' => $change['change']]);
        $data = ['file' => $d['file'], 'line' => $d['line']];
        $link = function (string $class, string $method, string $relation) use ($id, $data, &$frontier): void {
            if ($info = $this->classes->declaring($class, $method)) {
                $name = $info->methods[strtolower($method)]['name'];
                $to = $this->method($class, $name, 1);
                $this->graph->edge($id, $to, $relation, $data);
                $frontier[$to] = [$class, $name];
                $this->graph->order($to, $class, $name, $this->order->of($class, $name));
            }
        };
        if ($d['kind'] === 'plugin') {
            foreach ($this->classes->lineage($d['class']) as $class) {
                foreach ($this->classes->get($class)?->methods ?? [] as $method) {
                    if (preg_match('/^(before|around|after)(.+)$/', $method['name'], $m)) {
                        $link($d['target'], $m[2], 'changes result of');
                    }
                }
            }
        } elseif ($d['kind'] === 'observer') {
            $this->graph->node("event:{$d['target']}", 1, 'event', ['label' => $d['target'], 'context' => 'event']);
            $this->graph->edge($id, "event:{$d['target']}", 'runs on', $data);
            if ($d['class'] !== '') {
                $link($d['class'], 'execute', 'declares');
            }
            $this->dispatchers($d['target'], 2);
        } elseif ($d['kind'] === 'argument' || $d['kind'] === 'virtual type') {
            $this->diType($d['target'], 1);
            $this->graph->edge($id, $d['target'], $d['kind'] === 'argument' ? 'changes arguments of' : 'declares', $data);
            if (isset($this->wiring->virtualTypes[$d['target']]) || $change['change'] === 'removed') {
                $this->injectedInto($d['target'], $d['target'], 2);
            }
        } elseif ($d['kind'] === 'preference') {
            $this->graph->node($d['target'], 1, 'interface', $this->classData($d['target']));
            $this->graph->edge($id, $d['target'], 'changes implementation of', $data);
            $this->graph->conflict($this->wiring->preferenceConflict($d['target'], $d['area'] ?? 'global'));
            $this->graph->warnings[] = "Every class that receives {$d['target']} gets the new implementation; they are not listed.";
        } else {
            $link($d['class'], $d['target'], 'runs');
        }
        return $frontier;
    }

    private function pluginsIn(string $class): array
    {
        $plugins = [];
        foreach ($this->wiring->pluginTargets as $type => $declarations) {
            // A plugin class can inherit the changed method.
            if ($type === $class || (str_contains($type, '\\') && $this->mayExtend($type, $class))) {
                $plugins = array_merge($plugins, $declarations);
            }
        }
        return $plugins;
    }

    /** Preferences whose implementation is the class or a virtual type of it. */
    private function preferencesTo(string $class): array
    {
        if ($this->preferencesByClass === null) {
            $this->preferencesByClass = [];
            foreach ($this->wiring->preferences as $implementation => $preferences) {
                $base = $this->wiring->base($implementation);
                $this->preferencesByClass[$base] = array_merge($this->preferencesByClass[$base] ?? [], $preferences);
            }
        }
        return $this->preferencesByClass[$class] ?? [];
    }

    private function mayExtend(string $type, string $class): bool
    {
        $info = $this->classes->get($type);
        return $info?->parents && $this->classes->isA($type, $class);
    }
}
