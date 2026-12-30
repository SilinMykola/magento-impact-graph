<?php
declare(strict_types=1);

namespace ImpactGraph\Magento;

use ImpactGraph\ClassRepository;

/** The order in which Magento runs the plugins of a method. Follows PluginListGenerator and Interceptor of the framework. */
final class PluginOrder
{
    /** @var array<string, array<string, array>> */
    private array $inherited = [];

    public function __construct(private readonly ClassRepository $classes, private readonly Wiring $wiring)
    {
    }

    /**
     * @return list<array{areas: list<string>, steps: list<array{name: ?string, plugin: ?string, kind: string, sortOrder: ?int, module: ?string}>}>
     *     Areas are listed when their order differs from "global". Empty if fewer than two plugins meet on the method.
     */
    public function of(string $class, string $method): array
    {
        $global = $this->steps($class, $method, 'global');
        $result = [['areas' => ['global'], 'steps' => $global]];
        $most = $this->plugins($global);
        foreach ($this->wiring->pluginAreas() as $area) {
            $steps = $this->steps($class, $method, $area);
            foreach ($result as $i => $variant) {
                if ($variant['steps'] === $steps) {
                    $result[$i]['areas'][] = $area;
                    continue 2;
                }
            }
            $result[] = ['areas' => [$area], 'steps' => $steps];
            $most = max($most, $this->plugins($steps));
        }
        $result[0]['areas'] = ['global'];
        return $most > 1 ? $result : [];
    }

    private function plugins(array $steps): int
    {
        return count(array_unique(array_filter(array_column($steps, 'name'))));
    }

    /** @return list<array> empty if no plugin listens */
    public function steps(string $class, string $method, string $area): array
    {
        $declaring = $this->classes->declaring($this->wiring->base($class), $method);
        if (!$declaring || !$declaring->methods[strtolower($method)]['public']) {
            return [];
        }
        $listeners = [];
        foreach ($this->inherited($class, $area) as $name => $plugin) {
            $kinds = [];
            foreach (['before', 'around', 'after'] as $kind) {
                $info = $this->classes->declaring($this->wiring->base($plugin['type']), $kind . $method);
                if ($info?->methods[strtolower($kind . $method)]['public'] ?? false) {
                    $kinds[$kind] = true;
                }
            }
            if ($kinds && !($plugin['disabled'] ?? false)) {
                $listeners[] = [$plugin, $name, $kinds];
            }
        }
        return $listeners ? $this->run($listeners) : [];
    }

    /** An "around" plugin wraps every plugin after it. "After" plugins that come before it, and its own, run outside. */
    private function run(array $listeners): array
    {
        $steps = $after = [];
        $step = static fn(array $plugin, string $name, string $kind): array
            => ['name' => $name, 'plugin' => $plugin['type'], 'kind' => $kind, 'sortOrder' => $plugin['sortOrder'], 'module' => $plugin['module'] ?? null];
        while ($listeners) {
            [$plugin, $name, $kinds] = array_shift($listeners);
            isset($kinds['before']) && $steps[] = $step($plugin, $name, 'before');
            isset($kinds['after']) && $after[] = $step($plugin, $name, 'after');
            if (isset($kinds['around'])) {
                return [...$steps, $step($plugin, $name, 'around, until $proceed()'), ...$this->run($listeners),
                    $step($plugin, $name, 'around, after $proceed()'), ...$after];
            }
        }
        return [...$steps, ['name' => null, 'plugin' => null, 'kind' => 'original method', 'sortOrder' => null, 'module' => null], ...$after];
    }

    /** @return array<string, array> plugins of the type and of everything it inherits from, sorted */
    private function inherited(string $type, string $area): array
    {
        if (isset($this->inherited[$area][$type])) {
            return $this->inherited[$area][$type];
        }
        $this->inherited[$area][$type] = [];
        $plugins = [];
        foreach ($this->parents($type) as $parent) {
            $plugins = array_replace_recursive($plugins, $this->inherited($parent, $area));
        }
        $plugins = array_replace_recursive($plugins, $this->wiring->pluginsIn($type, $area));
        $plugins = array_filter($plugins, static fn($p) => isset($p['type']));
        uasort($plugins, static fn($a, $b) => $a['sortOrder'] <=> $b['sortOrder']);
        return $this->inherited[$area][$type] = $plugins;
    }

    /** The parent class and the interfaces that it does not have. @return list<string> */
    private function parents(string $type): array
    {
        if (isset($this->wiring->virtualTypes[$type])) {
            return [$this->wiring->base($type)];
        }
        $info = $this->classes->get($type);
        if (!$info) {
            return [];
        }
        $inherited = $info->extends ? $this->classes->lineage($info->extends) : [];
        $interfaces = array_filter($this->classes->lineage($type), fn($name) => $name !== $type && !in_array($name, $inherited, true)
            && ($this->classes->get($name)->interface ?? true));
        return array_values(array_unique(array_filter([$info->extends, ...$interfaces])));
    }
}
