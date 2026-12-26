<?php
declare(strict_types=1);

namespace ImpactGraph;

/** What Magento's XML connects to PHP: plugins, preferences, observers, cron jobs and Web API routes. */
final class Wiring
{
    /** @var array<string, list<array>> target type => plugin declarations */
    public array $plugins = [];
    /** @var array<string, list<array>> plugin class => plugin declarations */
    public array $pluginTargets = [];
    /** @var array<string, list<array>> implementation => preferences */
    public array $preferences = [];
    /** @var array<string, array<string, string>> interface => area => implementation */
    public array $preferenceFor = [];
    /** @var array<string, list<array>> event => observers */
    public array $observers = [];
    /** @var array<string, list<array>> observer class => events */
    public array $observerEvents = [];
    /** @var array<string, list<array>> "Class::method" => cron jobs and routes */
    public array $entryPoints = [];
    /** @var array<string, array> virtual type => its base type and place */
    public array $virtualTypes = [];
    /** @var array<string, list<array>> type or virtual type => arguments that name something */
    public array $arguments = [];
    /** @var array<string, list<array>> value => arguments that name it */
    public array $argumentsWith = [];
    /** @var array<string, string> */
    public array $errors = [];

    public static function fromProject(Project $project): self
    {
        $wiring = new self();
        foreach ($project->files() as $file) {
            if (preg_match('~/etc/(.*/)?(di|events|crontab|webapi)\.xml$~', $file) && !Project::isTest($project->relative($file))) {
                $wiring->read((string)file_get_contents($file), $project->relative($file));
            }
        }
        $wiring->link();
        return $wiring;
    }

    public function read(string $xml, string $file): void
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $ok = $xml !== '' && $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$ok) {
            $this->errors[$file] = 'invalid XML';
            return;
        }
        preg_match('~etc/(?:([^/]+)/)?(di|events|crontab|webapi)\.xml$~', $file, $m);
        // app/etc/di.xml is global; so is a module's etc/di.xml.
        $area = ($m[1] ?? '') ?: 'global';
        $xpath = new \DOMXPath($document);
        $attr = static fn(\DOMElement $e, string $n): string => ltrim(trim($e->getAttribute($n)), '\\');
        $at = static fn(\DOMElement $e): array => ['area' => $area, 'file' => $file, 'line' => $e->getLineNo()];

        foreach ($xpath->query('/config/preference') as $node) {
            $for = $attr($node, 'for');
            $this->preferences[$attr($node, 'type')][] = ['for' => $for] + $at($node);
            $this->preferenceFor[$for][$area] = $attr($node, 'type');
        }
        foreach ($xpath->query('/config/virtualType') as $node) {
            $name = $attr($node, 'name');
            // A second declaration may only add arguments.
            $base = $attr($node, 'type') ?: ($this->virtualTypes[$name]['type'] ?? '');
            $this->virtualTypes[$name] = ['type' => $base] + ($this->virtualTypes[$name] ?? []) + $at($node);
        }
        foreach ($xpath->query('/config/type/arguments//*[not(*)] | /config/virtualType/arguments//*[not(*)]') as $node) {
            $path = [];
            for ($e = $node; $e->nodeName !== 'arguments'; $e = $e->parentNode) {
                array_unshift($path, $e->getAttribute('name'));
            }
            $argument = ['receiver' => $attr($e->parentNode, 'name'), 'path' => implode('/', $path),
                'value' => self::withoutGenerated(ltrim(trim($node->textContent), '\\'))] + $at($node);
            $this->arguments[$argument['receiver']][] = $argument;
            $this->argumentsWith[$argument['value']][] = $argument;
        }
        foreach ($xpath->query('/config/type/plugin') as $node) {
            $target = $attr($node->parentNode, 'name');
            $name = $node->getAttribute('name');
            // The same plugin can be declared in several files: later attributes are merged over earlier ones.
            $declaration = &$this->plugins[$target]["$area/$name"];
            $declaration ??= ['name' => $name, 'target' => $target, 'type' => '', 'sortOrder' => null, 'disabled' => false] + $at($node);
            if ($node->hasAttribute('type')) {
                $declaration = ['type' => $attr($node, 'type')] + $at($node) + $declaration;
            }
            if ($node->hasAttribute('sortOrder')) {
                $declaration['sortOrder'] = (int)$node->getAttribute('sortOrder');
            }
            if ($node->hasAttribute('disabled')) {
                $declaration['disabled'] = in_array($node->getAttribute('disabled'), ['true', '1'], true);
            }
            unset($declaration);
        }
        foreach ($xpath->query('/config/event/observer') as $node) {
            $event = strtolower($node->parentNode->getAttribute('name'));
            $observer = ['event' => $event, 'type' => $attr($node, 'instance'),
                'disabled' => $node->getAttribute('disabled') === 'true'] + $at($node);
            $this->observers[$event][] = $observer;
            $this->observerEvents[$observer['type']][] = $observer;
        }
        foreach ($xpath->query('/config/group/job') as $node) {
            $this->entryPoints[self::key($attr($node, 'instance'), $node->getAttribute('method'))][]
                = ['kind' => 'cron', 'label' => $node->getAttribute('name')] + $at($node);
        }
        foreach ($xpath->query('/routes/route/service') as $node) {
            $route = $node->parentNode;
            $this->entryPoints[self::key($attr($node, 'class'), $node->getAttribute('method'))][]
                = ['kind' => 'route', 'label' => $route->getAttribute('method') . ' ' . $route->getAttribute('url')] + $at($node);
        }
    }

    public function link(): void
    {
        foreach ($this->plugins as $target => $declarations) {
            foreach ($declarations as $key => $plugin) {
                if ($plugin['type'] === '') {
                    unset($this->plugins[$target][$key]);
                    continue;
                }
                $this->pluginTargets[$plugin['type']][] = $plugin;
            }
        }
    }

    /** The real class behind a virtual type. */
    public function base(string $type): string
    {
        for ($seen = []; isset($this->virtualTypes[$type]) && !isset($seen[$type]); $type = $this->virtualTypes[$type]['type']) {
            $seen[$type] = true;
        }
        return $type;
    }

    private static function withoutGenerated(string $type): string
    {
        return (string)preg_replace('/\\\\(Proxy|Interceptor)$/', '', $type);
    }

    public static function key(string $class, string $method): string
    {
        return $class . '::' . strtolower($method);
    }

    /** @return array<string, array> every declaration, keyed so that two versions of a file can be compared */
    public function declarations(): array
    {
        $all = [];
        foreach (array_merge(...array_values(array_map('array_values', $this->plugins))) as $p) {
            $all["plugin {$p['name']} on {$p['target']}"] = ['kind' => 'plugin', 'class' => $p['type'], 'target' => $p['target']]
                + $p;
        }
        foreach ($this->preferences as $type => $list) {
            foreach ($list as $p) {
                $all["preference for {$p['for']}"] = ['kind' => 'preference', 'class' => $type, 'target' => $p['for']] + $p;
            }
        }
        foreach ($this->observers as $event => $list) {
            foreach ($list as $o) {
                $all["observer {$o['type']} of $event"] = ['kind' => 'observer', 'class' => $o['type'], 'target' => $event] + $o;
            }
        }
        foreach ($this->entryPoints as $service => $list) {
            foreach ($list as $e) {
                [$class, $method] = explode('::', $service);
                $all["{$e['kind']} {$e['label']}"] = ['class' => $class, 'target' => $method] + $e;
            }
        }
        foreach ($this->virtualTypes as $name => $v) {
            $all["virtual type $name"] = ['kind' => 'virtual type', 'class' => $v['type'], 'target' => $name] + $v;
        }
        foreach ($this->arguments as $receiver => $list) {
            foreach ($list as $a) {
                $all["argument {$a['path']} of $receiver"] = ['kind' => 'argument', 'class' => $a['value'], 'target' => $receiver] + $a;
            }
        }
        return $all;
    }
}
