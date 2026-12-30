<?php
declare(strict_types=1);

namespace ImpactGraph\Magento;

use ImpactGraph\Git;

/** A GitHub pull request, merged with its base branch, in a temporary copy of the project. The project is only read. */
final class PullRequest
{
    private const MERGE = 'refs/impact-graph/merge';

    /** Magento root in the copy. */
    public readonly string $root;
    /** The commit of the base branch that the pull request is merged with. */
    public readonly string $base;
    private readonly string $directory;

    /**
     * @param string|null $remote git remote that has the pull request; null for "upstream", or "origin" without it
     * @param string|null $start where the user is: a module there can have its own git, and its pull requests are not those of the project
     */
    public function __construct(string $project, int $number, ?string $remote = null, ?string $start = null)
    {
        // Git sets them for hooks. With them the checkout would go into the project and not into the copy.
        array_map('putenv', ['GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_COMMON_DIR', 'GIT_OBJECT_DIRECTORY', 'GIT_PREFIX']);
        $git = new Git($project);
        // Without git every question below would get a wrong answer.
        $git->run('--version');
        $own = $start === null ? null : $this->repository($start);
        if ($own !== null && $own !== $this->repository($project)) {
            throw new \RuntimeException("$own has its own git. \"pr\" can only compare pull requests of the project: start it in $project. "
                . 'For a pull request of the module, check it out there and use "diff".');
        }
        [$remote, $url] = $this->remote($git, $remote);
        $repository = (string)realpath(rtrim($git->run('rev-parse', '--show-toplevel'), "\n"));
        $folder = rtrim($git->run('rev-parse', '--show-prefix'), "/\n");

        $this->directory = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()) . '/impact-graph-pr-' . bin2hex(random_bytes(6));
        $this->root = $this->directory . ($folder === '' ? '' : "/$folder");
        $this->removeAtExit();
        // The temporary folder can be shared, the code can be private.
        if (!@mkdir($this->directory, 0700)) {
            throw new \RuntimeException("Cannot create $this->directory");
        }
        // Git cannot share the objects of a shallow clone, it copies them. Without a limit it also loads the history
        // back to where the pull request left its base: several minutes for Magento.
        $shallow = $git->run('rev-parse', '--is-shallow-repository') === "true\n";
        // The code is somebody else's: run no hooks and no filters, and create no links that lead out of the copy.
        $git->run(...['clone', '-q', ...($shallow ? ['--no-local', '--depth=1'] : ['--shared']), '--no-checkout', '-c', 'core.hooksPath=/dev/null',
            '-c', 'core.symlinks=false', '-c', 'checkout.workers=0', $repository, $this->directory]);
        @mkdir("$this->directory/.git/info");
        file_put_contents("$this->directory/.git/info/attributes", "* -filter\n");
        $copy = new Git($this->directory);
        $this->base = $this->fetch($copy, $number, $remote, $url, $shallow);
        $copy->run('checkout', '-q', '--detach', self::MERGE);
        $this->link($copy, $project, $repository);
    }

    public function remove(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            // A link to a package is also a directory, and the package belongs to the project.
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /** @return string|null root of the git repository that has a file or a folder; null if there is none */
    private function repository(string $path): ?string
    {
        try {
            $root = (new Git(is_file($path) ? dirname($path) : $path))->run('rev-parse', '--show-toplevel');
        } catch (\RuntimeException) {
            return null;
        }
        return realpath(rtrim($root, "\n")) ?: null;
    }

    /** @return array{string, string} name and URL. The URL can contain a token: do not print it. */
    private function remote(Git $git, ?string $remote): array
    {
        $names = $remote === null ? ['upstream', 'origin'] : [$remote];
        foreach ($names as $name) {
            try {
                return [$name, rtrim($git->run('remote', 'get-url', $name), "\n")];
            } catch (\RuntimeException) {
                continue;
            }
        }
        throw new \RuntimeException('No git remote "' . implode('" or "', $names) . '"');
    }

    /** @return string the commit of the base branch */
    private function fetch(Git $copy, int $number, string $remote, string $url, bool $shallow): string
    {
        [$head, $merge] = ["refs/pull/$number/head", "refs/pull/$number/merge"];
        try {
            $refs = $copy->run('ls-remote', $url, $head, $merge);
        } catch (\RuntimeException) {
            throw new \RuntimeException("Cannot read the git remote \"$remote\"");
        }
        $commits = [];
        foreach (explode("\n", trim($refs)) as $line) {
            [$commit, $ref] = explode("\t", $line) + [1 => ''];
            $commits[$ref] = $commit;
        }
        if (!isset($commits[$head])) {
            throw new \RuntimeException("Pull request $number not found in the git remote \"$remote\"");
        }
        if (!isset($commits[$merge])) {
            throw new \RuntimeException("GitHub has no merge of pull request $number with its base branch: it is merged, closed or in conflict");
        }
        // Two commits deep are the merge and its parents.
        $copy->run(...['fetch', '-q', '--no-tags', ...($shallow ? ['--depth=2'] : []), $url, "+$merge:" . self::MERGE]);
        [$base, $merged] = explode("\n", $copy->run('rev-parse', self::MERGE . '^1', self::MERGE . '^2'));
        if ($merged !== $commits[$head]) {
            throw new \RuntimeException("The merge that GitHub has for pull request $number is older than the last commit of the pull request. "
                . 'Try again later, or resolve its conflicts');
        }
        return $base;
    }

    /** Files of an installed project that are usually not in git: packages, the list of modules and the main di.xml. */
    private function link(Git $copy, string $project, string $repository): void
    {
        // What the base branch has and the copy does not have was deleted by the pull request.
        $inBase = array_flip(explode("\n", $copy->run('ls-tree', '-r', '-t', '--name-only', $this->base)));
        foreach (glob("$project/{vendor/*/*,app/etc/config.php,app/etc/di.xml,app/etc/*/di.xml}", GLOB_BRACE) ?: [] as $file) {
            $link = $this->root . substr($file, strlen($project));
            $source = realpath($file);
            if ($source === false || file_exists($link)) {
                continue;
            }
            // A package can itself be a link to a folder of the repository: the pull request has its own version of it.
            if (str_starts_with($source, "$repository/")) {
                $path = substr($source, strlen($repository) + 1);
                if (file_exists("$this->directory/$path")) {
                    $source = "$this->directory/$path";
                } elseif (isset($inBase[$path])) {
                    continue;
                }
            }
            if (!is_dir(dirname($link)) && !@mkdir(dirname($link), 0777, true) || !@symlink($source, $link)) {
                throw new \RuntimeException('Cannot add ' . substr($file, strlen($project) + 1) . ' to the copy of the pull request');
            }
        }
    }

    /** Also after an error, and after Ctrl+C if PHP can handle signals. */
    private function removeAtExit(): void
    {
        register_shutdown_function($this->remove(...));
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGINT, SIGTERM] as $signal) {
                pcntl_signal($signal, static fn() => exit(128 + $signal));
            }
        }
    }
}
