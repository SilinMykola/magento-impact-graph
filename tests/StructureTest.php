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
        copy(dirname(__DIR__) . '/bin/impact-graph', "$clone/bin/impact-graph");
        try {
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$clone/bin/impact-graph") . ' project 2>&1', $output, $code);
            self::assertSame(1, $code);
            self::assertSame(['The packages of this tool are not installed. Run: composer install --no-dev --working-dir='
                . escapeshellarg((string)realpath($clone))], $output);
        } finally {
            unlink("$clone/bin/impact-graph");
            rmdir("$clone/bin");
            rmdir($clone);
        }
    }
}
