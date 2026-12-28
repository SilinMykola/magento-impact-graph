<?php
declare(strict_types=1);

namespace ImpactGraph;

/** What to check after a change, for a comment on GitHub. */
final class MarkdownRenderer
{
    /** Lines shown per list. A comment has a size limit, and the HTML page has everything. */
    private const SHOWN = 20;

    public function render(Graph $graph): string
    {
        $out = [];
        $items = 0;
        $close = static function () use (&$out, &$items): void {
            if ($items > self::SHOWN) {
                $out[] = '- and ' . ($items - self::SHOWN) . ' more';
            }
            if ($items) {
                $out[] = '';
            }
            $items = 0;
        };
        foreach ((new TextRenderer())->checklist($graph) as $line) {
            if (str_starts_with($line, '- ')) {
                $items++;
            }
            if ($items && preg_match('/^(- [a-z-]+:|-|  ran) (.*)$/s', $line, $m)) {
                if ($items <= self::SHOWN) {
                    $out[] = "$m[1] " . $this->code($m[2]);
                }
            } elseif ($line !== '') {
                $close();
                array_push($out, str_ends_with($line, ':') ? "**$line**" : $line, '');
            }
        }
        $close();
        if (!$out) {
            $changed = array_filter($graph->nodes, static fn($n) => $n['level'] === 0);
            $out = [$changed ? 'No tests for this change and no ways into the affected code were found.' : TextRenderer::NO_CHANGES, ''];
        }
        return implode("\n", $out);
    }

    /** Names come from the code of a pull request: as code they cannot add links or mention people. */
    private function code(string $text): string
    {
        $text = trim((string)preg_replace('/\s+/', ' ', $text));
        preg_match_all('/`+/', $text, $ticks);
        $fence = str_repeat('`', max([0, ...array_map('strlen', $ticks[0])]) + 1);
        return $fence === '`' ? "`$text`" : "$fence $text $fence";
    }
}
