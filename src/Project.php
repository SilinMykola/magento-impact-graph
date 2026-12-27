<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Knows where code lives in a Magento checkout. Never executes project code. */
final class Project
{
    /** @var array<string, list<string>> namespace prefix => directories, longest prefix first */
    private array $psr4 = [];
    /** @var array<string, string>|null */
    private ?array $links = null;
    /** @var list<string>|null */
    private ?array $files = null;
    /** @var array<string, string>|null */
    private ?array $modules = null;

    /** @var array<string, bool>|null */
    private ?array $order = null;

    public readonly string $root;

    /** @param bool $useIndex read and write the index in var/impact-graph */
    public function __construct(string $root, public readonly bool $useIndex = true)
    {
        // One spelling of every path, also when the project is reached through a symlink.
        $this->root = $root = realpath($root) ?: $root;
        if (!is_file("$root/app/etc/di.xml")) {
            throw new \InvalidArgumentException("Not a Magento root (app/etc/di.xml not found): $root");
        }
        $this->addPsr4($this->json("$root/composer.json")['autoload']['psr-4'] ?? [], $root);
        $installed = $this->json("$root/vendor/composer/installed.json");
        // Composer 1 has the list of packages at the top level and no paths.
        foreach ($installed['packages'] ?? $installed as $package) {
            $dir = "$root/vendor/composer/" . ($package['install-path'] ?? "../{$package['name']}");
            $this->addPsr4($package['autoload']['psr-4'] ?? [], $dir);
        }
        uksort($this->psr4, static fn($a, $b) => strlen($b) <=> strlen($a));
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
        foreach ($this->psr4 as $prefix => $dirs) {
            if ($prefix !== '' && !str_starts_with($class, $prefix)) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            foreach ($dirs as $dir) {
                if (is_file("$dir/$relative")) {
                    return realpath("$dir/$relative") ?: null;
                }
            }
        }
        // Modules in app/code are registered at runtime, not listed in composer.json.
        $file = "$this->root/app/code/" . str_replace('\\', '/', $class) . '.php';
        return is_file($file) ? realpath($file) : null;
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

    /** Modules that are symlinks: they are known by their place in the project. @return array<string, string> real directory => link */
    private function links(): array
    {
        if ($this->links === null) {
            $this->links = [];
            foreach (glob("$this->root/{app/code/*,app/code/*/*,vendor/*/*}", GLOB_BRACE | GLOB_ONLYDIR) ?: [] as $directory) {
                if (is_link($directory) && ($real = realpath($directory))) {
                    $this->links[$real] = $directory;
                }
            }
        }
        return $this->links;
    }

    public function relative(string $file): string
    {
        $root = $this->root . '/';
        foreach ($this->links() as $real => $link) {
            if (str_starts_with($file, "$real/")) {
                $file = $link . substr($file, strlen($real));
                break;
            }
        }
        return str_starts_with($file, $root) ? substr($file, strlen($root)) : $file;
    }

    public static function isTest(string $file): bool
    {
        return (bool)preg_match('~(^|/)(dev/tests|tests?)/~i', $file);
    }

    private function addPsr4(array $map, string $base): void
    {
        foreach ($map as $prefix => $dirs) {
            foreach ((array)$dirs as $dir) {
                $this->psr4[$prefix][] = rtrim("$base/$dir", '/');
            }
        }
    }

    private function json(string $file): array
    {
        return is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    }
}
