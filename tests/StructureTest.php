<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use PHPUnit\Framework\TestCase;

final class StructureTest extends TestCase
{
    public function testTheEngineNamesNoPlatform(): void
    {
        $source = dirname(__DIR__) . '/src';
        $platforms = array_map('basename', glob("$source/*", GLOB_ONLYDIR) ?: []);
        self::assertContains('Magento', $platforms);
        $names = '/\b(' . implode('|', $platforms) . ')\\\\/';
        foreach (glob("$source/*.php") ?: [] as $file) {
            self::assertDoesNotMatchRegularExpression($names, (string)file_get_contents($file), basename($file));
        }
    }

    public function testACloneWithoutPackagesNamesTheCommand(): void
    {
        $clone = sys_get_temp_dir() . '/impact-clone ' . bin2hex(random_bytes(6));
        mkdir("$clone/bin", 0777, true);
        try {
            foreach (['impact-graph', 'shopware-impact-graph'] as $tool) {
                copy(dirname(__DIR__) . "/bin/$tool", "$clone/bin/$tool");
                $output = [];
                exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$clone/bin/$tool") . ' diff 2>&1', $output, $code);
                self::assertSame(1, $code);
                self::assertSame(['The packages of this tool are not installed. Run: composer install --no-dev --working-dir='
                    . escapeshellarg((string)realpath($clone))], $output);
            }
        } finally {
            array_map('unlink', glob("$clone/bin/*") ?: []);
            rmdir("$clone/bin");
            rmdir($clone);
        }
    }

    /** They will be separate packages. */
    public function testThePlatformsDoNotUseEachOther(): void
    {
        $root = dirname(__DIR__);
        foreach (['Magento' => 'Shopware', 'Shopware' => 'Magento'] as $platform => $other) {
            $files = [...glob("$root/src/$platform/*.php") ?: [], ...glob("$root/tests/" . ($platform === 'Magento' ? 'Impact' : 'Shopware') . '*.php') ?: [],
                $root . ($platform === 'Magento' ? '/bin/impact-graph' : '/bin/shopware-impact-graph')];
            self::assertGreaterThan(3, count($files));
            foreach ($files as $file) {
                self::assertStringNotContainsString("ImpactGraph\\$other", (string)file_get_contents($file), basename($file));
            }
        }
    }
}
