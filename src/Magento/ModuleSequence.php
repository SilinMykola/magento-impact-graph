<?php
declare(strict_types=1);

namespace ImpactGraph\Magento;

/** Puts modules in load order from the <sequence> in module.xml, with the same steps as Magento's ModuleList\Loader. */
final class ModuleSequence
{
    /** @var array<string, array<string, true>> */
    private array $before = [];

    /**
     * @param array<string, list<string>> $sequences module => modules that must be loaded before it
     * @return list<string>
     */
    public function sort(array $sequences): array
    {
        $this->before = [];
        ksort($sequences);
        $isCore = static fn(string $name): bool => str_contains($name, 'Magento_');
        $names = array_keys($sequences);
        $order = [...array_filter($names, $isCore), ...array_filter($names, static fn($n) => !$isCore($n))];
        // Magento compares every pair and swaps; another algorithm could give another valid order.
        $total = count($order);
        for ($i = 0; $i < $total - 1; $i++) {
            for ($j = $i; $j < $total; $j++) {
                if (isset($this->allBefore($order[$i], $sequences)[$order[$j]])) {
                    [$order[$i], $order[$j]] = [$order[$j], $order[$i]];
                }
            }
        }
        return $order;
    }

    /** @return array<string, true> */
    private function allBefore(string $module, array $sequences): array
    {
        if (!isset($this->before[$module])) {
            $this->before[$module] = [];
            $all = [];
            foreach ($sequences[$module] ?? [] as $name) {
                $all += [$name => true] + $this->allBefore($name, $sequences);
            }
            $this->before[$module] = $all;
        }
        return $this->before[$module];
    }
}
