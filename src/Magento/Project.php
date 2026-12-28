<?php
declare(strict_types=1);

namespace ImpactGraph\Magento;

use ImpactGraph\{ClassRepository, Graph};

/** A Magento 2 or Mage-OS checkout: its files, its modules and their order. */
final class Project extends \ImpactGraph\Project
{
    protected const LINKS = 'app/code/*,app/code/*/*,vendor/*/*';

    /** @var list<string>|null */
    private ?array $files = null;
    /** @var array<string, string>|null */
    private ?array $modules = null;
    /** @var array<string, bool>|null */
    private ?array $order = null;

    /** @param bool $useIndex read and write the index in var/impact-graph */
    public function __construct(string $root, bool $useIndex = true)
    {
        parent::__construct($root, $useIndex);
        if (!is_file("$this->root/app/etc/di.xml")) {
            throw new \InvalidArgumentException("Not a Magento root (app/etc/di.xml not found): $this->root");
        }
    }

    public static function detect(string $dir): string
    {
        for ($d = realpath($dir) ?: $dir; ; $d = dirname($d)) {
            if (is_file("$d/app/etc/di.xml")) {
                return $d;
            }
            if ($d === dirname($d)) {
                throw new \InvalidArgumentException("No Magento root found at or above: $dir");
            }
        }
    }

    public function locate(string $class): ?string
    {
        // Modules in app/code are registered at runtime, not listed in composer.json.
        $file = "$this->root/app/code/" . str_replace('\\', '/', $class) . '.php';
        return parent::locate($class) ?? (is_file($file) ? realpath($file) : null);
    }

    public function rules(ClassRepository $classes, Graph $graph, array $changes): Rules
    {
        return new Rules($this, $classes, $graph, $changes);
    }

    public function hasDeclarations(string $path): bool
    {
        return (bool)preg_match('~/etc/(.*/)?(di|events|crontab|webapi)\.xml$~', $path);
    }

    public function declarations(string $path, string $content): array
    {
        $wiring = new Wiring();
        $wiring->read($content, $path);
        return $wiring->declarations();
    }

    public function testCommand(string $file): array
    {
        if (preg_match('~^dev/tests/(integration|api-functional|setup-integration)/(testsuite/.+)$~', $file, $m)) {
            $config = $m[1] !== 'api-functional' ? 'phpunit.xml'
                : (str_starts_with($m[2], 'testsuite/Magento/GraphQl') ? 'phpunit_graphql.xml' : 'phpunit_rest.xml');
            $config = $this->config("dev/tests/$m[1]", $config);
            return [$m[1], 'cd ' . escapeshellarg("dev/tests/$m[1]") . " && ../../../vendor/bin/phpunit -c $config " . escapeshellarg($m[2])];
        }
        if (str_contains($file, '/Test/Integration/')) {
            return ['integration', "cd 'dev/tests/integration' && ../../../vendor/bin/phpunit -c " . $this->config('dev/tests/integration', 'phpunit.xml')
                . ' ' . escapeshellarg("../../../$file")];
        }
        return preg_match('~/Test/Unit/|^(lib/internal|setup|dev/tests/unit)/~', $file)
            ? ['unit', 'vendor/bin/phpunit -c dev/tests/unit/' . $this->config('dev/tests/unit', 'phpunit.xml') . ' ' . escapeshellarg($file)]
            : ['other', null];
    }

    /** Your own configuration if there is one, otherwise the one from the distribution. */
    private function config(string $directory, string $name): string
    {
        return is_file("$this->root/$directory/$name") ? $name : "$name.dist";
    }

    /** @return list<string> every .php, .phtml and .xml file of Magento components, tests included */
    public function files(): array
    {
        if ($this->files !== null) {
            return $this->files;
        }
        $roots = ["$this->root/app/code", "$this->root/lib/internal", "$this->root/app/design", "$this->root/dev/tests"];
        foreach (['', '/src'] as $sub) {
            foreach (glob("$this->root/vendor/*/*$sub/registration.php") ?: [] as $registration) {
                $roots[] = dirname($registration);
            }
        }
        // One package can register several modules in its own folders.
        $installed = json_decode((string)@file_get_contents("$this->root/vendor/composer/installed.json"), true);
        foreach ($installed['packages'] ?? $installed ?? [] as $package) {
            foreach ((array)($package['autoload']['files'] ?? []) as $file) {
                if (basename((string)$file) === 'registration.php') {
                    $roots[] = rtrim("$this->root/vendor/{$package['name']}/" . trim(dirname($file), './'), '/');
                }
            }
        }
        array_push($roots, ...array_values($this->links()));
        $roots = array_unique($roots);
        $files = array_fill_keys(glob("$this->root/app/etc/{di.xml,*/di.xml}", GLOB_BRACE) ?: [], true);
        foreach (array_filter($roots, 'is_dir') as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                static fn($f) => !$f->isDir() || !in_array($f->getFilename(), ['node_modules', '.git', 'web', 'i18n', 'generated', 'tmp'], true)
            ));
            foreach ($iterator as $file) {
                if (in_array($file->getExtension(), ['php', 'phtml', 'xml'], true)) {
                    $files[$file->getPathname()] = true;
                }
            }
        }
        // File systems list files in different orders; the result must be the same on every machine.
        ksort($files, SORT_STRING);
        return $this->files = array_keys($files);
    }

    /** @return array<string, string> Vendor_Module => directory */
    public function modules(): array
    {
        if ($this->modules === null) {
            $this->modules = [];
            foreach ($this->files() as $file) {
                if (str_ends_with($file, '/etc/module.xml') && !self::isTest($this->relative($file))
                    && preg_match('/<module\s[^>]*name="([^"]+)"/', (string)file_get_contents($file), $m)
                ) {
                    $this->modules[$m[1]] = dirname($file, 2);
                }
            }
        }
        return $this->modules;
    }

    /**
     * Modules in the order in which Magento loads them. Later modules win.
     *
     * @return array<string, bool> Vendor_Module => is it enabled
     */
    public function moduleOrder(): array
    {
        if ($this->order === null) {
            $config = "$this->root/app/etc/config.php";
            $this->order = is_file($config) ? $this->modulesInConfig((string)file_get_contents($config)) : [];
            if (array_diff_key($this->modules(), $this->order)) {
                // A module that setup:upgrade has not seen yet, or a checkout without an installation: sort like setup:upgrade.
                $sorted = [];
                foreach ((new ModuleSequence())->sort($this->sequences()) as $module) {
                    $sorted[$module] = $this->order[$module] ?? true;
                }
                $this->order = $sorted + $this->order;
            }
        }
        return $this->order;
    }

    /** @return array<string, list<string>> Vendor_Module => modules that must be loaded before it */
    private function sequences(): array
    {
        $result = [];
        foreach ($this->modules() as $module => $directory) {
            $xml = new \DOMDocument();
            $names = [];
            if (@$xml->load("$directory/etc/module.xml", LIBXML_NONET)) {
                foreach ((new \DOMXPath($xml))->query('/config/module/sequence/module/@name') as $name) {
                    $names[] = $name->nodeValue;
                }
            }
            $result[$module] = $names;
        }
        return $result;
    }

    /** Reads config.php without running it. @return array<string, bool> */
    private function modulesInConfig(string $code): array
    {
        try {
            $ast = (new \PhpParser\ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        } catch (\PhpParser\Error) {
            return [];
        }
        $result = [];
        foreach ((new \PhpParser\NodeFinder())->findInstanceOf($ast, \PhpParser\Node\ArrayItem::class) as $item) {
            if (!$item->key instanceof \PhpParser\Node\Scalar\String_ || $item->key->value !== 'modules'
                || !$item->value instanceof \PhpParser\Node\Expr\Array_
            ) {
                continue;
            }
            foreach ($item->value->items as $module) {
                if ($module?->key instanceof \PhpParser\Node\Scalar\String_ && $module->value instanceof \PhpParser\Node\Scalar\Int_) {
                    $result[$module->key->value] = $module->value->value === 1;
                }
            }
            break;
        }
        return $result;
    }
}
