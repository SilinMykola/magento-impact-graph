<?php
declare(strict_types=1);

namespace ImpactGraph\Magento;

use ImpactGraph\Graph;

/** Adds the map of a project, the graph of a module, pull requests, the MCP server and the reports of MageLens. */
final class Cli extends \ImpactGraph\Cli
{
    protected const PROJECT = Project::class;
    protected const OPTIONS = ['coverage' => null, 'remote' => null];
    protected const USAGE = <<<'TXT'
        Draws a Magento 2 project, a module, or what a change affects.

          impact-graph project               a map of all enabled modules
          impact-graph module Vendor_Module [Folder]
                                             what starts the module, how its classes work together, what it needs
          impact-graph diff [base]           changes since the branch left "base" (default HEAD: uncommitted changes)
          impact-graph pr NUMBER             a GitHub pull request; your branch and files stay as they are
          impact-graph symbol Class[::method]
          impact-graph mcp                   MCP server on stdin/stdout

          --path=DIR      a path inside the project (default: current directory)
          --depth=N       levels of callers to follow (default 2)
          --coverage=DIR  the "coverage" folder of a MageLens run: also list the E2E tests that ran the code
                          (for diff, pr and symbol)
          --remote=NAME   the git remote that has the pull request (default: upstream, or origin without it)
          --format=text|json|html|markdown
                          markdown: only what to check, for a comment (for diff, pr and symbol)
          --output=FILE   write to a file instead of the terminal
          --editor=phpstorm|none
                          links in the HTML page that open PhpStorm (default phpstorm)
          --editor-path=DIR
                          the project folder on your machine, if you run this in a container
          --no-index      do not read or write the index in var/impact-graph

        TXT;

    private ?ModuleAnalyzer $modules = null;

    protected function isValid(string $command): bool
    {
        return match ($command) {
            'project' => $this->options['format'] !== 'markdown',
            'module' => $this->options['format'] !== 'markdown' && isset($this->arguments[1]),
            'pr' => ctype_digit($this->arguments[1] ?? ''),
            'mcp' => true,
            default => parent::isValid($command),
        };
    }

    protected function execute(): void
    {
        if ($this->arguments[0] === 'mcp') {
            (new McpServer((string)$this->options['path'], $this->useIndex))->run(STDIN, STDOUT);
            return;
        }
        parent::execute();
    }

    protected function graph(string $root): Graph
    {
        switch ($this->arguments[0]) {
            case 'project':
                return (new ProjectAnalyzer(new Project($root, $this->useIndex)))->project();
            case 'module':
                $this->modules = new ModuleAnalyzer(new Project($root, $this->useIndex));
                return $this->modules->module($this->arguments[1], $this->arguments[2] ?? null);
            case 'pr':
                $pullRequest = new PullRequest($root, (int)$this->arguments[1], $this->options['remote'], $this->options['path']);
                $graph = $this->diff($pullRequest->root, $pullRequest->base);
                $graph->title = "Pull request {$this->arguments[1]}, compared with " . substr($pullRequest->base, 0, 10);
                return $graph;
            default:
                return parent::graph($root);
        }
    }

    protected function network(): ?Graph
    {
        return $this->modules?->network($this->arguments[1]);
    }

    protected function text(Graph $graph): string
    {
        return match ($graph->view) {
            'project' => (new ProjectTextRenderer())->render($graph),
            'module' => (new ModuleTextRenderer())->render($graph),
            default => parent::text($graph),
        };
    }
}
