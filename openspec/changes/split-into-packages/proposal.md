# Split the tool into an engine and two platforms

## Why

The repository is called `magento-impact-graph` and now also contains the rules of Shopware. A Shopware developer does not look for a tool with this name, and every shop gets the code of a platform that it does not have. The engine already names no class of a platform, so it can become its own package.

No release has the Shopware support yet. A split before the next release changes nothing that a released version does.

## What Changes

| Repository and package | Contains | First version |
|---|---|---|
| `silin/impact-graph-engine` (new) | `src/*.php`, `resources/graph.html`, the common part of the command line | 0.1.0 |
| `silin/shopware-impact-graph` (new) | `src/Shopware`, its tests, `bin/impact-graph` with `diff` and `symbol` | 0.1.0 |
| `silin/magento-impact-graph` | `src/Magento`, its tests, `bin/impact-graph` with all commands, the MCP server, the GitHub Action | 0.3.0 |

- Both tools require the engine. Composer installs it by itself. The install command for Magento stays the same.
- **Each tool knows one platform.** The choice of the package replaces the detection of the platform. In a project of the other platform the tool says that it found no project of its own.
- The Shopware tool does not have `project`, `module`, `pr`, `mcp` and `--coverage`. Today they answer "does not support Shopware yet"; after the split they are not in its help and are refused like any unknown command.

## Non-goals

- No new feature for Magento or Shopware, and no change in a graph or a report.
- No change of namespaces, of the command name `impact-graph` in the shop, of the MCP tools, or of the format and place of the index.
- The texts about Magento on the HTML page and in `Sections` stay in the engine. They are shown only for `project` and `module`, which only Magento has.
- The engine is not a public library. It promises nothing to code other than these two tools.
- No third platform, and no way for others to add one.
- The history of `magento-impact-graph` is not rewritten.

## Impact

- `bin/impact-graph`, `src/Project.php` and `src/Magento/McpServer.php`: the only places outside the tests where the two platforms meet.
- CI, the check of releases, `CONTRIBUTING.md` and the README of `magento-impact-graph`.
- Two new public repositories on GitHub and two new packages on Packagist.
- A feature that needs new facts from the engine will need two pull requests and a release of the engine. See the costs in `design.md`.
