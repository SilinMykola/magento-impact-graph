<?php
declare(strict_types=1);

namespace ImpactGraph;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/** Draws one module: what starts it, how its classes work together and which modules it needs. */
final class ModuleAnalyzer
{
    /** Bigger modules are drawn by folder. */
    public const CLASS_LIMIT = 80;
    private const MAX_STEPS = 4;
    private const XML_KINDS = ['routes', 'module', 'acl', 'config'];

    private readonly ClassRepository $classes;
    private Wiring $wiring;
    private Graph $graph;
    private string $prefix;
    /** @var array<string, ClassInfo> */
    private array $own = [];
    /** @var array<string, string> class => node */
    private array $nodeOf = [];
    /** Draw by folder, and starts by kind */
    private bool $grouped = false;
    /** @var array<string, array<string, true>> */
    private array $groupedStarts = [];
    /** @var array<string, true>|null */
    private ?array $modules = null;

    public function __construct(private readonly Project $project)
    {
        $this->classes = new ClassRepository($project);
    }

    /** @param string|null $folder draw the classes of this folder one by one, for example "Model/Product" */
    public function module(string $module, ?string $folder = null): Graph
    {
        $dir = $this->project->modules()[$module] ?? null;
        if ($dir === null) {
            throw new \InvalidArgumentException("Module not found: $module");
        }
        $this->wiring = Wiring::fromProject($this->project);
        $this->graph = $graph = new Graph();
        $graph->view = 'module';
        $graph->title = $module . ($folder ? " / $folder" : '');
        $this->prefix = str_replace('_', '\\', $module) . '\\';
        $this->own = $this->nodeOf = [];
        foreach ($this->project->files() as $file) {
            if (str_ends_with($file, '.php') && str_starts_with($file, "$dir/") && !Project::isTest(substr($file, strlen($dir)))) {
                foreach ($this->classes->inFile(realpath($file) ?: $file) as $class) {
                    $this->own[$class->name] = $class;
                }
            }
        }
        if (!$this->own) {
            throw new \InvalidArgumentException("$module has no PHP classes");
        }
        $this->group($folder);
        $this->starts($dir);
        $this->usedByOthers();
        foreach ($this->groupedStarts as $id => $members) {
            $graph->nodes[$id]['context'] = count($members) . ' in total';
        }
        $this->connections();
        $this->place($folder);
        return $graph;
    }

    private function group(?string $folder): void
    {
        $large = count($this->own) > self::CLASS_LIMIT;
        $this->grouped = $large && !$folder;
        $this->groupedStarts = [];
        $wanted = $folder ? $this->prefix . trim(strtr($folder, '/', '\\'), '\\') . '\\' : null;
        $sizes = [];
        foreach ($this->own as $name => $class) {
            $relative = substr($name, strlen($this->prefix));
            $open = $wanted ? str_starts_with($name, $wanted) : !$large;
            $parts = explode('\\', $relative);
            $group = count($parts) > 1 ? implode('\\', array_slice($parts, 0, min(2, count($parts) - 1))) : $relative;
            $this->nodeOf[$name] = $open || count($parts) === 1 ? $name : "$this->prefix$group\\*";
            $sizes[$this->nodeOf[$name]] = ($sizes[$this->nodeOf[$name]] ?? 0) + 1;
        }
        if ($wanted && !in_array(true, array_map(static fn($n) => str_starts_with($n, $wanted), array_keys($this->own)), true)) {
            throw new \InvalidArgumentException("No classes in folder $folder");
        }
        foreach ($sizes as $id => $size) {
            $class = $this->own[$id] ?? null;
            $this->graph->node($id, -1, $class ? $this->role($id) : 'folder', $class
                ? ['label' => $this->short($id), 'context' => $this->folder($id),
                    'file' => $this->project->relative($class->file), 'line' => $class->line]
                : ['label' => substr($id, strlen($this->prefix)), 'context' => $size === 1 ? '1 class' : "$size classes"]);
        }
        if ($large && !$folder) {
            $this->graph->warnings[] = count($this->own) . ' classes, so they are grouped by folder. '
                . 'Name a folder to see its classes, for example: ' . strtr($this->busiestFolder($sizes), '\\', '/');
        }
    }

    /** Everything that makes Magento run the module: events, plugins, routes, cron, controllers, layout and other XML. */
    private function starts(string $dir): void
    {
        $graph = $this->graph;
        foreach ($this->own as $name => $class) {
            foreach ($this->wiring->observerEvents[$name] ?? [] as $o) {
                if (!$o['disabled']) {
                    $this->start("event:{$o['event']}", 'event', $o['event'], 'event', $name, 'runs', $o, $o['area']);
                }
            }
            foreach ($this->wiring->pluginTargets[$name] ?? [] as $plugin) {
                if ($plugin['disabled']) {
                    continue;
                }
                foreach ($this->pluginMethods($name) as [$kind, $method]) {
                    $note = "$kind plugin, {$plugin['area']}" . ($plugin['sortOrder'] === null ? '' : ", sortOrder {$plugin['sortOrder']}");
                    if (isset($this->own[$plugin['target']])) {
                        $this->link($plugin['target'], $name, 'intercepted by', $plugin, "$method(), $note");
                    } else {
                        $this->start("{$plugin['target']}::$method", 'target', "$method()", $this->short($plugin['target'], 2),
                            $name, 'intercepted by', $plugin, $note);
                    }
                }
            }
            foreach ($this->wiring->preferences[$name] ?? [] as $preference) {
                if (!isset($this->own[$preference['for']])) {
                    $this->start($preference['for'], 'interface', $this->short($preference['for']), $this->folder($preference['for']),
                        $name, 'replaced by DI with', $preference, $preference['area']);
                } else {
                    $this->link($preference['for'], $name, 'implemented by', $preference, $preference['area']);
                }
            }
            foreach ($this->wiring->plugins[$name] ?? [] as $plugin) {
                if (!$plugin['disabled'] && !isset($this->own[$plugin['type']])) {
                    $this->start($plugin['type'], 'plugin', $this->short($plugin['type']), $this->moduleOf($plugin['type']),
                        $name, 'intercepts', $plugin, 'plugin of another module, ' . $plugin['area']);
                }
            }
            if ($this->classes->isA($name, 'Magento\Framework\App\ActionInterface') && isset($class->methods['execute'])) {
                $path = strtolower(strtr(preg_replace('/^Controller\\\\/', '', substr($name, strlen($this->prefix))), '\\', '/'));
                $this->start("controller:$name", 'route', $path, 'controller', $name, 'runs', ['file' => null, 'line' => null]);
            }
            if ($this->classes->isA($name, 'Symfony\Component\Console\Command\Command')) {
                $this->start("cli:$name", 'route', 'bin/magento', 'console command', $name, 'runs', ['file' => null, 'line' => null]);
            }
            foreach (['Magento\Framework\Setup\Patch\DataPatchInterface', 'Magento\Framework\Setup\Patch\SchemaPatchInterface'] as $patch) {
                if ($this->classes->isA($name, $patch)) {
                    $this->start('setup:upgrade', 'route', 'setup:upgrade', 'bin/magento', $name, 'runs', ['file' => null, 'line' => null]);
                }
            }
        }
        foreach ($this->wiring->entryPoints as $service => $entries) {
            [$name] = explode('::', $service);
            foreach (isset($this->own[$name]) ? $entries : [] as $e) {
                $this->start("{$e['kind']}:{$e['label']}", 'route', $e['label'], $e['kind'] === 'cron' ? 'cron job' : 'Web API', $name, 'runs', $e);
            }
        }
        // Layout, UI components, queues, indexers and DI arguments all name classes in the same way: as text.
        $quoted = '/(?<![\w\\\\])\\\\?(' . preg_quote($this->prefix, '/') . '[\w\\\\]+)/';
        foreach ($this->project->files() as $file) {
            $kind = basename($file, '.xml');
            $relative = $this->project->relative($file);
            if (!str_ends_with($file, '.xml') || in_array($kind, ['events', 'crontab', 'webapi', ...self::XML_KINDS], true) || Project::isTest($relative)) {
                continue;
            }
            $code = (string)file_get_contents($file);
            if (!str_contains($code, $this->prefix)) {
                continue;
            }
            if ($kind === 'di') {
                $this->diArguments($code, $relative);
                continue;
            }
            $code = preg_replace_callback('/<!--.*?-->/s', static fn($m) => preg_replace('/[^\n]/', ' ', $m[0]), $code);
            preg_match_all($quoted, $code, $found, PREG_OFFSET_CAPTURE);
            $owner = str_starts_with($file, "$dir/") ? null : $this->moduleOfFile($file);
            foreach ($found[1] as [$name, $offset]) {
                if (isset($this->own[$name]) && $owner) {
                    $this->start("used by:$owner", 'module', $owner, 'another module', $name, 'uses',
                        ['file' => $relative, 'line' => substr_count($code, "\n", 0, $offset) + 1]);
                } elseif (isset($this->own[$name])) {
                    $type = match (true) {
                        str_contains($relative, '/layout/') => 'layout',
                        str_contains($relative, '/ui_component/') => 'UI component',
                        default => 'XML',
                    };
                    $this->start("xml:$relative", 'xml', $type === 'XML' ? "$kind.xml" : $kind, $type, $name, 'uses',
                        ['file' => $relative, 'line' => substr_count($code, "\n", 0, $offset) + 1]);
                }
            }
        }
        foreach (glob("$dir/etc/*.graphqls") ?: [] as $file) {
            $code = (string)file_get_contents($file);
            preg_match_all('/@resolver\(\s*class:\s*"([^"]+)"/', $code, $found, PREG_OFFSET_CAPTURE);
            foreach ($found[1] as [$name, $offset]) {
                $name = ltrim(str_replace('\\\\', '\\', $name), '\\');
                if (isset($this->own[$name])) {
                    $this->start('graphql', 'route', 'GraphQL', basename($file), $name, 'resolved by',
                        ['file' => $this->project->relative($file), 'line' => substr_count($code, "\n", 0, $offset) + 1]);
                }
            }
        }
    }

    private function diArguments(string $xml, string $file): void
    {
        $document = new \DOMDocument();
        if (!@$document->loadXML($xml, LIBXML_NONET)) {
            return;
        }
        $xpath = new \DOMXPath($document);
        foreach ($xpath->query('/config/type[arguments] | /config/virtualType') as $type) {
            $receiver = ltrim($type->getAttribute('name'), '\\');
            $names = [];
            foreach ($xpath->query('.//arguments//*[not(*)]', $type) as $value) {
                $names[] = [ltrim(trim($value->textContent), '\\'), $value->getLineNo()];
            }
            if ($type->hasAttribute('type')) {
                $names[] = [ltrim($type->getAttribute('type'), '\\'), $type->getLineNo()];
            }
            foreach ($names as [$name, $line]) {
                $name = preg_replace('/\\\\(Proxy|Interceptor)$/', '', $name);
                if (!isset($this->own[$name]) || $name === $receiver) {
                    continue;
                }
                $place = ['file' => $file, 'line' => $line];
                if (isset($this->own[$receiver])) {
                    $this->link($receiver, $name, 'uses', $place, 'argument in di.xml');
                } else {
                    $this->start($receiver, 'interface', $this->short($receiver), $this->folder($receiver) ?: 'virtual type', $name, 'receives in di.xml', $place);
                }
            }
        }
    }

    private function usedByOthers(): void
    {
        foreach ($this->project->files() as $file) {
            if (!str_ends_with($file, '.php') || Project::isTest($relative = $this->project->relative($file))) {
                continue;
            }
            $code = (string)file_get_contents($file);
            if (!str_contains($code, $this->prefix)) {
                continue;
            }
            foreach ($this->classes->inFile(realpath($file) ?: $file) as $class) {
                if (isset($this->own[$class->name])) {
                    continue;
                }
                $module = $this->moduleOf($class->name);
                foreach ($this->references($class) as $name => $line) {
                    if (isset($this->own[$name])) {
                        $this->start("used by:$module", 'module', $module, 'another module', $name, 'uses',
                            ['file' => $relative, 'line' => $line]);
                    }
                }
            }
        }
    }

    /** Calls between the module's classes, and what they need from other modules. */
    private function connections(): void
    {
        $framework = [];
        foreach ($this->own as $name => $class) {
            $file = $this->project->relative($class->file);
            foreach ($this->references($class) as $used => $line) {
                $place = ['file' => $file, 'line' => $line];
                if (isset($this->own[$used])) {
                    $this->link($name, $used, 'uses', $place);
                    continue;
                }
                $module = $this->moduleOf($used);
                if (isset($this->project->modules()[$module])) {
                    $this->graph->node("needs:$module", -2, 'module', ['label' => $module, 'context' => 'needed module', 'module' => $module]);
                    $this->needs[$this->nodeOf[$name]]["needs:$module"][$this->short($used)] ??= $place;
                } else {
                    $framework[$module] = true;
                }
            }
            foreach ($class->methods as $method) {
                foreach ((new NodeFinder())->findInstanceOf($method->stmts ?? [], Expr\MethodCall::class) as $call) {
                    $arg = ($call->args[0] ?? null) instanceof Node\Arg ? $call->args[0]->value : null;
                    if ($call->name instanceof Node\Identifier && $call->name->toString() === 'dispatch' && $arg instanceof Node\Scalar\String_) {
                        $event = strtolower($arg->value);
                        $id = "event:$event";
                        $listeners = array_unique(array_map(fn($o) => $this->moduleOf($o['type']), $this->wiring->observers[$event] ?? []));
                        $this->graph->node($id, -2, 'event', ['label' => $event, 'context' => 'event',
                            'entry' => [$listeners ? 'observed by ' . implode(', ', $listeners) : 'no observers']]);
                        $this->graph->edge($this->nodeOf[$name], $id, 'dispatches', ['file' => $file, 'line' => $call->getStartLine()]);
                    }
                }
            }
        }
        foreach ($this->needs as $from => $modules) {
            foreach ($modules as $to => $names) {
                $this->graph->edge($from, $to, 'uses', ['note' => implode(', ', array_keys($names))] + reset($names));
            }
        }
        $this->needs = [];
        unset($framework['']);
        if ($framework) {
            ksort($framework);
            $this->graph->warnings[] = 'Libraries are not drawn: ' . implode(', ', array_keys($framework));
        }
    }

    /** @var array<string, array<string, array<string, array>>> */
    private array $needs = [];

    /** Columns: what starts the module, its classes step by step, what it needs. */
    private function place(?string $folder): void
    {
        $graph = $this->graph;
        $out = [];
        foreach ($graph->edges as $edge) {
            $out[$edge['from']][] = $edge['to'];
        }
        if ($folder) {
            $this->keepAround(strtr($this->prefix . trim(strtr($folder, '/', '\\'), '\\'), '/', '\\') . '\\');
        }
        $queue = array_keys(array_filter($graph->nodes, static fn($n) => $n['level'] === 0));
        $walk = function (array $queue) use ($graph, $out): void {
            while ($queue) {
                $id = array_shift($queue);
                foreach ($out[$id] ?? [] as $to) {
                    if (isset($graph->nodes[$to]) && $graph->nodes[$to]['level'] === -1) {
                        $graph->nodes[$to]['level'] = min(self::MAX_STEPS, $graph->nodes[$id]['level'] + 1);
                        $queue[] = $to;
                    }
                }
            }
        };
        $walk($queue);
        // Classes that nothing was found to start: begin with those that no other class uses.
        $used = [];
        foreach ($graph->edges as $edge) {
            $used[$edge['to']] = true;
        }
        $rest = array_filter($graph->nodes, static fn($n) => $n['level'] === -1);
        $alone = [];
        foreach ([true, false] as $onlyFirst) {
            foreach (array_keys($rest) as $id) {
                if (($graph->nodes[$id]['level'] ?? null) !== -1 || ($onlyFirst && isset($used[$id]))) {
                    continue;
                }
                if (empty($out[$id]) && !isset($used[$id])) {
                    $alone[] = $id;
                    unset($graph->nodes[$id]);
                    continue;
                }
                $graph->nodes[$id]['level'] = 1;
                $graph->nodes[$id]['entry'][] = 'start not found';
                $walk([$id]);
            }
        }
        $last = 1 + max(0, ...array_column($graph->nodes, 'level'));
        foreach ($graph->nodes as $id => $node) {
            if ($node['level'] === -2) {
                $graph->nodes[$id]['level'] = $last;
            }
        }
        if ($alone && !$folder) {
            $graph->skipped = array_map(fn($id) => substr($id, strlen($this->prefix)), $alone);
        }
    }

    private function keepAround(string $wanted): void
    {
        $graph = $this->graph;
        $inside = array_filter(array_keys($graph->nodes), static fn($id) => str_starts_with($id, $wanted));
        $keep = array_fill_keys($inside, true);
        foreach ($graph->edges as $edge) {
            if (in_array($edge['from'], $inside, true) || in_array($edge['to'], $inside, true)) {
                $keep[$edge['from']] = $keep[$edge['to']] = true;
            }
        }
        $graph->nodes = array_intersect_key($graph->nodes, $keep);
        $graph->edges = array_filter($graph->edges, static fn($e) => in_array($e['from'], $inside, true) || in_array($e['to'], $inside, true));
    }

    /** @return array<string, int> classes named in code => first line */
    private function references(ClassInfo $class): array
    {
        $found = array_fill_keys($class->parents, $class->line);
        foreach ($class->methods as $method) {
            if ($method->name->toLowerString() === '__construct') {
                foreach ($method->params as $param) {
                    foreach (ClassRepository::nativeTypes($param->type) as $type) {
                        $found[$type] ??= $param->getStartLine();
                    }
                }
            }
            $nodes = (new NodeFinder())->find($method->stmts ?? [], static fn(Node $n) =>
                ($n instanceof Expr\New_ || $n instanceof Expr\StaticCall || $n instanceof Expr\ClassConstFetch) && $n->class instanceof Node\Name);
            foreach ($nodes as $node) {
                if (!$node->class->isSpecialClassName()) {
                    $found[$node->class->toString()] ??= $node->getStartLine();
                }
            }
        }
        $result = [];
        foreach ($found as $name => $line) {
            $name = preg_replace('/\\\\(Proxy|Interceptor)$/', '', $name);
            if (str_ends_with($name, 'Factory') && !$this->classes->get($name)) {
                $name = substr($name, 0, -strlen('Factory'));
            }
            if ($name !== $class->name && !str_ends_with($name, 'Exception')) {
                $result[$name] ??= $line;
            }
        }
        return $result;
    }

    private function start(string $id, string $kind, string $label, string $context, string $class, string $relation, array $place, ?string $note = null): void
    {
        if ($this->grouped) {
            $label = match ($kind) {
                'event' => 'Observed events',
                'target' => 'Code its plugins change',
                'interface' => 'Interfaces and DI arguments',
                'plugin' => 'Plugins of other modules',
                'module' => 'Other modules',
                default => $context === 'bin/magento' ? $context : ucfirst($context),
            };
            $this->groupedStarts["all:$label"][$id] = true;
            $id = "all:$label";
        }
        $this->graph->node($id, 0, $kind, ['label' => $label, 'context' => $context]);
        $this->graph->edge($id, $this->nodeOf[$class], $relation, ['file' => $place['file'], 'line' => $place['line'], 'note' => $note]);
    }

    private function link(string $from, string $to, string $relation, array $place, ?string $note = null): void
    {
        if ($this->nodeOf[$from] !== $this->nodeOf[$to]) {
            $this->graph->edge($this->nodeOf[$from], $this->nodeOf[$to], $relation,
                ['file' => $place['file'], 'line' => $place['line'], 'note' => $note]);
        }
    }

    /** @return list<array{string, string}> */
    private function pluginMethods(string $class): array
    {
        $methods = [];
        foreach ($this->classes->lineage($class) as $name) {
            foreach ($this->classes->get($name)?->methods ?? [] as $method) {
                if (preg_match('/^(before|around|after)(.+)$/', $method->name->toString(), $m)) {
                    $methods[$m[0]] = [$m[1], lcfirst($m[2])];
                }
            }
        }
        return array_values($methods);
    }

    private function role(string $class): string
    {
        return match (true) {
            isset($this->wiring->pluginTargets[$class]) => 'plugin',
            isset($this->wiring->observerEvents[$class]) => 'observer',
            !$this->own[$class]->methods || str_ends_with($class, 'Interface') => 'interface',
            default => 'method',
        };
    }

    private function busiestFolder(array $sizes): string
    {
        arsort($sizes);
        foreach ($sizes as $id => $size) {
            if (str_ends_with($id, '\\*')) {
                return substr($id, strlen($this->prefix), -2);
            }
        }
        return '';
    }

    private function moduleOf(string $class): string
    {
        $parts = explode('\\', $class);
        return count($parts) > 2 ? "$parts[0]_$parts[1]" : $parts[0];
    }

    private function moduleOfFile(string $file): ?string
    {
        foreach ($this->project->modules() as $module => $dir) {
            if (str_starts_with($file, "$dir/")) {
                return $module;
            }
        }
        return null;
    }

    private function short(string $class, int $parts = 1): string
    {
        return implode('\\', array_slice(explode('\\', $class), -$parts));
    }

    private function folder(string $class): string
    {
        $name = str_starts_with($class, $this->prefix) ? substr($class, strlen($this->prefix)) : $class;
        return str_contains($name, '\\') ? substr($name, 0, (int)strrpos($name, '\\')) : '';
    }
}
