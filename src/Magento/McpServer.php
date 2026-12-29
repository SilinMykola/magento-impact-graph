<?php
declare(strict_types=1);

namespace ImpactGraph\Magento;

use ImpactGraph\{Analyzer, CoverageReport, TextRenderer};
use ImpactGraph\Shopware\Project as Shopware;

/** Model Context Protocol over stdio: one JSON-RPC message per line. Read-only. */
final class McpServer
{
    private const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    public function __construct(private readonly string $directory, private readonly bool $useIndex = true)
    {
    }

    /** @param resource $in @param resource $out */
    public function run($in, $out): void
    {
        while (($line = fgets($in)) !== false) {
            if (trim($line) === '') {
                continue;
            }
            $response = $this->handle(json_decode($line, true));
            if ($response !== null) {
                fwrite($out, json_encode($response, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
                fflush($out);
            }
        }
    }

    public function handle(mixed $message): ?array
    {
        if (!is_array($message) || !is_string($message['method'] ?? null) || ($message['jsonrpc'] ?? null) !== '2.0') {
            return $this->error($message['id'] ?? null, is_array($message) ? -32600 : -32700, 'Invalid message');
        }
        if (!array_key_exists('id', $message)) {
            return null;
        }
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $result = match ($message['method']) {
            'initialize' => [
                'protocolVersion' => in_array($params['protocolVersion'] ?? '', self::VERSIONS, true)
                    ? $params['protocolVersion'] : self::VERSIONS[0],
                'capabilities' => ['tools' => new \stdClass()],
                'serverInfo' => ['name' => 'magento-impact-graph', 'version' => '0.2.0'],
            ],
            'ping' => new \stdClass(),
            'tools/list' => ['tools' => $this->tools()],
            'tools/call' => $this->call((string)($params['name'] ?? ''), (array)($params['arguments'] ?? [])),
            default => null,
        };
        return $result === null
            ? $this->error($message['id'], -32601, "Unknown method: {$message['method']}")
            : ['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => $result];
    }

    private function call(string $tool, array $arguments): array
    {
        try {
            [$platform, $root] = Project::find((string)($arguments['path'] ?? $this->directory), [Project::class, Shopware::class]);
            if ($platform !== Project::class) {
                throw new \InvalidArgumentException('mcp does not support ' . $platform::NAME . ' yet');
            }
            $project = new Project($root, $this->useIndex);
            $analyzer = new Analyzer($project);
            $depth = max(1, min(4, (int)($arguments['depth'] ?? Analyzer::DEFAULT_DEPTH)));
            $coverage = isset($arguments['coverage']) ? new CoverageReport((string)$arguments['coverage']) : null;
            $graph = match ($tool) {
                'magento_impact_of_diff' => $analyzer->diff((string)($arguments['base'] ?? 'HEAD'), $depth, $coverage),
                'magento_impact_of_symbol' => $analyzer->symbol((string)($arguments['symbol'] ?? ''), $depth, $coverage),
                'magento_project_map' => (new ProjectAnalyzer($project))->project(),
                'magento_module_graph' => (new ModuleAnalyzer($project))
                    ->module((string)($arguments['module'] ?? ''), isset($arguments['folder']) ? (string)$arguments['folder'] : null),
                default => throw new \InvalidArgumentException("Unknown tool: $tool"),
            };
            $text = ($arguments['format'] ?? 'text') === 'json'
                ? json_encode($graph->toArray(), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : (match ($graph->view) {
                    'project' => new ProjectTextRenderer(),
                    'module' => new ModuleTextRenderer(),
                    default => new TextRenderer(),
                })->render($graph);
            return ['content' => [['type' => 'text', 'text' => $text]]];
        } catch (\Throwable $e) {
            return ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
        }
    }

    private function tools(): array
    {
        $common = [
            'path' => ['type' => 'string', 'description' => 'Any path inside the Magento project. Default: the directory the server was started in.'],
            'depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 4, 'description' => 'How many levels of callers to follow. Default 2.'],
            'format' => ['type' => 'string', 'enum' => ['text', 'json']],
        ];
        $coverage = ['coverage' => ['type' => 'string', 'description' => 'Absolute path of the "coverage" folder of a MageLens run. '
            . 'Adds the E2E tests that ran the code in that run.']];
        $tool = static fn(string $name, string $description, array $own, array $required): array => [
            'name' => $name, 'description' => $description, 'annotations' => ['readOnlyHint' => true],
            'inputSchema' => ['type' => 'object', 'properties' => $own + $common, 'required' => $required],
        ];
        return [
            $tool('magento_project_map', 'All enabled modules of a Magento 2 project that are not from Magento: which modules they use, '
                . 'put plugins on, replace by preferences or observe. Also preference conflicts and dependencies missing in composer.json. '
                . 'Use it first in a project that you do not know.', [], []),
            $tool('magento_module_graph', 'How a Magento 2 module is built: events, plugins, routes, cron and layout that start it, '
                . 'links between its classes, and the modules it needs. Use it to get to know a module.',
                ['module' => ['type' => 'string', 'description' => 'Vendor_Module'],
                    'folder' => ['type' => 'string', 'description' => 'Only this folder, for example "Model/Product". For large modules.']], ['module']),
            $tool('magento_impact_of_diff', 'What the current Magento 2 changes affect: callers, plugins, DI preferences, observers, '
                . 'cron jobs, Web API routes and tests. Compares the working tree with the point where the branch left "base".',
                ['base' => ['type' => 'string', 'description' => 'Branch or commit to compare with, for example "origin/main". Default HEAD (uncommitted changes).']] + $coverage, []),
            $tool('magento_impact_of_symbol', 'What depends on a Magento 2 class or method. Use before changing it.',
                ['symbol' => ['type' => 'string', 'description' => 'Vendor\\Module\\Model\\Foo or Vendor\\Module\\Model\\Foo::method']] + $coverage, ['symbol']),
        ];
    }

    private function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
