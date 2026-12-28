<?php
declare(strict_types=1);

namespace ImpactGraph;

/** Knows where code lives in a project. Never executes project code. */
abstract class Project
{
    /** Folders, from the root, that can be links to code elsewhere. */
    protected const LINKS = '';

    /** @var array<string, list<string>> namespace prefix => directories, longest prefix first */
    private array $psr4 = [];
    /** @var array<string, string>|null */
    private ?array $links = null;

    public readonly string $root;

    /** @param bool $useIndex read and write the index in var/impact-graph */
    public function __construct(string $root, public readonly bool $useIndex = true)
    {
        // One spelling of every path, also when the project is reached through a symlink.
        $this->root = $root = realpath($root) ?: $root;
        $this->addPsr4($this->json("$root/composer.json")['autoload']['psr-4'] ?? [], $root);
        $installed = $this->json("$root/vendor/composer/installed.json");
        // Composer 1 has the list of packages at the top level and no paths.
        foreach ($installed['packages'] ?? $installed as $package) {
            $dir = "$root/vendor/composer/" . ($package['install-path'] ?? "../{$package['name']}");
            $this->addPsr4($package['autoload']['psr-4'] ?? [], $dir);
        }
        uksort($this->psr4, static fn($a, $b) => strlen($b) <=> strlen($a));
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
        return null;
    }

    /** @return list<string> every file that can have code or declarations, tests included */
    abstract public function files(): array;

    /** @param list<array> $changes see ChangeDetector::detect() */
    abstract public function rules(ClassRepository $classes, Graph $graph, array $changes): Rules;

    /** Can a file connect code outside PHP? Asked before the file is read. */
    abstract public function hasDeclarations(string $path): bool;

    /** @return array<string, array> what a file connects outside PHP, keyed so that two versions of the file can be compared */
    abstract public function declarations(string $path, string $content): array;

    /** @return array{string, ?string} kind of test and the command that runs it from the root */
    abstract public function testCommand(string $file): array;

    /** Modules that are symlinks: they are known by their place in the project. @return array<string, string> real directory => link */
    protected function links(): array
    {
        if ($this->links === null) {
            $this->links = [];
            foreach (glob("$this->root/{" . static::LINKS . '}', GLOB_BRACE | GLOB_ONLYDIR) ?: [] as $directory) {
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
