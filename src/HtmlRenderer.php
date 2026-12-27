<?php
declare(strict_types=1);

namespace ImpactGraph;

/** One self-contained page: no network requests. */
final class HtmlRenderer
{
    /**
     * @param string|null $editorRoot project folder for links that open PhpStorm; null for no links
     * @param Graph|null $network a more detailed graph for the network view
     */
    public function render(Graph $graph, ?string $editorRoot = null, ?Graph $network = null): string
    {
        $json = json_encode($graph->toArray() + ['editorRoot' => $editorRoot, 'network' => $network?->toArray()], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
        return strtr((string)file_get_contents(dirname(__DIR__) . '/resources/graph.html'), [
            '{{title}}' => htmlspecialchars($graph->title), '{{data}}' => $json,
        ]);
    }
}
