<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use ImpactGraph\{Analyzer, CoverageReport, EndToEndTests, Graph, HtmlRenderer, MarkdownRenderer, TextRenderer};
use ImpactGraph\Magento\{McpServer, ModuleAnalyzer, ModuleTextRenderer, Project, ProjectAnalyzer, ProjectTextRenderer, PullRequest};
use PHPUnit\Framework\TestCase;

final class ImpactTest extends TestCase
{
    use Shop;

    private const FOO = 'app/code/Acme/Demo/Model/Foo.php';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/impact-' . bin2hex(random_bytes(6));
        $files = [
            'app/etc/di.xml' => '<config/>',
            'composer.json' => '{}',
            'app/code/Acme/Demo/Api/FooInterface.php' => 'namespace Acme\Demo\Api; interface FooInterface { public function load(int $id); }',
            'app/code/Acme/Demo/Model/Foo.php' => <<<'PHP'
namespace Acme\Demo\Model;
class Foo implements \Acme\Demo\Api\FooInterface {
    public function __construct(private \Magento\Framework\Event\ManagerInterface $events) {}
    public function load(int $id) {
        $this->events->dispatch('acme_foo_load', []);
        return $id;
    }
    public function other() { return 1; }
}
PHP,
            'app/code/Acme/Demo/Model/Bar.php' => 'namespace Acme\Demo\Model; class Bar { public function load(int $id) { return $id; } }',
            'app/code/Acme/Demo/Model/Consumer.php' => <<<'PHP'
namespace Acme\Demo\Model;
use Acme\Demo\Api\FooInterface;
class Consumer {
    /** @var FooInterface */
    protected $foo;
    /** @var Broken\Doc\ */ private $broken;
    public function __construct(FooInterface $foo, private Bar $bar, private FooFactory $factory) { $this->foo = $foo; }
    public function viaInterface() { return $this->foo->load(1); }
    public function viaFactory() { return $this->factory->create()->load(1); }
    public function unrelated() { return $this->bar->load(1); }
    public function unknown($x) { return $x->load(1); }
}
PHP,
            'app/code/Acme/Demo/Plugin/FooPlugin.php' => 'namespace Acme\Demo\Plugin; class FooPlugin { public function afterLoad($s, $r) { return $this->help($r); } private function help($r) { return $r; } }',
            'app/code/Acme/Demo/Plugin/Off.php' => 'namespace Acme\Demo\Plugin; class Off { public function beforeLoad($s) {} }',
            'app/code/Acme/Demo/Observer/Log.php' => 'namespace Acme\Demo\Observer; class Log { public function execute($o) {} }',
            'dev/tests/integration/tmp/sandbox/generated/code/Acme/Demo/Model/Foo/Interceptor.php' => 'namespace Acme\Demo\Model\Foo; class Interceptor extends \Acme\Demo\Model\Foo { public function load(int $id) { return parent::load($id); } }',
            'app/code/Acme/Demo/Test/Unit/FooTest.php' => <<<'PHP'
namespace Acme\Demo\Test\Unit;
class FooTest { private $foo;
    protected function setUp(): void { $this->foo = $this->om->getObject(\Acme\Demo\Model\Foo::class); }
    public function testLoad() { $this->foo->load(1); }
}
PHP,
            'app/code/Acme/Demo/etc/di.xml' => <<<'XML'
<config>
    <preference for="Acme\Demo\Api\FooInterface" type="Acme\Demo\Model\Foo"/>
    <type name="Acme\Demo\Api\FooInterface">
        <plugin name="p" type="Acme\Demo\Plugin\FooPlugin" sortOrder="7"/>
        <plugin name="off" type="Acme\Demo\Plugin\Off" disabled="true"/>
    </type>
</config>
XML,
            'app/code/Acme/Demo/etc/module.xml' => '<config><module name="Acme_Demo"/></config>',
            'app/code/Acme/Demo/Block/Info.php' => 'namespace Acme\Demo\Block; class Info { public function __construct(\Acme\Demo\Api\FooInterface $foo, \Acme\Other\Model\Thing $t) {} }',
            'app/code/Acme/Demo/view/frontend/layout/cms_index_index.xml' => "<page>\n<!-- Acme\Demo\Model\Bar -->\n<block class=\"Acme\Demo\Block\Info\"/></page>",
            'app/code/Acme/Other/etc/module.xml' => '<config><module name="Acme_Other"/></config>',
            'app/code/Acme/Other/Model/Thing.php' => 'namespace Acme\Other\Model; class Thing { public function run() { return new \Acme\Demo\Model\Bar(); } }',
            'app/code/Acme/Demo/etc/events.xml' => '<config><event name="acme_foo_load"><observer name="l" instance="Acme\Demo\Observer\Log"/></event></config>',
            'app/code/Acme/Demo/etc/webapi.xml' => '<routes><route url="/V1/foo/:id" method="GET"><service class="Acme\Demo\Api\FooInterface" method="load"/></route></routes>',
            'app/code/Acme/Demo/etc/crontab.xml' => '<config><group id="default"><job name="acme_job" instance="Acme\Demo\Model\Consumer" method="viaFactory"/></group></config>',
        ];
        foreach ($files as $path => $content) {
            $this->write($path, str_ends_with($path, '.php') ? "<?php\n$content\n" : $content);
        }
        $this->git('init', '-q');
        $this->commit();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg("$this->root-github"));
    }

    public function testFindsEveryKindOfDependent(): void
    {
        $graph = $this->analyzer()->symbol('Acme\Demo\Model\Foo::load', 1);
        $foo = 'Acme\Demo\Model\Foo::load';

        $this->assertEdge($graph, $foo, 'called by', 'Acme\Demo\Model\Consumer::viaInterface');
        $this->assertEdge($graph, $foo, 'called by', 'Acme\Demo\Model\Consumer::viaFactory');
        $this->assertEdge($graph, $foo, 'called by', 'Acme\Demo\Test\Unit\FooTest::testLoad');
        $this->assertEdge($graph, $foo, 'intercepted by', 'Acme\Demo\Plugin\FooPlugin::afterLoad');
        $this->assertEdge($graph, $foo, 'implements by DI', 'Acme\Demo\Api\FooInterface');
        $this->assertEdge($graph, 'event:acme_foo_load', 'observed by', 'Acme\Demo\Observer\Log::execute');
        self::assertSame(['route: GET /V1/foo/:id'], $graph->nodes[$foo]['entry']);
        self::assertSame(['cron: acme_job'], $graph->nodes['Acme\Demo\Model\Consumer::viaFactory']['entry']);
        self::assertTrue($graph->edges["$foo|Acme\\Demo\\Model\\Consumer::viaInterface|called by"]['certain']);
    }

    public function testLeavesOutUnrelatedCodeAndReportsUnknownReceivers(): void
    {
        $graph = $this->analyzer()->symbol('Acme\Demo\Model\Foo::load');

        self::assertArrayNotHasKey('Acme\Demo\Model\Consumer::unrelated', $graph->nodes);
        self::assertArrayNotHasKey('Acme\Demo\Plugin\Off::beforeLoad', $graph->nodes);
        self::assertArrayNotHasKey('Acme\Demo\Model\Foo\Interceptor::load', $graph->nodes);
        self::assertSame(['app/code/Acme/Demo/Model/Consumer.php:12'], $graph->unresolved['Acme\Demo\Model\Foo::load']);
    }

    public function testAnObjectCalledAsAFunction(): void
    {
        $this->write('app/code/Acme/Demo/Model/Tool.php', '<?php namespace Acme\Demo\Model; class Tool { public function __invoke() {} }');
        $methods = [
            'Property' => 'private Tool $tool; public function run() { return ($this->tool)(1); }',
            'Created' => 'public function run() { return (new Tool())(); }',
            'Variable' => 'public function run() { $tool = new Tool(); return $tool (1); }',
            'Element' => '/** @var Tool[] */ private array $tools; public function run() { return $this->tools[0](); }',
            'Named' => 'public function run(Tool $tool) { return $tool->__invoke(); }',
            'Other' => 'public function run(Foo $foo, callable $next, \Closure $end) { trim(""); $foo(); $next(); $end(); (static fn() => 1)(); }',
            'Unknown' => 'public function run($tool) { $tool->__invoke(); }',
        ];
        foreach ($methods as $class => $code) {
            $this->write("app/code/Acme/Demo/Model/$class.php", "<?php namespace Acme\Demo\Model; class $class { $code }");
        }
        $graph = $this->analyzer()->symbol('Acme\Demo\Model\Tool::__invoke', 1);

        $callers = array_map(static fn($edge) => $edge['to'], array_values($graph->edges));
        sort($callers);
        self::assertSame(array_map(static fn($class) => "Acme\Demo\Model\\$class::run", ['Created', 'Element', 'Named', 'Property', 'Variable']), $callers);
        // "$next()" is nearly always a closure, so it is not listed as a possible call.
        self::assertSame(['app/code/Acme/Demo/Model/Unknown.php:1'], $graph->unresolved['Acme\Demo\Model\Tool::__invoke']);
    }

    public function testCallThroughInterfaceIsOnlyPossibleWhenDiUsesAnotherClass(): void
    {
        $di = 'app/code/Acme/Demo/etc/di.xml';
        $this->write($di, str_replace('type="Acme\Demo\Model\Foo"', 'type="Acme\Demo\Model\Bar"', (string)file_get_contents("$this->root/$di")));
        $edges = $this->analyzer()->symbol('Acme\Demo\Model\Foo::load', 1)->edges;

        self::assertFalse($edges['Acme\Demo\Model\Foo::load|Acme\Demo\Model\Consumer::viaInterface|called by']['certain']);
    }

    public function testDiffReportsOnlyMethodsWhoseCodeChanged(): void
    {
        $this->replace('Model/Foo.php', 'return 1;', 'return 2;');
        $this->replace('Model/Bar.php', "<?php\n", "<?php\n// comment\n");
        $graph = $this->analyzer()->diff('HEAD');

        self::assertSame(['Acme\Demo\Model\Foo::other'], $this->changed($graph));
        self::assertStringContainsString('Model/Bar.php', implode($graph->skipped));
    }

    public function testDiffFollowsAPluginToTheMethodItChanges(): void
    {
        $this->replace('Plugin/FooPlugin.php', '{ return $r; }', '{ return 2 * $r; }');
        $graph = $this->analyzer()->diff('HEAD', 3);

        $this->assertEdge($graph, 'Acme\Demo\Plugin\FooPlugin::help', 'called by', 'Acme\Demo\Plugin\FooPlugin::afterLoad');
        $this->assertEdge($graph, 'Acme\Demo\Plugin\FooPlugin::afterLoad', 'changes result of', 'Acme\Demo\Api\FooInterface::load');
        $this->assertEdge($graph, 'Acme\Demo\Api\FooInterface::load', 'called by', 'Acme\Demo\Model\Consumer::viaInterface');
    }

    public function testDiffFindsRemovedMethodsAndTheirCallers(): void
    {
        $this->replace('Model/Bar.php', 'public function load(int $id) { return $id; }', '');
        $graph = $this->analyzer()->diff('HEAD');

        self::assertSame('removed', $graph->nodes['Acme\Demo\Model\Bar::load']['change']);
        $this->assertEdge($graph, 'Acme\Demo\Model\Bar::load', 'called by', 'Acme\Demo\Model\Consumer::unrelated');
    }

    public function testDiffFindsChangedXmlDeclarations(): void
    {
        $this->replace('etc/di.xml', 'sortOrder="7"', 'sortOrder="8"');
        $graph = $this->analyzer()->diff('HEAD');

        self::assertCount(1, $this->changed($graph));
        self::assertArrayHasKey('Acme\Demo\Api\FooInterface::load', $graph->nodes);
        self::assertArrayHasKey('Acme\Demo\Model\Consumer::viaInterface', $graph->nodes);
    }

    public function testDiffComparesWithTheBranchPoint(): void
    {
        $this->git('branch', 'base');
        $this->replace('Model/Foo.php', 'return 1;', 'return 2;');
        $this->commit();
        $this->git('checkout', '-q', 'base');
        $this->replace('Model/Bar.php', 'return $id;', 'return 5;');
        $this->commit();
        $this->git('checkout', '-q', '-');

        self::assertSame(['Acme\Demo\Model\Foo::other'], $this->changed($this->analyzer()->diff('base')));
    }

    public function testModuleGraph(): void
    {
        $graph = (new ModuleAnalyzer(new Project($this->root)))->module('Acme_Demo');
        $api = 'Acme\Demo\Api\FooInterface';

        $this->assertEdge($graph, 'route:GET /V1/foo/:id', 'runs', $api);
        $this->assertEdge($graph, 'cron:acme_job', 'runs', 'Acme\Demo\Model\Consumer');
        $this->assertEdge($graph, 'event:acme_foo_load', 'runs', 'Acme\Demo\Observer\Log');
        $this->assertEdge($graph, 'xml:app/code/Acme/Demo/view/frontend/layout/cms_index_index.xml', 'uses', 'Acme\Demo\Block\Info');
        self::assertSame(3, $graph->edges['xml:app/code/Acme/Demo/view/frontend/layout/cms_index_index.xml|Acme\Demo\Block\Info|uses']['line']);
        $this->assertEdge($graph, 'used by:Acme_Other', 'uses', 'Acme\Demo\Model\Bar');
        $this->assertEdge($graph, $api, 'implemented by', 'Acme\Demo\Model\Foo');
        $this->assertEdge($graph, $api, 'intercepted by', 'Acme\Demo\Plugin\FooPlugin');
        $this->assertEdge($graph, 'Acme\Demo\Model\Consumer', 'uses', 'Acme\Demo\Model\Foo');
        $this->assertEdge($graph, 'Acme\Demo\Block\Info', 'uses', 'needs:Acme_Other');
        self::assertArrayNotHasKey('Acme\Demo\Test\Unit\FooTest', $graph->nodes);
        self::assertSame(['Plugin\Off'], $graph->skipped);
        foreach ($graph->edges as $edge) {
            self::assertArrayHasKey($edge['from'], $graph->nodes);
            self::assertArrayHasKey($edge['to'], $graph->nodes);
        }
        self::assertGreaterThanOrEqual(0, min(array_column($graph->nodes, 'level')));
        self::assertStringContainsString('Web API: GET /V1/foo/:id', (new ModuleTextRenderer())->render($graph));
    }

    /** Spaces do not matter in GraphQL. The schemas of Magento use the first three spellings. */
    public function testModuleGraphFindsTheResolversOfTheSchema(): void
    {
        $fields = '';
        foreach (['@resolver(class: "%s")', '@resolver (class: "%s")', '@resolver(class:"%s")', '@resolver( class : "%s" )'] as $i => $directive) {
            $this->write("app/code/Acme/Demo/Model/Resolver/R$i.php", "<?php\nnamespace Acme\Demo\Model\Resolver; class R$i { public function resolve() {} }");
            $fields .= "    field$i: String " . sprintf($directive, '\\\\Acme\\\\Demo\\\\Model\\\\Resolver\\\\R' . $i) . "\n";
        }
        $this->write('app/code/Acme/Demo/etc/schema.graphqls', "type Query {\n$fields}\n");

        $graph = (new ModuleAnalyzer(new Project($this->root)))->module('Acme_Demo');

        for ($i = 0; $i < 4; $i++) {
            $this->assertEdge($graph, 'graphql', 'resolved by', "Acme\Demo\Model\Resolver\R$i");
            self::assertSame($i + 2, $graph->edges["graphql|Acme\Demo\Model\Resolver\R$i|resolved by"]['line']);
        }
    }

    public function testLargeModuleIsGroupedAndAFolderCanBeOpened(): void
    {
        for ($i = 0; $i <= ModuleAnalyzer::CLASS_LIMIT; $i++) {
            $this->write("app/code/Acme/Demo/Model/Many/C$i.php", "<?php\nnamespace Acme\Demo\Model\Many; class C$i { public function a() { return new \Acme\Demo\Model\Bar(); } }");
        }
        $module = static fn(string $root, ?string $folder) => (new ModuleAnalyzer(new Project($root)))->module('Acme_Demo', $folder);

        $grouped = $module($this->root, null);
        self::assertArrayHasKey('Acme\Demo\Model\Many\*', $grouped->nodes);
        self::assertArrayHasKey('all:Web API', $grouped->nodes);
        self::assertStringContainsString('Model/Many', implode($grouped->warnings));
        self::assertArrayHasKey('Acme\Demo\Model\Many\C7', $module($this->root, 'Model/Many')->nodes);

        $this->expectException(\InvalidArgumentException::class);
        $module($this->root, 'Nope');
    }

    public function testProjectMap(): void
    {
        $this->write('app/code/Acme/Demo/composer.json', '{"name": "acme/demo", "require": {}}');
        $this->write('app/code/Acme/Other/composer.json', '{"name": "acme/other", "require": {"acme/demo": "*"}}');
        $this->write('app/code/Acme/Other/etc/di.xml', '<config><type name="Acme\Demo\Model\Foo"><plugin name="x" type="Acme\Demo\Plugin\FooPlugin"/></type>'
            . '<preference for="Acme\Demo\Api\FooInterface" type="Acme\Demo\Model\Bar"/></config>');
        $this->write('app/code/Acme/Other/etc/events.xml', '<config><event name="acme_foo_load"><observer name="o" instance="Acme\Demo\Observer\Log"/></event></config>');
        $graph = (new ProjectAnalyzer(new Project($this->root)))->project();

        self::assertSame(['Acme_Demo', 'Acme_Other'], array_keys($graph->nodes));
        foreach (['uses', 'plugin on', 'preference for', 'observes'] as $relation) {
            $this->assertEdge($graph, 'Acme_Other', $relation, 'Acme_Demo');
        }
        self::assertFalse($graph->edges['Acme_Other|Acme_Demo|uses']['undeclared']);
        self::assertTrue($graph->edges['Acme_Demo|Acme_Other|uses']['undeclared']);
        $text = (new ProjectTextRenderer())->render($graph);
        self::assertStringContainsString("not named in composer.json\n- Acme_Demo: Acme_Other", $text);
        self::assertStringContainsString('Acme_Other, loaded last', str_replace('Bar from ', '', preg_replace('/ \([^)]*\)/', '', $text)));

        $this->write('app/etc/config.php', "<?php\nreturn ['modules' => ['Acme_Demo' => 1, 'Acme_Other' => 0]];");
        $graph = (new ProjectAnalyzer(new Project($this->root)))->project();
        self::assertSame(['Acme_Demo'], array_keys($graph->nodes));
        self::assertContains('1 disabled module is not drawn: Acme_Other', $graph->warnings);
    }

    public function testNetworkShowsEveryClassOfALargeModule(): void
    {
        $modules = new ModuleAnalyzer(new Project($this->root));
        $modules->module('Acme_Demo');
        self::assertNull($modules->network('Acme_Demo'));

        for ($i = 0; $i <= ModuleAnalyzer::CLASS_LIMIT; $i++) {
            $this->write("app/code/Acme/Demo/Model/Many/C$i.php", "<?php\nnamespace Acme\Demo\Model\Many; class C$i { public function a() { return new \Acme\Demo\Model\Bar(); } }");
        }
        $modules = new ModuleAnalyzer(new Project($this->root));
        $grouped = $modules->module('Acme_Demo');
        $network = $modules->network('Acme_Demo');

        self::assertArrayHasKey('Acme\Demo\Model\Many\C7', $network->nodes);
        self::assertArrayNotHasKey('Acme\Demo\Model\Many\*', $network->nodes);
        self::assertArrayHasKey('Acme\Demo\Model\Many\*', $grouped->nodes);
        self::assertStringContainsString('Many\\\\C7', (new HtmlRenderer())->render($grouped, null, $network));
    }

    public function testVirtualTypesAndArguments(): void
    {
        $this->virtualTypes();
        $foo = 'Acme\Demo\Model\Foo';
        $graph = $this->analyzer()->symbol("$foo::load", 1);
        // Acme\Other\Model\Uses asks for the interface, DI maps that to Bar, but di.xml gives this class a virtual type of Foo.
        self::assertTrue($graph->edges["$foo::load|Acme\Other\Model\Uses::go|called by"]['certain']);
        self::assertFalse($graph->edges["$foo::load|Acme\Demo\Model\Consumer::viaInterface|called by"]['certain']);
        $this->assertEdge($graph, "$foo::load", 'base of virtual type', 'acmeFoo');
        $this->assertEdge($graph, 'acmeFoo', 'passed by di.xml to', 'Acme\Other\Model\Uses');

        $module = (new ModuleAnalyzer(new Project($this->root)))->module('Acme_Demo');
        $this->assertEdge($module, 'xml:app/code/Acme/Demo/etc/config.xml', 'uses', 'acmeFoo');
        $this->assertEdge($module, 'acmeFoo', 'is a configured', $foo);
        $this->assertEdge($module, 'acmeFoo', 'receives', 'Acme\Demo\Block\Info');
        $this->assertEdge($module, 'Acme\Other\Model\Uses', 'receives', 'acmeFoo');
        self::assertArrayNotHasKey('some text', $module->nodes);
    }

    public function testDiffFindsChangedArguments(): void
    {
        $this->virtualTypes();
        $this->commit();
        $this->replace('etc/di.xml', '>some text<', '>other text<');
        $graph = $this->analyzer()->diff('HEAD');

        self::assertSame(['app/code/Acme/Demo/etc/di.xml argument options/label of acmeFoo'], $this->changed($graph));
        $this->assertEdge($graph, 'acmeFoo', 'passed by di.xml to', 'Acme\Other\Model\Uses');
    }

    public function testIndexGivesTheSameResultAndFollowsEdits(): void
    {
        mkdir("$this->root/var");
        $load = fn(): string => json_encode($this->analyzer()->symbol('Acme\Demo\Model\Foo::load')->toArray());
        $first = $load();
        self::assertFileExists("$this->root/var/impact-graph/index");
        self::assertSame($first, $load());

        $this->replace('Model/Consumer.php', 'return $this->foo->load(1);', 'return 1;');
        self::assertStringNotContainsString('viaInterface', $load());

        file_put_contents("$this->root/var/impact-graph/index", 'broken');
        self::assertStringContainsString('viaFactory', $load());
    }

    public function testNoIndex(): void
    {
        mkdir("$this->root/var");
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/impact-graph') . ' symbol '
            . escapeshellarg('Acme\Demo\Model\Foo::load') . ' --path=' . escapeshellarg($this->root);
        $without = shell_exec("$command --no-index");
        self::assertStringContainsString('viaFactory', $without);
        self::assertDirectoryDoesNotExist("$this->root/var/impact-graph");

        self::assertSame($without, shell_exec($command));
        self::assertFileExists("$this->root/var/impact-graph/index");
    }

    public function testProjectReachedThroughASymlink(): void
    {
        symlink($this->root, "$this->root-link");
        try {
            $graph = (new ModuleAnalyzer(new Project("$this->root-link")))->module('Acme_Demo');
        } finally {
            unlink("$this->root-link");
        }
        self::assertSame('app/code/Acme/Demo/Block/Info.php', $graph->nodes['Acme\Demo\Block\Info']['file']);
        self::assertArrayHasKey('xml:app/code/Acme/Demo/view/frontend/layout/cms_index_index.xml', $graph->nodes);
    }

    public function testBaseCannotBeAGitOption(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->analyzer()->diff('--output=/tmp/x');
    }

    public function testHtmlEscapesItsData(): void
    {
        $graph = new Graph();
        $graph->title = '<b>';
        $graph->node('</script><script>alert(1)</script>', 0, 'method');
        $html = (new HtmlRenderer())->render($graph);

        self::assertStringNotContainsString('<script>alert', $html);
        self::assertStringNotContainsString('<b>', $html);
    }

    public function testPluginOrderFollowsLoadOrderSortOrderAndAround(): void
    {
        $plugin = static fn(string $name, string $body) => "namespace Acme\\Other\\Plugin; class $name { $body }";
        $this->write('app/code/Acme/Other/Plugin/Wrap.php', "<?php\n" . $plugin('Wrap', 'public function aroundLoad($s, $p, $id) { return $p($id); } public function beforeLoad($s) {}'));
        $this->write('app/code/Acme/Other/Plugin/Last.php', "<?php\n" . $plugin('Last', 'public function beforeLoad($s) {} public function afterLoad($s, $r) { return $r; }'));
        $this->write('app/code/Acme/Other/etc/di.xml', '<config><type name="Acme\Demo\Model\Foo"><plugin name="last" type="Acme\Other\Plugin\Last" sortOrder="9"/>'
            . '<plugin name="wrap" type="Acme\Other\Plugin\Wrap" sortOrder="8"/></type></config>');
        $this->write('app/code/Acme/Other/etc/frontend/di.xml', '<config><type name="Acme\Demo\Model\Foo"><plugin name="wrap" disabled="true"/></type></config>');
        $variants = $this->analyzer()->symbol('Acme\Demo\Model\Foo::load')->pluginOrder['Acme\Demo\Model\Foo::load']['variants'];
        $steps = static fn(array $v) => array_map(static fn($s) => trim(substr((string)strrchr((string)$s['plugin'], '\\'), 1) . ' ' . $s['kind']), $v['steps']);

        self::assertSame(['global'], $variants[0]['areas']);
        self::assertSame(['Wrap before', 'Wrap around, until $proceed()', 'Last before', 'original method', 'Last after',
            'Wrap around, after $proceed()', 'FooPlugin after'], $steps($variants[0]));
        self::assertSame(['frontend'], $variants[1]['areas']);
        self::assertSame(['Last before', 'original method', 'FooPlugin after', 'Last after'], $steps($variants[1]));
    }

    public function testLastLoadedPreferenceWinsAndDisabledModulesAreIgnored(): void
    {
        $this->write('app/code/Acme/Other/etc/di.xml', '<config><preference for="Acme\Demo\Api\FooInterface" type="Acme\Demo\Model\Bar"/></config>');
        $winner = fn() => array_map(static fn($c) => $c['winner']['module'], array_values($this->analyzer()->symbol('Acme\Demo\Model\Foo::load')->conflicts));

        self::assertSame(['Acme_Other'], $winner());
        $this->write('app/code/Acme/Other/etc/module.xml', '<config><module name="Acme_Other"/></config>');
        $this->write('app/code/Acme/Demo/etc/module.xml', '<config><module name="Acme_Demo"><sequence><module name="Acme_Other"/></sequence></module></config>');
        self::assertSame(['Acme_Demo'], $winner());
        $this->write('app/etc/config.php', "<?php\nreturn ['modules' => ['Acme_Demo' => 1, 'Acme_Other' => 1]];");
        self::assertSame(['Acme_Other'], $winner());
        $this->write('app/etc/config.php', "<?php\nreturn ['modules' => ['Acme_Demo' => 1, 'Acme_Other' => 0]];");
        self::assertSame([], $winner());
    }

    public function testChangedCodeInADisabledModuleIsStillAnalyzed(): void
    {
        $this->write('app/etc/config.php', "<?php\nreturn ['modules' => ['Acme_Demo' => 0]];");
        $graph = $this->analyzer()->symbol('Acme\Demo\Model\Foo::load');

        $this->assertEdge($graph, 'Acme\Demo\Model\Foo::load', 'intercepted by', 'Acme\Demo\Plugin\FooPlugin::afterLoad');
        self::assertStringContainsString('Acme_Demo is disabled', implode($graph->warnings));
    }

    public function testChecklist(): void
    {
        $check = $this->analyzer()->symbol('Acme\Demo\Model\Foo')->check;

        self::assertSame(['Acme\Demo\Model\Foo::other'], $check['untested']);
        self::assertContains(['label' => 'cron: acme_job', 'node' => 'Acme\Demo\Model\Consumer::viaFactory'], $check['entryPoints']);
        self::assertSame([['kind' => 'unit', 'command' => "vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist 'app/code/Acme/Demo/Test/Unit/FooTest.php'",
            'file' => 'app/code/Acme/Demo/Test/Unit/FooTest.php']], $check['commands']);
    }

    public function testChecklistHasChangedTests(): void
    {
        $test = 'dev/tests/integration/testsuite/Acme/NewTest.php';
        $this->write($test, "<?php\nclass NewTest { public function testIt() {} }\n");
        $this->git('add', '.');

        self::assertSame(["cd 'dev/tests/integration' && ../../../vendor/bin/phpunit -c phpunit.xml.dist 'testsuite/Acme/NewTest.php'"],
            array_column($this->analyzer()->diff('HEAD')->check['commands'], 'command'));
    }

    public function testEditorLinksCanBeLeftOut(): void
    {
        $graph = $this->analyzer()->symbol('Acme\Demo\Model\Foo::load');

        self::assertStringContainsString('"editorRoot":"/home/me/shop"', (new HtmlRenderer())->render($graph, '/home/me/shop'));
        self::assertStringContainsString('"editorRoot":null', (new HtmlRenderer())->render($graph));
        self::assertStringNotContainsString($this->root, (new HtmlRenderer())->render($graph));
    }

    public function testObserverDisabledByAnotherModule(): void
    {
        $this->write('app/code/Acme/Other/etc/events.xml', '<config><event name="acme_foo_load"><observer name="l" disabled="true"/></event></config>');
        self::assertArrayNotHasKey('Acme\Demo\Observer\Log::execute', $this->analyzer()->symbol('Acme\Demo\Model\Foo::load')->nodes);
    }

    public function testEveryDispatcherOfAnEvent(): void
    {
        $this->replace('Model/Foo.php', 'public function other() { return 1; }',
            "public function other() {\n\$this->events->dispatch('acme_foo_load');\n}");
        $graph = $this->analyzer()->symbol('Acme\Demo\Observer\Log::execute');

        $this->assertEdge($graph, 'event:acme_foo_load', 'dispatched by', 'Acme\Demo\Model\Foo::load');
        $this->assertEdge($graph, 'event:acme_foo_load', 'dispatched by', 'Acme\Demo\Model\Foo::other');
    }

    public function testCodeOfAParentClassComesBeforeAnInterface(): void
    {
        $this->write('app/code/Acme/Demo/Model/Child.php', "<?php\nnamespace Acme\Demo\Model; class Middle extends Foo {}\nclass Child extends Middle implements \Acme\Demo\Api\FooInterface { public function go() { return \$this->load(1); } }");
        $this->assertEdge($this->analyzer()->symbol('Acme\Demo\Model\Foo::load', 1), 'Acme\Demo\Model\Foo::load', 'called by', 'Acme\Demo\Model\Child::go');
    }

    public function testFileMovedToAnotherArea(): void
    {
        $this->write('app/code/Acme/Other/etc/frontend/di.xml', '<config><type name="Acme\Demo\Model\Foo"><plugin name="x" type="Acme\Demo\Plugin\FooPlugin"/></type></config>');
        $this->git('add', '.');
        $this->commit();
        mkdir("$this->root/app/code/Acme/Other/etc/adminhtml");
        $this->git('mv', 'app/code/Acme/Other/etc/frontend/di.xml', 'app/code/Acme/Other/etc/adminhtml/di.xml');

        self::assertNotSame([], $this->changed($this->analyzer()->diff('HEAD')));
    }

    public function testDiArgumentForAnotherParameterIsNotCertain(): void
    {
        $this->write('app/code/Acme/Demo/Model/Two.php', "<?php\nnamespace Acme\Demo\Model; use Acme\Demo\Api\FooInterface;\nclass Two { public function __construct(private FooInterface \$left, private FooInterface \$right) {} public function go() { return \$this->right->load(1); } }");
        $this->write('app/code/Acme/Other/Model/Foo2.php', '<?php namespace Acme\Other\Model; class Foo2 implements \Acme\Demo\Api\FooInterface { public function load(int $id) { return 2; } }');
        $this->write('app/code/Acme/Other/etc/di.xml', '<config><type name="Acme\Demo\Model\Two"><arguments><argument name="left" xsi:type="object">Acme\Other\Model\Foo2</argument></arguments></type></config>');
        $edge = 'Acme\Other\Model\Foo2::load|Acme\Demo\Model\Two::go|called by';
        self::assertFalse($this->analyzer()->symbol('Acme\Other\Model\Foo2::load', 1)->edges[$edge]['certain']);

        $di = "$this->root/app/code/Acme/Other/etc/di.xml";
        $this->write('app/code/Acme/Other/etc/di.xml', str_replace('</arguments>', '<argument name="right" xsi:type="object">Acme\Other\Model\Foo2</argument></arguments>', (string)file_get_contents($di)));
        self::assertTrue($this->analyzer()->symbol('Acme\Other\Model\Foo2::load', 1)->edges[$edge]['certain']);
    }

    public function testLinkedModulesAndPackagesWithSeveralModules(): void
    {
        rename("$this->root/app/code/Acme/Other", "$this->root/other");
        symlink("$this->root/other", "$this->root/app/code/Acme/Other");
        $this->write('vendor/acme/many/One/etc/module.xml', '<config><module name="Acme_One"/></config>');
        $this->write('vendor/composer/installed.json', '{"packages": [{"name": "acme/many", "autoload": {"files": ["One/registration.php"]}}]}');
        $graph = (new ProjectAnalyzer(new Project($this->root)))->project();

        self::assertEqualsCanonicalizing(['Acme_Demo', 'Acme_One', 'Acme_Other'], array_keys($graph->nodes));
        $this->assertEdge($graph, 'Acme_Other', 'uses', 'Acme_Demo');
        $this->assertEdge($graph, 'Acme_Demo', 'uses', 'Acme_Other');
    }

    public function testNewModuleIsPutWhereItsSequenceNeedsIt(): void
    {
        $this->write('app/etc/config.php', "<?php\nreturn ['modules' => ['Acme_Demo' => 1, 'Acme_Off' => 0]];");
        $this->write('app/code/Acme/Demo/etc/module.xml', '<config><module name="Acme_Demo"><sequence><module name="Acme_Other"/></sequence></module></config>');

        self::assertSame(['Acme_Other' => true, 'Acme_Demo' => true, 'Acme_Off' => false], (new Project($this->root))->moduleOrder());
    }

    public function testDiffFindsAPluginDisabledInAnArea(): void
    {
        $this->write('app/code/Acme/Demo/etc/frontend/di.xml', '<config><type name="Acme\Demo\Api\FooInterface"><plugin name="p"/></type></config>');
        $this->git('add', '.');
        $this->commit();
        $this->write('app/code/Acme/Demo/etc/frontend/di.xml', '<config><type name="Acme\Demo\Api\FooInterface"><plugin name="p" disabled="true"/></type></config>');

        self::assertArrayHasKey('Acme\Demo\Api\FooInterface::load', $this->analyzer()->diff('HEAD')->nodes);
    }

    public function testCallOnAClassIsAffectedByAPluginOnItsInterface(): void
    {
        $this->write('app/code/Acme/Demo/Model/Direct.php', "<?php\nnamespace Acme\Demo\Model; class Direct { public function __construct(private Foo \$foo) {} public function go() { return \$this->foo->load(1); } }");
        $graph = $this->analyzer()->symbol('Acme\Demo\Plugin\FooPlugin::afterLoad', 3);
        $this->assertEdge($graph, 'Acme\Demo\Api\FooInterface::load', 'called by', 'Acme\Demo\Model\Direct::go');
    }

    public function testMagentoInASubfolderOfTheRepository(): void
    {
        $outer = $this->root;
        exec('rm -rf ' . escapeshellarg("$outer/.git") . ' && mkdir ' . escapeshellarg("$outer-repo"));
        rename($outer, "$outer-repo/src");
        rename("$outer-repo", $outer);
        $this->git('init', '-q');
        $this->commit();
        $foo = "$outer/src/app/code/Acme/Demo/Model/Foo.php";
        file_put_contents($foo, str_replace('return 1;', 'return 2;', (string)file_get_contents($foo)));
        $graph = (new Analyzer(new Project("$outer/src")))->diff('HEAD');

        self::assertSame(['Acme\Demo\Model\Foo::other'], $this->changed($graph));
        self::assertSame('changed', $graph->nodes['Acme\Demo\Model\Foo::other']['change']);
    }

    public function testChangedObserverDeclaration(): void
    {
        $this->write('app/code/Acme/Demo/etc/events.xml', '<config><event name="acme_foo_load"><observer name="l" instance="Acme\Demo\Observer\Log"/><observer name="again" instance="Acme\Demo\Observer\Log"/></event></config>');
        $graph = $this->analyzer()->diff('HEAD');

        self::assertCount(1, $this->changed($graph));
        self::assertArrayHasKey('Acme\Demo\Observer\Log::execute', $graph->nodes);
    }

    public function testEventNameInACommentIsNotADispatch(): void
    {
        $this->replace('Model/Bar.php', '{ return $id; }', "{ // ->dispatch('acme_foo_load')\nreturn \$id; }");
        self::assertArrayNotHasKey('Acme\Demo\Model\Bar::load', $this->analyzer()->symbol('Acme\Demo\Observer\Log::execute')->nodes);
    }

    public function testThisInAnAnonymousClass(): void
    {
        $this->replace('Model/Foo.php', 'public function other() { return 1; }',
            'public function other() { return new class { public function load($i) { return 1; } public function x() { return $this->load(1); } }; }');
        self::assertArrayNotHasKey('Acme\Demo\Model\Foo::other', $this->analyzer()->symbol('Acme\Demo\Model\Foo::load', 1)->nodes);
    }

    public function testDamagedIndexEntry(): void
    {
        mkdir("$this->root/var");
        $expected = $this->analyzer()->symbol('Acme\Demo\Model\Foo::load')->toArray();
        gc_collect_cycles();
        $file = "$this->root/var/impact-graph/index";
        $data = unserialize((string)gzinflate((string)file_get_contents($file)));
        foreach ($data['entries'] as &$entry) {
            $entry[1] = serialize([null]);
        }
        unset($entry);
        file_put_contents($file, gzdeflate(serialize($data)));

        self::assertEquals($expected, $this->analyzer()->symbol('Acme\Demo\Model\Foo::load')->toArray());
    }

    public function testCommandsAndTheirOutput(): void
    {
        self::assertStringContainsString('## Modules that most others depend on', $this->impact('project')[1]);
        [$code, $module] = $this->impact('module', 'Acme_Demo');
        self::assertSame(0, $code);
        self::assertStringContainsString('What starts it', $module);
        self::assertStringNotContainsString('Bar', $this->impact('module', 'Acme_Demo', 'Plugin')[1]);

        $file = "$this->root/page.html";
        self::assertSame([0, ''], $this->impact('symbol', 'Acme\Demo\Model\Foo::load', '--format=html', "--output=$file", '--editor-path=/on/my/machine/'));
        self::assertStringContainsString('"editorRoot":"/on/my/machine"', (string)file_get_contents($file));

        for ($i = 0; $i < 81; $i++) {
            $this->write("app/code/Acme/Demo/Model/Many/C$i.php", "<?php\nnamespace Acme\\Demo\\Model\\Many; class C$i { public function run() {} }\n");
        }
        self::assertStringContainsString('"network":{', $this->impact('module', 'Acme_Demo', '--format=html')[1]);
        self::assertStringContainsString('"network":null', $this->impact('project', '--format=html')[1]);
    }

    public function testArgumentsThatAreNotUnderstoodShowTheHelp(): void
    {
        foreach ([[], ['nope'], ['module'], ['symbol'], ['pr'], ['pr', 'main'], ['diff', '--nope'], ['diff', '--nope=1'],
            ['diff', '--format=xml'], ['diff', '--editor=vim']] as $arguments) {
            [$code, $output] = $this->impact(...$arguments);
            self::assertSame(2, $code, implode(' ', $arguments));
            self::assertStringStartsWith('Draws a Magento 2 project', $output);
        }
        self::assertSame(0, $this->impact('--help')[0]);
        self::assertSame([1, 'Class not found: Acme\Nope'], $this->impact('symbol', 'Acme\Nope'));
    }

    public function testMcpServerOfTheCommandLine(): void
    {
        $command = 'echo ' . escapeshellarg('{"jsonrpc":"2.0","id":7,"method":"ping"}') . ' | '
            . implode(' ', array_map('escapeshellarg', [PHP_BINARY, dirname(__DIR__) . '/bin/impact-graph', 'mcp', "--path=$this->root"]));
        self::assertSame('{"jsonrpc":"2.0","id":7,"result":{}}' . "\n", shell_exec($command));
    }

    public function testAProjectOfAnotherPlatformIsNotFound(): void
    {
        $shopware = "$this->root-github";
        mkdir("$shopware/vendor/shopware/core", 0777, true);
        mkdir("$shopware/bin");
        touch("$shopware/bin/console");
        $message = "No Magento project found at or above: $shopware";
        self::assertSame([1, $message], $this->impact('diff', "--path=$shopware"));
        $map = static fn(array $arguments): array => (new McpServer($shopware))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'magento_project_map', 'arguments' => $arguments]])['result'];
        self::assertSame(['content' => [['type' => 'text', 'text' => $message]], 'isError' => true], $map([]));
        self::assertArrayNotHasKey('isError', $map(['path' => $this->root]));
    }

    public function testMcpServer(): void
    {
        $server = new McpServer($this->root);
        $call = static fn(string $method, array $params = []): ?array
            => $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);

        self::assertSame('2025-06-18', $call('initialize', ['protocolVersion' => '2025-06-18'])['result']['protocolVersion']);
        self::assertNull($server->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
        self::assertCount(4, $call('tools/list')['result']['tools']);
        self::assertSame(-32601, $call('nope')['error']['code']);
        self::assertSame(-32700, $server->handle(null)['error']['code']);

        $found = $call('tools/call', ['name' => 'magento_impact_of_symbol', 'arguments' => ['symbol' => '\Acme\Demo\Model\Foo::load']]);
        self::assertStringContainsString('FooPlugin::afterLoad', $found['result']['content'][0]['text']);
        $module = $call('tools/call', ['name' => 'magento_module_graph', 'arguments' => ['module' => 'Acme_Demo']]);
        self::assertStringContainsString('What starts it', $module['result']['content'][0]['text']);
        $missing = $call('tools/call', ['name' => 'magento_impact_of_symbol', 'arguments' => ['symbol' => 'Acme\Nope']]);
        self::assertTrue($missing['result']['isError']);
    }

    public function testTextReportNamesUncertainty(): void
    {
        $text = (new TextRenderer())->render($this->analyzer()->symbol('Acme\Demo\Model\Foo::load'));

        self::assertStringContainsString('unknown type', $text);
        self::assertStringContainsString('after plugin, global, sortOrder 7', $text);
    }

    public function testE2eTestsAreFoundByTheLinesOfTheBaseVersion(): void
    {
        // In the base version load() is on lines 5-8 and other() on line 9. Now load() is on lines 8-11.
        $this->replace('Model/Foo.php', '    public function load(', "    // one\n    // two\n    // three\n    public function load(");
        $this->replace('Model/Foo.php', 'return $id;', 'return 2 * $id;');
        $e2e = $this->e2e([['cart', 'adds'], ['cart', 'removes']], [self::FOO => [6 => [0], 9 => [1]]]);

        self::assertSame([['runner' => 'cypress', 'spec' => 'src/app/code/Acme/Demo/Test/Cypress/cart.cy.js', 'title' => 'cart > adds', 'project' => null,
            'exact' => true, 'methods' => ['Acme\Demo\Model\Foo::load']]], $e2e['tests']);
        self::assertSame([], $e2e['without']);
        self::assertSame('2026-01-01T00:00:00.000Z', $e2e['startedAt']);
    }

    public function testE2eRetriesOfOneTestAreOneEntry(): void
    {
        $this->replace('Model/Foo.php', 'return $id;', 'return 2 * $id;');

        self::assertCount(1, $this->e2e([['cart', 'adds'], ['cart', 'adds'], ['cart', 'adds']], [self::FOO => [6 => [0, 1], 7 => [2]]])['tests']);
    }

    public function testE2eTestsOfANewMethodComeFromTheCodeThatUsesIt(): void
    {
        $this->replace('Model/Bar.php', 'class Bar {', "class Bar {\n    public function fresh() { return 1; }\n");
        $this->replace('Model/Consumer.php', 'return $this->bar->load(1);', 'return $this->bar->fresh();');
        // Line 3 of Bar.php is fresh() now. The report knows it as load().
        $e2e = $this->e2e([['cart', 'adds'], ['cart', 'removes']],
            ['app/code/Acme/Demo/Model/Consumer.php' => [11 => [0]], 'app/code/Acme/Demo/Model/Bar.php' => [3 => [1]]]);

        self::assertContains(['method' => 'Acme\Demo\Model\Bar::fresh', 'reason' => EndToEndTests::IS_NEW], $e2e['without']);
        self::assertSame([['cart > adds', true, ['Acme\Demo\Model\Consumer::unrelated']]], $this->brief($e2e['tests']));
    }

    public function testE2eTestsOfANewMethodThatOnlyATemplateUses(): void
    {
        $template = 'app/code/Acme/Demo/view/frontend/templates/bar.phtml';
        $this->replace('Model/Bar.php', 'class Bar {', "class Bar {\n    public function fresh() { return 1; }\n");
        $this->write($template, "<?php /** @var \\Acme\\Demo\\Model\\Bar \$bar */ ?>\n<b><?= \$bar->fresh() ?></b>\n");

        self::assertSame([['cart > adds', false, [$template]]], $this->brief($this->e2e([['cart', 'adds']], [$template => [2 => [0]]])['tests']));
    }

    public function testFilesThatSayNothingAreNamedWithTheReason(): void
    {
        $this->write('app/code/Acme/Demo/etc/acl.xml', '<config/>');
        $this->write('app/code/Acme/Demo/etc/crontab.xml', (string)file_get_contents("$this->root/app/code/Acme/Demo/etc/crontab.xml") . "\n");
        $this->write('app/code/Acme/Other/etc/events.xml', '<config>');
        $this->git('add', '-A');
        $graph = $this->analyzer()->diff('HEAD');
        self::assertSame(['app/code/Acme/Demo/etc/acl.xml: file type is not analysed',
            'app/code/Acme/Demo/etc/crontab.xml: no plugin, preference, observer, cron or route declaration changed',
            'app/code/Acme/Other/etc/events.xml: no plugin, preference, observer, cron or route declaration changed'], $graph->skipped);
        self::assertContains('app/code/Acme/Other/etc/events.xml could not be read: invalid XML', $graph->warnings);
    }

    public function testAChangedFileOfAnotherTypeIsNotRead(): void
    {
        $data = 'app/code/Acme/Demo/Setup/data.csv';
        $size = 32 << 20;
        $this->write($data, str_repeat(str_repeat('x', 1023) . "\n", $size >> 10));
        $this->commit();
        file_put_contents("$this->root/$data", "last\n", FILE_APPEND);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $graph = $this->analyzer()->diff('HEAD');

        self::assertSame(["$data: file type is not analysed"], $graph->skipped);
        self::assertLessThan($size, memory_get_peak_usage() - $before);
    }

    public function testAFileThatBecomesADeclarationFileAddsItsDeclarations(): void
    {
        $directory = "$this->root/app/code/Acme/Demo/etc";
        rename("$directory/di.xml", "$directory/di.xml.sample");
        $this->commit();
        rename("$directory/di.xml.sample", "$directory/di.xml");
        $this->git('add', '-A');
        $changed = array_filter($this->analyzer()->diff('HEAD')->nodes, static fn($n) => $n['level'] === 0);
        self::assertSame(['plugin p on Acme\Demo\Api\FooInterface' => 'added', 'plugin off on Acme\Demo\Api\FooInterface' => 'added',
            'preference for Acme\Demo\Api\FooInterface' => 'added'], array_column($changed, 'change', 'label'));
    }

    public function testE2eTestsOfAChangedTemplate(): void
    {
        [$changed, $removed, $old, $new, $html, $added] = array_map(static fn($name) => "app/code/Acme/Demo/view/frontend/templates/$name.phtml",
            ['changed', 'removed', 'old', 'new', 'html', 'added']);
        foreach ([$changed, $removed, $old, $html] as $template) {
            $this->write($template, "<p>$template</p>\n<?= 1 ?>\n");
        }
        $this->commit();
        $this->write($changed, "<p>A line above</p>\n<p>$changed</p>\n<?= 1 ?>\n");
        $this->write($html, "<p>Other text</p>\n");
        $this->write($added, "<?= 1 ?>\n");
        unlink("$this->root/$removed");
        rename("$this->root/$old", "$this->root/$new");
        $this->git('add', '-A');
        $attempts = array_map(static fn($name) => ['cart', $name], ['changed', 'removed', 'old', 'new']);
        $graph = $this->analyzer()->diff('HEAD', 2, $this->coverage($attempts, [$changed => [2 => [0]], $removed => [2 => [1]], $old => [2 => [2]], $new => [2 => [3]]], measured: [$html => []]));

        self::assertEqualsCanonicalizing([$changed, $removed, $new, $html, $added], $this->changed($graph));
        self::assertSame([], $graph->skipped);
        self::assertSame(['changed', 'removed', 'added'], array_map(static fn($id) => $graph->nodes[$id]['change'], [$changed, $removed, $added]));
        self::assertSame(['kind' => 'template', 'label' => 'changed.phtml', 'file' => $changed], array_intersect_key($graph->nodes[$changed], ['kind' => 0, 'label' => 0, 'file' => 0]));
        self::assertEqualsCanonicalizing([['cart > changed', true, [$changed]], ['cart > removed', true, [$removed]], ['cart > old', true, [$new]]],
            $this->brief($graph->check['e2e']['tests']));
        self::assertEqualsCanonicalizing([['method' => $added, 'reason' => EndToEndTests::IS_NEW], ['method' => $html, 'reason' => EndToEndTests::NOT_IN_REPORT]],
            $graph->check['e2e']['without']);
        self::assertNull($graph->nodes[$removed]['file'], 'no link to a file that is gone');
        self::assertSame(1, $graph->nodes[$changed]['coverage']['tests']);
        self::assertNull($graph->nodes[$added]['coverage']);
    }

    public function testDiffWithATemplateDoesNotSayWhatItDidNotLookUp(): void
    {
        $template = 'app/code/Acme/Demo/view/frontend/templates/changed.phtml';
        $this->write($template, "<?= 1 ?>\n");
        $this->write('app/etc/config.php', "<?php return ['modules' => ['Acme_Demo' => 0]];");
        $this->git('add', '-A');
        $graph = $this->analyzer()->diff('HEAD');
        $text = (new TextRenderer())->render($graph);

        self::assertStringContainsString("## Added: $template", $text);
        self::assertStringNotContainsString('nothing found that depends on it', $text);
        self::assertStringContainsString('does not follow what renders a changed template', $text);
        self::assertSame([], $graph->check['untested'], 'PHPUnit tests do not call templates');
        self::assertStringContainsString('Acme_Demo is disabled', implode($graph->warnings));
    }

    public function testE2eTestsOfACallerAreLessExact(): void
    {
        $this->replace('Model/Foo.php', 'return $id;', 'return 2 * $id;');
        $e2e = $this->e2e([['cart', 'adds']], ['app/code/Acme/Demo/Model/Consumer.php' => [9 => [0]]]);

        self::assertSame([['cart > adds', false, ['Acme\Demo\Model\Consumer::viaInterface']]], $this->brief($e2e['tests']));
        self::assertSame([['method' => 'Acme\Demo\Model\Foo::load', 'reason' => EndToEndTests::NOT_IN_REPORT]], $e2e['without']);
    }

    public function testE2eMeasuredMethodThatNoTestRan(): void
    {
        $this->replace('Model/Foo.php', 'return $id;', 'return 2 * $id;');
        // Line 6 ran, but outside of any test. A caller that ran does not help: the report knows that load() did not.
        $e2e = $this->e2e([['cart', 'adds']], [self::FOO => [6 => ['unattributed'], 9 => [0]], 'app/code/Acme/Demo/Model/Consumer.php' => [9 => [0]]]);

        self::assertSame([], $e2e['tests']);
        self::assertSame([['method' => 'Acme\Demo\Model\Foo::load', 'reason' => EndToEndTests::NOT_RUN]], $e2e['without']);
    }

    public function testE2eTestsOfARemovedMethodAndAMovedFile(): void
    {
        $this->replace('Model/Foo.php', "    public function other() { return 1; }\n", '');
        mkdir("$this->root/app/code/Acme/Demo/Model/Moved");
        rename("$this->root/app/code/Acme/Demo/Model/Bar.php", "$this->root/app/code/Acme/Demo/Model/Moved/Bar.php");
        $this->replace('Model/Moved/Bar.php', 'return $id;', 'return 2 * $id;');
        $this->git('add', '-A');
        $e2e = $this->e2e([['cart', 'adds'], ['cart', 'removes']], [self::FOO => [9 => [0]], 'app/code/Acme/Demo/Model/Bar.php' => [2 => [1]]]);

        self::assertContains(['cart > adds', true, ['Acme\Demo\Model\Foo::other']], $this->brief($e2e['tests']));
        self::assertContains(['cart > removes', true, ['Acme\Demo\Model\Bar::load']], $this->brief($e2e['tests']));
    }

    public function testE2eTestsOfAChangedXmlDeclaration(): void
    {
        $this->replace('etc/di.xml', 'sortOrder="7"', 'sortOrder="8"');
        $this->write('app/code/Acme/Demo/etc/di.xml', str_replace('<type name="Acme\Demo\Api\FooInterface">', '<type name="Acme\Demo\Model\Foo">',
            (string)file_get_contents("$this->root/app/code/Acme/Demo/etc/di.xml")));

        $e2e = $this->e2e([['cart', 'adds']], [self::FOO => [6 => [0]]]);

        self::assertSame([['cart > adds', false, ['Acme\Demo\Model\Foo::load']]], $this->brief($e2e['tests']));
        self::assertSame([], $e2e['without']);
    }

    public function testE2eReportOlderThanTheCode(): void
    {
        $this->replace('Model/Foo.php', 'return $id;', 'return 2 * $id;');
        $e2e = $this->e2e([['cart', 'adds']], [self::FOO => [6 => [0]]]);
        self::assertSame([self::FOO], $e2e['changedAfterRun']);

        $e2e = $this->e2e([['cart', 'adds']], [self::FOO => [6 => [0]]], '2099-01-01T00:00:00.000Z');
        self::assertSame([], $e2e['changedAfterRun']);
    }

    public function testE2eMethodThatATestRanIsNotCalledUntested(): void
    {
        $report = $this->coverage([['cart', 'adds']], [self::FOO => [9 => [0]]]);
        $check = $this->analyzer()->symbol('Acme\Demo\Model\Foo', 2, $report)->check;

        self::assertSame([], $check['untested']);
        self::assertSame(['Acme\Demo\Model\Foo::other'], $this->analyzer()->symbol('Acme\Demo\Model\Foo')->check['untested']);
        self::assertArrayNotHasKey('e2e', $this->analyzer()->symbol('Acme\Demo\Model\Foo')->check);
    }

    public function testE2eTestsOfASymbolWithUncommittedChanges(): void
    {
        // The change moves load() from lines 5-8 to 8-11, and other() was on line 9.
        $this->replace('Model/Foo.php', '    public function load(', "    // one\n    // two\n    // three\n    public function load(");
        $report = $this->coverage([['cart', 'adds'], ['cart', 'removes']], [self::FOO => [6 => [0], 9 => [1]]]);
        $tests = fn(): array => $this->brief($this->analyzer()->symbol('Acme\Demo\Model\Foo::load', 2, $report)->check['e2e']['tests']);

        self::assertSame([['cart > adds', true, ['Acme\Demo\Model\Foo::load']]], $tests());

        // Without git there is only the current code.
        exec('rm -rf ' . escapeshellarg("$this->root/.git"));
        self::assertSame([['cart > removes', true, ['Acme\Demo\Model\Foo::load']]], $tests());
    }

    public function testE2eFilesOfDifferentRunsAreRefused(): void
    {
        $this->coverage([['cart', 'adds']], []);
        $php = "$this->root/coverage/attribution/php.json";
        file_put_contents($php, str_replace('"run":"r"', '"run":"next"', (string)file_get_contents($php)));

        $this->expectExceptionMessage('different runs');
        new CoverageReport("$this->root/coverage");
    }

    public function testE2eProjectCanBeCalledZero(): void
    {
        $this->coverage([['cart', 'adds'], ['cart', 'removes']], [self::FOO => [6 => [0, 1]]]);
        $index = "$this->root/coverage/attribution/index.json";
        $data = json_decode((string)file_get_contents($index), true);
        [$data['attempts'][0]['project'], $data['attempts'][1]['project']] = ['0', ''];
        file_put_contents($index, json_encode($data));

        self::assertSame(['0', null], array_column($this->analyzer()->symbol('Acme\Demo\Model\Foo::load', 2,
            new CoverageReport("$this->root/coverage"))->check['e2e']['tests'], 'project'));
    }

    public function testCoverageOfEveryBox(): void
    {
        $consumer = 'app/code/Acme/Demo/Model/Consumer.php';
        $plugin = 'app/code/Acme/Demo/Plugin/FooPlugin.php';
        // The second attempt is a retry of the first. Line 9 of the consumer ran outside of any test.
        $report = $this->coverage([['cart', 'adds'], ['cart', 'adds'], ['cart', 'removes']], [self::FOO => [6 => [0, 1, 2]], $consumer => [9 => ['unattributed']]],
            '2099-01-01T00:00:00.000Z', [self::FOO => [7, 9], $plugin => [2], 'app/code/Acme/Demo/Api/FooInterface.php' => [], 'app/code/Acme/Demo/Test/Unit/FooTest.php' => [5]]);
        $nodes = $this->analyzer()->symbol('Acme\Demo\Model\Foo::load', 2, $report)->nodes;

        self::assertSame(['tests' => 2, 'lines' => 1, 'of' => 2, 'changedAfterRun' => false], $nodes['Acme\Demo\Model\Foo::load']['coverage']);
        self::assertSame(['tests' => 0, 'lines' => 0, 'of' => 1, 'changedAfterRun' => false], $nodes['Acme\Demo\Model\Consumer::viaInterface']['coverage']);
        self::assertSame(['tests' => 0, 'lines' => 0, 'of' => 1, 'changedAfterRun' => false], $nodes['Acme\Demo\Plugin\FooPlugin::afterLoad']['coverage']);
        self::assertNull($nodes['Acme\Demo\Observer\Log::execute']['coverage'], 'not in the report');
        self::assertNull($nodes['Acme\Demo\Test\Unit\FooTest::testLoad']['coverage'], 'a test is not what E2E tests cover');
        foreach ($this->analyzer()->symbol('Acme\Demo\Model\Foo::load')->nodes as $node) {
            self::assertArrayNotHasKey('coverage', $node);
        }
    }

    public function testCoverageIsThatOfTheCodeBeforeTheChange(): void
    {
        // The change moves load() from lines 5-8 to 6-9, and other() was on line 9.
        $this->replace('Model/Foo.php', '    public function load(', "    // one\n    public function load(");
        $this->replace('Model/Foo.php', 'return $id;', 'return 2 * $id;');
        $this->replace('Model/Bar.php', 'class Bar {', "class Bar {\n    public function fresh() { return 1; }\n");
        $report = $this->coverage([['cart', 'adds']], [self::FOO => [6 => [0], 7 => [0], 9 => [0]], 'app/code/Acme/Demo/Model/Bar.php' => [2 => [0]]]);
        $nodes = $this->analyzer()->diff('HEAD', 2, $report)->nodes;

        self::assertSame(['tests' => 1, 'lines' => 2, 'of' => 2, 'changedAfterRun' => true], $nodes['Acme\Demo\Model\Foo::load']['coverage']);
        self::assertNull($nodes['Acme\Demo\Model\Bar::fresh']['coverage'], 'new, so the report cannot know it');
    }

    public function testE2eFileInWhichNothingRan(): void
    {
        $this->replace('Model/Foo.php', 'return $id;', 'return 2 * $id;');
        $e2e = $this->e2e([['cart', 'adds']], ['app/code/Acme/Demo/Model/Consumer.php' => [9 => [0]]], measured: [self::FOO => [6, 7]]);

        self::assertSame([], $e2e['tests']);
        self::assertSame([['method' => 'Acme\Demo\Model\Foo::load', 'reason' => EndToEndTests::NOT_RUN]], $e2e['without']);
        self::assertSame([self::FOO], $e2e['changedAfterRun']);
    }

    public function testE2eTestsOfAnInterfaceComeFromTheCodeThatUsesIt(): void
    {
        $interface = 'app/code/Acme/Demo/Api/FooInterface.php';
        $this->replace('Api/FooInterface.php', 'load(int $id)', 'load(int $id, bool $force = false)');
        $e2e = $this->e2e([['cart', 'adds']], ['app/code/Acme/Demo/Model/Consumer.php' => [9 => [0]]], measured: [$interface => []]);

        self::assertSame([['method' => 'Acme\Demo\Api\FooInterface::load', 'reason' => EndToEndTests::NOT_IN_REPORT]], $e2e['without']);
        self::assertSame([['cart > adds', false, ['Acme\Demo\Model\Consumer::viaInterface']]], $this->brief($e2e['tests']));
    }

    public function testE2eLinesOfAnotherRunAreRefused(): void
    {
        $this->coverage([['cart', 'adds']], [self::FOO => [6 => [0]]]);
        $this->write('coverage/php/line-coverage.json', json_encode([self::FOO => ['7' => 1]]));

        $this->expectExceptionMessage('different runs');
        new CoverageReport("$this->root/coverage");
    }

    public function testE2eReportWithoutLinesIsRefused(): void
    {
        $this->coverage([['cart', 'adds']], []);
        unlink("$this->root/coverage/php/line-coverage.json");

        $this->expectExceptionMessage('php/line-coverage.json');
        new CoverageReport("$this->root/coverage");
    }

    public function testE2eReportOfAnotherFormatIsRefused(): void
    {
        $this->coverage([['cart', 'adds']], []);
        $index = "$this->root/coverage/attribution/index.json";
        file_put_contents($index, str_replace('"schemaVersion":1', '"schemaVersion":2', (string)file_get_contents($index)));

        try {
            new CoverageReport("$this->root/coverage");
            self::fail('A report of another format was read.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('schemaVersion 2', $e->getMessage());
        }
        $this->expectExceptionMessage('attribution/index.json');
        new CoverageReport("$this->root/nothing");
    }

    public function testE2eTestsInEveryOutput(): void
    {
        $this->coverage([['cart', 'adds']], [self::FOO => [6 => [0]]]);
        $arguments = ['symbol' => 'Acme\Demo\Model\Foo::load', 'coverage' => "$this->root/coverage"];
        $answer = (new McpServer($this->root))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'magento_impact_of_symbol', 'arguments' => $arguments]])['result']['content'][0]['text'];
        $run = fn(string ...$options): string => (string)shell_exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, dirname(__DIR__) . '/bin/impact-graph',
            'symbol', $arguments['symbol'], "--path=$this->root", "--coverage=$this->root/coverage", ...$options])) . ' 2>&1');

        foreach ([$answer, $run()] as $text) {
            self::assertStringContainsString("cypress: src/app/code/Acme/Demo/Test/Cypress/cart.cy.js: cart > adds\n", $text);
            self::assertStringContainsString('2026-01-01', $text);
            self::assertStringContainsString('not that a test checked the result', $text);
        }
        self::assertSame('cart > adds', json_decode($run('--format=json'), true)['check']['e2e']['tests'][0]['title']);

        $page = $run('--format=html');
        self::assertStringContainsString('"title":"cart \u003E adds"', $page);
        self::assertStringContainsString('"coverage":{"tests":1,"lines":1,"of":1,', $page);
    }

    public function testPullRequestIsComparedWithItsBaseAndNotWithLocalWork(): void
    {
        $this->pullRequest(fn() => $this->replace('Model/Foo.php', 'return 1;', 'return 2;'));
        $this->replace('Model/Bar.php', 'return $id;', 'return 0;');
        $this->git('checkout', '-qb', 'my-work');
        $before = $this->state();
        $pullRequest = new PullRequest($this->root, 5);

        self::assertSame(['Acme\Demo\Model\Foo::other'], $this->changed((new Analyzer(new Project($pullRequest->root)))->diff($pullRequest->base)));
        $pullRequest->remove();
        self::assertDirectoryDoesNotExist($pullRequest->root);
        self::assertSame($before, $this->state());
    }

    public function testPullRequestIsReadFromUpstreamThenOriginOrTheGivenRemote(): void
    {
        $this->pullRequest(fn() => $this->replace('Model/Foo.php', 'return 1;', 'return 2;'));
        $this->git('remote', 'add', 'upstream', "$this->root-github/nothing.git");
        $this->git('remote', 'add', 'other', "$this->root-github/github.git");

        self::assertStringContainsString('upstream', $this->pullRequestError(5));
        (new PullRequest($this->root, 5, 'other'))->remove();
        self::assertStringContainsString('No git remote "missing"', $this->pullRequestError(5, 'missing'));
        $this->git('remote', 'remove', 'upstream');
        (new PullRequest($this->root, 5))->remove();
    }

    public function testPullRequestThatCannotBeComparedIsAnError(): void
    {
        $this->pullRequest(fn() => $this->replace('Model/Foo.php', 'return 1;', 'return 2;'));
        $github = "$this->root-github/github.git";

        self::assertStringContainsString('not found', $this->pullRequestError(6));
        $this->git('-C', $github, 'update-ref', 'refs/pull/5/head', 'refs/pull/5/merge^1');
        self::assertStringContainsString('older than the last commit', $this->pullRequestError(5));
        $this->git('-C', $github, 'update-ref', '-d', 'refs/pull/5/merge');
        self::assertStringContainsString('merged, closed or in conflict', $this->pullRequestError(5));
    }

    public function testPullRequestUsesPackagesAndModuleListOfTheProject(): void
    {
        $this->write('.gitignore', "/vendor/*\n!/vendor/.htaccess\n/app/etc/*\n");
        $this->write('vendor/.htaccess', 'deny');
        $this->git('rm', '-q', '--cached', 'app/etc/di.xml');
        $this->commit();
        $this->write('vendor/acme/lib/registration.php', '<?php');
        $this->write('vendor/acme/lib/Caller.php', '<?php namespace Acme\Lib; class Caller { public function call(\Acme\Demo\Model\Foo $foo) { $foo->other(); } }');
        $this->write('vendor/composer/installed.json', '{"packages": [{"name": "acme/lib", "install-path": "../acme/lib", "autoload": {"psr-4": {"Acme\\\\Lib\\\\": ""}}}]}');
        $this->write('app/etc/config.php', "<?php return ['modules' => ['Acme_Demo' => 1, 'Acme_Other' => 0]];");
        $this->write('app/etc/env.php', '<?php return [];');
        $this->pullRequest(fn() => $this->replace('Model/Foo.php', 'return 1;', 'return 2;'));
        $pullRequest = new PullRequest($this->root, 5);
        $project = new Project($pullRequest->root);
        $graph = (new Analyzer($project))->diff($pullRequest->base);

        $this->assertEdge($graph, 'Acme\Demo\Model\Foo::other', 'called by', 'Acme\Lib\Caller::call');
        self::assertSame('vendor/acme/lib/Caller.php', $graph->nodes['Acme\Lib\Caller::call']['file']);
        self::assertSame([], $graph->skipped);
        self::assertFalse($project->moduleOrder()['Acme_Other']);
        self::assertFileDoesNotExist("$pullRequest->root/app/etc/env.php");
        $pullRequest->remove();
        self::assertDirectoryDoesNotExist($pullRequest->root);
        self::assertFileExists("$this->root/vendor/acme/lib/Caller.php");
    }

    public function testFilesThatThePullRequestDeletesAreNotTakenFromTheProject(): void
    {
        $this->write('app/etc/config.php', "<?php return ['modules' => ['Acme_Demo' => 1, 'Acme_Other' => 0]];");
        $this->write('app/etc/frontend/di.xml', '<config><type name="Acme\Demo\Model\Foo"><plugin name="x" type="Acme\Demo\Plugin\FooPlugin"/></type></config>');
        $this->write('vendor/acme/lib/registration.php', '<?php');
        $this->commit();
        $this->pullRequest(fn() => $this->git('rm', '-qr', 'app/etc/config.php', 'app/etc/frontend', 'vendor'));
        $pullRequest = new PullRequest($this->root, 5);
        $graph = (new Analyzer(new Project($pullRequest->root)))->diff($pullRequest->base);

        self::assertSame(['removed'], array_column(array_filter($graph->nodes, static fn($n) => $n['level'] === 0), 'change'));
        self::assertFileDoesNotExist("$pullRequest->root/app/etc/config.php");
        self::assertFileDoesNotExist("$pullRequest->root/vendor/acme/lib");
        $pullRequest->remove();
    }

    public function testFileThatThePullRequestAddsIsUsedInsteadOfTheOneInTheProject(): void
    {
        $modules = static fn(int $other): string => "<?php return ['modules' => ['Acme_Demo' => 1, 'Acme_Other' => $other]];";
        $this->pullRequest(fn() => $this->write('app/etc/config.php', $modules(0)));
        $this->write('app/etc/config.php', $modules(1));
        $pullRequest = new PullRequest($this->root, 5);

        self::assertFalse((new Project($pullRequest->root))->moduleOrder()['Acme_Other']);
        $pullRequest->remove();
    }

    public function testPackageThatLivesInTheRepositoryIsReadFromThePullRequest(): void
    {
        $this->write('.gitignore', "/vendor\n");
        $this->write('packages/lib/registration.php', '<?php');
        $this->write('packages/lib/Caller.php', "<?php namespace Acme\\Lib; class Caller {\npublic function call() { return 1; }\n}");
        $this->write('vendor/composer/installed.json', '{"packages": [{"name": "acme/lib", "install-path": "../acme/lib", "autoload": {"psr-4": {"Acme\\\\Lib\\\\": ""}}}]}');
        mkdir("$this->root/vendor/acme");
        symlink('../../packages/lib', "$this->root/vendor/acme/lib");
        $this->commit();
        $this->pullRequest(fn() => $this->write('packages/lib/Caller.php', "<?php namespace Acme\\Lib; class Caller {\npublic function call(\\Acme\\Demo\\Model\\Foo \$foo) { return \$foo->other(); }\n}"));
        $pullRequest = new PullRequest($this->root, 5);
        $analyzer = new Analyzer(new Project($pullRequest->root));

        self::assertSame(['Acme\Lib\Caller::call'], $this->changed($analyzer->diff($pullRequest->base)));
        $this->assertEdge($analyzer->symbol('Acme\Demo\Model\Foo::other'), 'Acme\Demo\Model\Foo::other', 'called by', 'Acme\Lib\Caller::call');
        $pullRequest->remove();
        self::assertFileExists("$this->root/packages/lib/Caller.php");
    }

    public function testPackageOfTheRepositoryThatThePullRequestDeletesIsLeftOut(): void
    {
        $this->write('.gitignore', "/vendor\n");
        $this->write('packages/lib/registration.php', '<?php');
        mkdir("$this->root/vendor/acme", 0777, true);
        symlink('../../packages/lib', "$this->root/vendor/acme/lib");
        $this->commit();
        $this->pullRequest(fn() => $this->git('rm', '-qr', 'packages'));
        $pullRequest = new PullRequest($this->root, 5);

        self::assertFileDoesNotExist("$pullRequest->root/vendor/acme/lib");
        $pullRequest->remove();
    }

    public function testPullRequestOfARepositoryWithMagentoInAFolder(): void
    {
        mkdir("$this->root/shop");
        $this->git('mv', 'app', 'composer.json', 'dev', 'shop');
        $this->write('.gitignore', "/shop/app/etc/config.php\n");
        $this->write('shop/app/etc/frontend/di.xml', '<config/>');
        $this->commit();
        $this->write('shop/app/etc/config.php', "<?php return ['modules' => ['Acme_Demo' => 1, 'Acme_Other' => 0]];");
        $this->pullRequest(function () {
            $this->root .= '/shop';
            $this->replace('Model/Foo.php', 'return 1;', 'return 2;');
            unlink("$this->root/app/etc/frontend/di.xml");
        });
        $pullRequest = new PullRequest("$this->root/shop", 5);
        $project = new Project($pullRequest->root);

        self::assertSame(['Acme\Demo\Model\Foo::other'], $this->changed((new Analyzer($project))->diff($pullRequest->base)));
        self::assertFalse($project->moduleOrder()['Acme_Other']);
        self::assertFileDoesNotExist("$pullRequest->root/app/etc/frontend/di.xml");
        $pullRequest->remove();
        self::assertDirectoryDoesNotExist(dirname($pullRequest->root));
    }

    public function testPullRequestCannotWriteThroughItsLinks(): void
    {
        $outside = "$this->root-github/outside";
        $this->write('vendor/acme/lib/registration.php', '<?php');
        $this->write('.gitignore', "/vendor/\n");
        $this->commit();
        $this->pullRequest(function () use ($outside) {
            mkdir($outside);
            exec('rm -rf ' . escapeshellarg("$this->root/vendor"));
            symlink($outside, "$this->root/vendor");
        });

        self::assertStringContainsString('vendor', $this->pullRequestError(5));
        self::assertSame(['.', '..'], scandir($outside));
    }

    public function testPullRequestCannotStartFilterCommandsOfTheUser(): void
    {
        $this->pullRequest(fn() => $this->write('.gitattributes', '* filter=mine'));
        $github = "$this->root-github";
        file_put_contents("$github/gitconfig", "[filter \"mine\"]\n\tsmudge = \"touch $github/started; cat\"\n");
        $before = getenv('GIT_CONFIG_GLOBAL');
        putenv("GIT_CONFIG_GLOBAL=$github/gitconfig");
        try {
            (new PullRequest($this->root, 5))->remove();
        } finally {
            putenv('GIT_CONFIG_GLOBAL' . ($before === false ? '' : "=$before"));
        }

        self::assertFileDoesNotExist("$github/started");
    }

    public function testOtherUsersCannotReadTheCopy(): void
    {
        $this->pullRequest(fn() => $this->replace('Model/Foo.php', 'return 1;', 'return 2;'));
        $pullRequest = new PullRequest($this->root, 5);

        self::assertSame(0700, fileperms($pullRequest->root) & 0777);
        $pullRequest->remove();
    }

    /** Without a limit git loads the history back to where the pull request left its base, for Magento the whole of it. */
    public function testPullRequestInAShallowCloneLoadsNoHistory(): void
    {
        $this->pullRequest(fn() => $this->replace('Model/Foo.php', 'return 1;', 'return 2;'));
        [$project, $github] = [$this->root, "$this->root-github"];
        // The base branch has gone on, and GitHub has merged the pull request with the new version.
        $this->root = "$github/work";
        $this->git('checkout', '-q', '-B', 'base', 'HEAD^1');
        foreach (range(1, 3) as $i) {
            $this->write('new.txt', (string)$i);
            $this->commit();
        }
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@example.com', '-c', 'commit.gpgsign=false', 'merge', '-q', '--no-ff', '-m', 'x', 'pr');
        $this->git('push', '-q', "$github/github.git", 'HEAD^1:refs/heads/base', '+HEAD:refs/pull/5/merge');
        $this->git('clone', '-q', '--depth=3', '--branch=base', "file://$github/github.git", "$github/shallow");
        $this->root = $project;

        $pullRequest = new PullRequest("$github/shallow", 5);
        $history = (string)shell_exec('git -C ' . escapeshellarg($pullRequest->root) . ' log --format=%H --all');
        self::assertCount(3, array_unique(explode("\n", trim($history))), 'The merge, the base branch and the pull request');
        self::assertSame(['Acme\Demo\Model\Foo::other'], $this->changed((new Analyzer(new Project($pullRequest->root)))->diff($pullRequest->base)));
        $pullRequest->remove();
        self::assertStringContainsString('not found', $this->pullRequestError(6));
    }

    public function testPullRequestIsNotLookedUpInTheProjectFromAModuleWithItsOwnGit(): void
    {
        $this->pullRequest(fn() => $this->replace('Model/Foo.php', 'return 1;', 'return 2;'));
        $module = "$this->root/app/code/Acme/Other";
        self::assertStringStartsWith('# Pull request 5', $this->impact('pr', '5', "--path=$module/Model")[1]);
        $this->git('init', '-q', $module);
        foreach ([$module, "$module/Model", "$module/etc/module.xml"] as $path) {
            self::assertSame([1, realpath($module) . ' has its own git. "pr" can only compare pull requests of the project: start it in ' . realpath($this->root)
                . '. For a pull request of the module, check it out there and use "diff".'], $this->impact('pr', '5', "--path=$path"));
        }
        self::assertStringStartsWith('# Pull request 5', $this->impact('pr', '5')[1]);
    }

    public function testAModuleWithItsOwnGitIsComparedInItsGit(): void
    {
        $this->write('.gitignore', '/app/code/Acme/Demo');
        $this->git('rm', '-rq', '--cached', 'app/code/Acme/Demo');
        $this->commit();
        $module = "$this->root/app/code/Acme/Demo";
        [$root, $this->root] = [$this->root, $module];
        $this->git('init', '-q');
        $this->commit();
        $this->git('branch', 'base');
        $this->root = $root;
        $this->replace('Plugin/FooPlugin.php', 'return $this->help($r);', 'return 1;');
        $this->write('app/code/Acme/Other/Model/Thing.php', "<?php\nnamespace Acme\Other\Model; class Thing { public function run() {} }");

        [$code, $report] = $this->impact('diff', 'base', "--path=$module/etc");
        self::assertSame(0, $code);
        self::assertStringStartsWith('# Changes in app/code/Acme/Demo since ', $report);
        self::assertStringContainsString('## Changed: Acme\Demo\Plugin\FooPlugin::afterLoad (app/code/Acme/Demo/Plugin/FooPlugin.php:', $report);
        self::assertStringContainsString('- changes result of Acme\Demo\Api\FooInterface::load (app/code/Acme/Demo/etc/di.xml:', $report);
        self::assertStringNotContainsString('## Changed: Acme\Other', $report);

        $answer = (new McpServer($this->root))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'magento_impact_of_diff', 'arguments' => ['path' => $module]]]);
        self::assertStringStartsWith('# Changes in app/code/Acme/Demo since ', $answer['result']['content'][0]['text']);
        $answer = (new McpServer($module))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'magento_impact_of_diff', 'arguments' => ['path' => $this->root]]]);
        self::assertStringContainsString('Git tracks these folders apart from the project, their changes are not in this report: app/code/Acme/Demo.',
            $answer['result']['content'][0]['text']);
    }

    public function testPullRequestCommandNamesTheRequestAndLinksToTheProject(): void
    {
        $this->pullRequest(fn() => $this->replace('Model/Foo.php', 'return 1;', 'return 2;'));
        $before = $this->state();
        $temporary = "$this->root-github/tmp";
        mkdir($temporary);
        // Git sets these variables for hooks; they must not lead the checkout into the project.
        $run = fn(string ...$arguments): string => (string)shell_exec(implode(' ', array_map('escapeshellarg', ['env', "TMPDIR=$temporary",
            "GIT_DIR=$this->root/.git", "GIT_WORK_TREE=$this->root", "GIT_INDEX_FILE=$this->root/.git/index",
            PHP_BINARY, dirname(__DIR__) . '/bin/impact-graph', 'pr', ...$arguments, "--path=$this->root"])) . ' 2>&1');

        self::assertMatchesRegularExpression('/^# Pull request 5, compared with [0-9a-f]{10}\n/', $run('5'));
        self::assertStringContainsString('## Changed: Acme\Demo\Model\Foo::other', $run('5'));
        self::assertStringContainsString('"editorRoot":"' . realpath($this->root) . '"', $run('5', '--format=html'));
        self::assertStringContainsString('not found', $run('6'));
        self::assertStringContainsString('impact-graph pr', $run('main'));
        self::assertStringContainsString('nowhere', $run('5', '--remote=nowhere'));
        self::assertSame(['.', '..'], scandir($temporary));
        self::assertSame($before, $this->state());
    }

    public function testAThemeWithItsOwnGitBehindALink(): void
    {
        [$root, $theme] = [$this->root, "$this->root-github/theme"];
        $this->root = $theme;
        $this->write('Magento_Theme/templates/logo.phtml', '<p>1</p>');
        $this->git('init', '-q');
        $this->commit();
        $this->write('Magento_Theme/templates/logo.phtml', '<p>2</p>');
        $this->root = $root;
        mkdir("$root/app/design/frontend/Acme", 0777, true);
        symlink($theme, "$root/app/design/frontend/Acme/shop");

        self::assertStringContainsString("\n## Changed: app/design/frontend/Acme/shop/Magento_Theme/templates/logo.phtml",
            $this->impact('diff', "--path=$root/app/design/frontend/Acme/shop/Magento_Theme")[1]);
        self::assertStringContainsString('their changes are not in this report: app/design/frontend/Acme/shop.', $this->impact('diff')[1]);
    }

    public function testMarkdownListsWhatToCheck(): void
    {
        $this->replace('Model/Foo.php', 'return 1;', 'return 2;');
        $this->replace('Model/Foo.php', '$id) {', '$id) { ;');
        $markdown = (new MarkdownRenderer())->render($this->analyzer()->diff('HEAD'));

        self::assertSame(<<<'MD'
        ## What to check

        **Ways into the affected code:**

        - route: `GET /V1/foo/:id (Acme\Demo\Model\Foo::load)`
        - cron: `acme_job (Acme\Demo\Model\Consumer::viaFactory)`

        **Tests that reach it, to run from the root of the project:**

        - unit: `vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist 'app/code/Acme/Demo/Test/Unit/FooTest.php'`

        **No test was found that reaches:**

        - `Acme\Demo\Model\Foo::other`

        MD, $markdown);
    }

    public function testMarkdownShowsE2eTestsAndCannotBeChangedByNamesInTheCode(): void
    {
        $this->replace('Model/Foo.php', 'return 1;', 'return 2;');
        $line = 1 + (int)array_search(true, array_map(static fn($l) => str_contains($l, 'function other'), file("$this->root/" . self::FOO)), true);
        $coverage = $this->coverage([["a ```b``` @someone\n\n# [x](http://evil.test)"]], [self::FOO => [$line => [0]]]);
        $markdown = (new MarkdownRenderer())->render($this->analyzer()->diff('HEAD', 2, $coverage));

        self::assertStringContainsString("## E2E tests, from the MageLens run of 2026-01-01\n\n**Ran the changed code:**\n\n"
            . "- cypress: ```` src/app/code/Acme/Demo/Test/Cypress/cart.cy.js: a ```b``` @someone # [x](http://evil.test) ````\n"
            . "  ran `Acme\\Demo\\Model\\Foo::other`\n", $markdown);
        self::assertStringNotContainsString("\n#", str_replace("\n## E2E tests", '', $markdown));
    }

    public function testMarkdownShortensLongListsAndSaysWhenThereIsNothing(): void
    {
        $graph = new Graph();
        self::assertSame("No changed methods, templates or XML declarations were found.\n", (new MarkdownRenderer())->render($graph));
        $graph->node('a.xml', 0, 'xml', []);
        self::assertSame("No tests for this change and no ways into the affected code were found.\n", (new MarkdownRenderer())->render($graph));
        $graph->check = ['untested' => array_map(static fn($i) => "A::m$i", range(1, 23))];
        $markdown = (new MarkdownRenderer())->render($graph);
        self::assertStringContainsString("- `A::m20`\n- and 3 more\n", $markdown);
        self::assertStringNotContainsString('A::m21', $markdown);
        $graph->check = ['untested' => array_map(static fn($i) => "A::m$i", range(1, 20))];
        self::assertStringNotContainsString('more', (new MarkdownRenderer())->render($graph));
    }

    public function testMarkdownIsAFormatForChangesOnly(): void
    {
        $run = fn(string ...$arguments): string => (string)shell_exec(implode(' ', array_map('escapeshellarg',
            [PHP_BINARY, dirname(__DIR__) . '/bin/impact-graph', ...$arguments, '--format=markdown', '--no-index', "--path=$this->root"])) . ' 2>&1');

        self::assertStringStartsWith("## What to check\n", $run('symbol', 'Acme\Demo\Model\Foo::load'));
        self::assertStringStartsWith('Draws a Magento 2 project', $run('project'));
        self::assertStringStartsWith('Draws a Magento 2 project', $run('module', 'Acme_Demo'));
    }

    public function testActionReportsThePullRequestAndKeepsOneComment(): void
    {
        $this->pullRequest(fn() => $this->replace('Model/Foo.php', 'return 1;', 'return 2;'));
        $shop = "$this->root-github/work";
        [$code, $output] = $this->action('report', $shop);
        self::assertSame(0, $code, $output);
        $files = "$this->root-github/runner/impact-graph";
        self::assertStringContainsString('"editorRoot":null', (string)file_get_contents("$files/impact-graph.html"));
        self::assertStringContainsString('- `Acme\Demo\Model\Foo::other`', (string)file_get_contents("$files/report.md"));
        self::assertFileEquals("$files/report.md", "$this->root-github/summary");

        file_put_contents("$this->root-github/comments.json", json_encode([
            ['id' => 1, 'user' => ['login' => 'someone'], 'body' => '<!-- magento-impact-graph --> quoted'],
            ['id' => 2, 'user' => ['login' => 'github-actions[bot]'], 'body' => 'another tool'],
        ]));
        [$code, $output] = $this->action('publish', $shop);
        self::assertSame(0, $code, $output);
        file_put_contents("$files/report.md", "second run\n");
        [$code, $output] = $this->action('publish', $shop);
        self::assertSame(0, $code, $output);
        $comments = json_decode((string)file_get_contents("$this->root-github/comments.json"), true);
        self::assertSame([1, 2, 3], array_column($comments, 'id'));
        self::assertSame('another tool', $comments[1]['body']);
        self::assertStringStartsWith("<!-- magento-impact-graph -->\n**[Open the graph](https://github.test/artifact/9)** (you need to be signed in to GitHub)\n\nsecond run\n",
            $comments[2]['body']);
        self::assertStringContainsString('(https://github.test/artifact/9)', (string)file_get_contents("$this->root-github/summary"));
    }

    public function testActionWithoutTheRightToCommentIsNotAFailure(): void
    {
        $this->pullRequest(fn() => $this->replace('Model/Foo.php', 'return 1;', 'return 2;'));
        $shop = "$this->root-github/work";
        $this->action('report', $shop);
        [$code, $output] = $this->action('publish', $shop, ['FAKE_READ_ONLY' => '1']);

        self::assertSame(0, $code, $output);
        self::assertStringContainsString('::notice::', $output);
        self::assertSame('[]', file_get_contents("$this->root-github/comments.json"));
    }

    public function testActionRefusesWhatItCannotCompare(): void
    {
        $this->pullRequest(fn() => $this->replace('Model/Foo.php', 'return 1;', 'return 2;'));
        $shop = "$this->root-github/work";
        $this->git('clone', '-q', '--depth', '1', "file://$shop", "$this->root-github/shallow");

        [$code, $output] = $this->action('report', $shop, ['GITHUB_EVENT_NAME' => 'pull_request_target']);
        self::assertSame(1, $code);
        self::assertStringContainsString('::error::', $output);
        self::assertStringContainsString('pull_request event', $output);
        [$code, $output] = $this->action('report', "$this->root-github/shallow");
        self::assertSame(1, $code);
        self::assertStringContainsString('fetch-depth: 2', $output);
        [$code, $output] = $this->action('report', $shop, ['GITHUB_SHA' => str_repeat('0', 40)]);
        self::assertSame(1, $code);
        self::assertStringContainsString('fetch-depth: 2', $output);
    }

    /** Runs a script of the GitHub Action like a runner does. @return array{int, string} */
    private function action(string $script, string $directory, array $environment = []): array
    {
        $github = "$this->root-github";
        @mkdir("$github/bin");
        @mkdir("$github/runner");
        is_file("$github/comments.json") || file_put_contents("$github/comments.json", '[]');
        copy(__DIR__ . '/fake-gh.php', "$github/bin/gh");
        chmod("$github/bin/gh", 0755);
        $environment += ['PATH' => "$github/bin:" . dirname(PHP_BINARY) . ':' . getenv('PATH'), 'FAKE_COMMENTS' => "$github/comments.json",
            'GITHUB_ACTION_PATH' => dirname(__DIR__), 'GITHUB_EVENT_NAME' => 'pull_request', 'GITHUB_REPOSITORY' => 'acme/shop',
            'GITHUB_SHA' => trim((string)shell_exec('git -C ' . escapeshellarg($directory) . ' rev-parse HEAD')),
            'GITHUB_STEP_SUMMARY' => "$github/summary", 'RUNNER_TEMP' => "$github/runner", 'MAGENTO' => $directory,
            'GH_TOKEN' => 'token', 'NUMBER' => '5', 'PAGE' => 'https://github.test/artifact/9'];
        $process = proc_open(['bash', dirname(__DIR__) . "/action/$script.sh"], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $environment);
        $output = (string)stream_get_contents($pipes[1]);
        return [proc_close($process), $output];
    }

    /** A repository like GitHub, with the head of pull request 5 and its merge with the base branch. */
    private function pullRequest(callable $change): void
    {
        [$project, $github] = [$this->root, "$this->root-github"];
        mkdir($github);
        $this->git('clone', '-q', $project, "$github/work");
        $this->git('init', '-q', '--bare', "$github/github.git");
        $this->root = "$github/work";
        try {
            $this->git('checkout', '-qb', 'pr');
            $change();
            $this->git('add', '-A', '-f');
            $this->commit();
            $this->git('checkout', '-q', '-');
            $this->git('-c', 'user.name=t', '-c', 'user.email=t@example.com', '-c', 'commit.gpgsign=false', 'merge', '-q', '--no-ff', '-m', 'x', 'pr');
            $this->git('push', '-q', "$github/github.git", 'pr:refs/pull/5/head', 'HEAD:refs/pull/5/merge');
        } finally {
            $this->root = $project;
        }
        $this->git('remote', 'add', 'origin', "$github/github.git");
    }

    private function pullRequestError(int $number, ?string $remote = null): string
    {
        try {
            new PullRequest($this->root, $number, $remote);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        self::fail('No error');
    }

    /** What a command must leave as it was. */
    private function state(): string
    {
        $git = 'git -C ' . escapeshellarg($this->root);
        return (string)shell_exec("$git status --porcelain --branch; $git for-each-ref; $git worktree list; $git count-objects; $git diff");
    }

    private function virtualTypes(): void
    {
        $di = (string)file_get_contents("$this->root/app/code/Acme/Demo/etc/di.xml");
        $this->write('app/code/Acme/Demo/etc/di.xml', strtr($di, ['type="Acme\Demo\Model\Foo"' => 'type="Acme\Demo\Model\Bar"', '</config>' => <<<'XML'
    <virtualType name="acmeFoo" type="Acme\Demo\Model\Foo">
        <arguments>
            <argument name="options" xsi:type="array" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
                <item name="block" xsi:type="string">Acme\Demo\Block\Info</item>
                <item name="label" xsi:type="string">some text</item>
            </argument>
        </arguments>
    </virtualType>
</config>
XML]));
        $this->write('app/code/Acme/Demo/etc/config.xml', '<config><default><payment><acme><model>acmeFoo</model></acme></payment></default></config>');
        $this->write('app/code/Acme/Other/etc/di.xml', '<config><type name="Acme\Other\Model\Uses"><arguments><argument name="foo">acmeFoo</argument></arguments></type></config>');
        $this->write('app/code/Acme/Other/Model/Uses.php', "<?php\nnamespace Acme\Other\Model; class Uses { public function __construct(private \Acme\Demo\Api\FooInterface \$foo) {} public function go() { return \$this->foo->load(1); } }");
    }

    /**
     * A MageLens report. Every attempt starts a second after the one before; equal titles are retries.
     *
     * @param list<list<string>> $attempts title paths
     * @param array<string, array<int, list<int|string>>> $lines file => line => positions of attempts, or "unattributed"
     * @param array<string, list<int>> $measured file => lines that did not run
     */
    private function coverage(array $attempts, array $lines, string $startedAt = '2026-01-01T00:00:00.000Z', array $measured = []): CoverageReport
    {
        $records = [];
        foreach ($attempts as $i => $test) {
            $records[] = ['run' => 'r', 'id' => str_repeat(dechex($i + 1), 32), 'runner' => 'cypress', 'spec' => 'src/app/code/Acme/Demo/Test/Cypress/cart.cy.js',
                'test' => $test, 'retry' => count(array_keys(array_slice($attempts, 0, $i), $test, true)), 'project' => null, 'worker' => null,
                'startedAt' => substr_replace($startedAt, sprintf('%02d', $i), 17, 2), 'finishedAt' => substr_replace($startedAt, sprintf('%02d', $i + 1), 17, 2), 'outcome' => 'passed'];
        }
        $files = array_map(static fn($byLine) => array_map(static fn($owners) => (object)array_fill_keys($owners, 1), $byLine), $lines);
        $this->write('coverage/attribution/index.json', json_encode(['schemaVersion' => 1, 'run' => 'r', 'attempts' => $records, 'collectors' => new \stdClass()]));
        $this->write('coverage/attribution/php.json', json_encode(['schemaVersion' => 1, 'run' => 'r', 'files' => (object)array_map(static fn($l) => (object)$l, $files)]));
        $all = [];
        foreach (array_keys($lines + $measured) as $file) {
            $all[$file] = (object)(array_fill_keys(array_keys($lines[$file] ?? []), 1) + array_fill_keys($measured[$file] ?? [], 0));
        }
        $this->write('coverage/php/line-coverage.json', json_encode((object)$all));
        return new CoverageReport("$this->root/coverage");
    }

    private function e2e(array $attempts, array $lines, string $startedAt = '2026-01-01T00:00:00.000Z', array $measured = []): array
    {
        return $this->analyzer()->diff('HEAD', 2, $this->coverage($attempts, $lines, $startedAt, $measured))->check['e2e'];
    }

    private function brief(array $tests): array
    {
        return array_map(static fn($t) => [$t['title'], $t['exact'], $t['methods']], $tests);
    }

    /** @return array{int, string} exit code and output */
    private function impact(string ...$arguments): array
    {
        exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, dirname(__DIR__) . '/bin/impact-graph', "--path=$this->root", ...$arguments])) . ' 2>&1', $output, $code);
        return [$code, implode("\n", $output)];
    }

    private function analyzer(): Analyzer
    {
        return new Analyzer(new Project($this->root));
    }

    private function replace(string $path, string $from, string $to): void
    {
        $path = "app/code/Acme/Demo/$path";
        $code = (string)file_get_contents("$this->root/$path");
        self::assertStringContainsString($from, $code);
        $this->write($path, str_replace($from, $to, $code));
    }
}
