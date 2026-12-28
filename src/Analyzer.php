<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Follows a change outwards, level by level. */
final class Analyzer
{
    public const DEFAULT_DEPTH = 2;
    /** Callers shown per method. More than this is reported, not hidden. */
    private const CALLER_LIMIT = 25;
    private const LIMITS = 'Static analysis: variable method names and event names '
        . 'built at runtime are not followed.';

    private readonly ClassRepository $classes;
    private ?Wiring $wiring = null;
    /** @var array<string, list<array>>|null */
    private ?array $preferencesByClass = null;
    private PluginOrder $order;
    private Graph $graph;

    public function __construct(private readonly Project $project)
    {
        $this->classes = new ClassRepository($project);
    }

    public function diff(string $base, int $depth = self::DEFAULT_DEPTH, ?CoverageReport $coverage = null): Graph
    {
        $git = new Git($this->project->root);
        $commit = $git->mergeBase($base);
        $detector = new ChangeDetector($this->project, $this->classes, $git);
        $changes = $detector->detect($commit);
        $graph = $this->analyze($changes, $depth, $detector->skipped);
        $graph->title = 'Changes since ' . substr($commit, 0, 10);
        if ($coverage) {
            (new EndToEndTests($coverage, $this->classes, $this->project, $git, $detector->before, $commit))->addTo($graph);
        }
        return $graph;
    }

    public function symbol(string $symbol, int $depth = self::DEFAULT_DEPTH, ?CoverageReport $coverage = null): Graph
    {
        [$class, $method] = explode('::', ltrim($symbol, '\\')) + [1 => null];
        $info = $this->classes->get($class) ?? throw new \InvalidArgumentException("Class not found: $class");
        $methods = array_map(static fn($m) => $m['name'], $info->methods);
        if ($method !== null) {
            $method = rtrim($method, '()');
            $methods = [$methods[strtolower($method)]
                ?? throw new \InvalidArgumentException("$class does not declare $method()")];
        }
        $changes = array_map(static fn($m) => ['type' => 'method', 'class' => $info->name, 'method' => $m, 'change' => 'changed'],
            array_filter(array_values($methods), static fn($m) => $method !== null || $m !== '__construct'));
        $graph = $this->analyze($changes, $depth);
        $graph->title = "Impact of $symbol";
        if ($coverage) {
            $git = new Git($this->project->root);
            $detector = new ChangeDetector($this->project, $this->classes, $git);
            $commit = null;
            try {
                $commit = $git->mergeBase('HEAD');
                $detector->detect($commit);
            } catch (\RuntimeException) {
                // Without git the current code is all there is.
            }
            (new EndToEndTests($coverage, $this->classes, $this->project, $git, $detector->before, $commit))->addTo($graph);
        }
        return $graph;
    }

    private function analyze(array $changes, int $depth, array $skipped = []): Graph
    {
        $this->graph = $graph = new Graph();
        $graph->skipped = $skipped;
        $this->wiring = Wiring::fromProject($this->project, $this->disabledModules($changes));
        $this->preferencesByClass = null;
        $this->order = new PluginOrder($this->classes, $this->wiring);
        $frontier = [];
        foreach ($changes as $change) {
            if ($change['type'] === 'method') {
                $id = $this->method($change['class'], $change['method'], 0, $change['change']);
                $frontier[$id] = [$change['class'], $change['method']];
            } elseif ($change['type'] === 'template') {
                $this->template($change['file'], 0, 1, $change['change']);
                $templates = true;
            } else {
                $this->declaration($change, $frontier);
            }
        }
        foreach ($frontier as $id => [$class, $method]) {
            if ($graph->nodes[$id]['level'] === 0) {
                $this->wiredTo($id, $class, $method);
            }
        }
        $finder = new CallFinder($this->project, $this->classes, $this->wiring);
        for ($level = 1; $level <= $depth && $frontier; $level++) {
            $next = [];
            foreach ($frontier as $id => [$class, $method]) {
                $this->spreadsTo($id, $class, $method, $level, $next);
            }
            // "new Foo" is not searched, so constructors have no callers except parent::__construct().
            $found = $finder->find($frontier);
            $shown = [];
            foreach ($found['calls'] as $call) {
                $test = Project::isTest($call['file']);
                $bucket = $call['target'] . ($test ? '|test' : '');
                $caller = $call['method'] === null ? $call['class'] : "{$call['class']}::{$call['method']}";
                if ($caller === $call['target']) {
                    continue;
                }
                if (!isset($shown[$bucket][$caller]) && count($shown[$bucket] ?? []) >= self::CALLER_LIMIT) {
                    $hidden[$bucket][$caller] = true;
                    continue;
                }
                $shown[$bucket][$caller] = true;
                if ($call['method'] === null) {
                    $this->template($caller, $level, $call['line']);
                } else {
                    $this->method($call['class'], $call['method'], $level, null, $test ? 'test' : null);
                    if (!$test && $graph->nodes[$caller]['level'] === $level) {
                        $next[$caller] = [$call['class'], $call['method']];
                    }
                }
                $graph->edge($call['target'], $caller, 'called by',
                    ['file' => $call['file'], 'line' => $call['line'], 'via' => $call['via'], 'certain' => $call['certain']]);
            }
            foreach ($found['unresolved'] as $target => $places) {
                $graph->unresolved[$target] = array_values(array_unique($places));
            }
            $frontier = $next;
        }
        foreach ($hidden ?? [] as $bucket => $callers) {
            [$target, $test] = explode('|', $bucket) + [1 => ''];
            $graph->warnings[] = "$target: " . count($callers) . ' more ' . ($test ? 'tests' : 'callers') . ' not shown';
        }
        foreach ($this->classes->parseErrors + $this->wiring->errors as $file => $error) {
            $graph->warnings[] = "$file could not be read: $error";
        }
        if (isset($templates)) {
            $graph->warnings[] = 'The graph does not follow what renders a changed template.';
        }
        $graph->warnings[] = self::LIMITS;
        $graph->check = (new Checklist($this->project))->build($graph);
        return $graph;
    }

    /** Changed code in a disabled module is analyzed as if the module were enabled. @return list<string> */
    private function disabledModules(array $changes): array
    {
        $disabled = array_diff_key($this->project->modules(), array_filter($this->project->moduleOrder()));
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

    /** What is attached to a changed method: plugins, preferences, observers of its events. */
    private function wiredTo(string $id, string $class, string $method): void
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

    /** Where Magento, not PHP code, runs an affected method: plugin targets and events. */
    private function spreadsTo(string $id, string $class, string $method, int $level, array &$next): void
    {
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

    private function declaration(array $change, array &$frontier): void
    {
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

    private function method(string $class, string $method, int $level, ?string $change = null, ?string $kind = null): string
    {
        $id = "$class::$method";
        $declaring = $this->classes->declaring($class, $method);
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
        $kind ??= isset($this->wiring->pluginTargets[$class]) && preg_match('/^(before|around|after)/', $method) ? 'plugin'
            : (isset($this->wiring->observerEvents[$class]) && $method === 'execute' ? 'observer' : 'method');
        $this->graph->node($id, $level, $kind, ['label' => "$method()", 'change' => $change,
            'file' => $declaring ? $this->project->relative($declaring->file) : null,
            'line' => $declaring?->methods[strtolower($method)]['start'],
            'entry' => array_values(array_unique($entry))] + $this->classData($class));
        return $id;
    }

    private function template(string $file, int $level, int $line, ?string $change = null): void
    {
        $this->graph->node($file, $level, 'template', ['label' => basename($file), 'context' => dirname($file),
            'file' => $change === 'removed' ? null : $file, 'line' => $line, 'change' => $change]);
    }

    private function classData(string $class): array
    {
        $info = $this->classes->get($class);
        $parts = explode('\\', $class);
        return ['label' => end($parts), 'context' => implode('\\', array_slice($parts, -2)), 'module' => implode('_', array_slice($parts, 0, 2)),
            'file' => $info ? $this->project->relative($info->file) : null, 'line' => $info?->line];
    }
}
