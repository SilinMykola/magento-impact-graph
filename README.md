# magento-impact-graph

Draws two graphs of Magento 2 and Mage-OS code:

- **a module**: what makes Magento run it (events, plugins, routes, cron, controllers, layout), how its classes work together, and which modules it needs;
- **a change** (branch or pull request): what it affects, such as callers, plugins, DI preferences, observers, cron jobs, Web API routes and tests.

No project code is executed.

## Use

```bash
composer require --dev silinmykola/magento-impact-graph

vendor/bin/impact-graph module Vendor_Module --format=html --output=module.html
vendor/bin/impact-graph module Magento_Catalog Model/Product               # one folder of a large module

vendor/bin/impact-graph diff origin/2.4-develop                            # report in the terminal
vendor/bin/impact-graph diff origin/2.4-develop --format=html --output=impact.html
vendor/bin/impact-graph symbol 'Magento\Catalog\Model\Product::getIdentities'
```

`diff` compares the working tree with the commit where your branch left the base. Without a base it shows uncommitted changes. New files must be known to git (`git add`).

| Option | Meaning |
|---|---|
| `--path=DIR` | a path inside the Magento project, default: current directory |
| `--depth=N` | levels of callers to follow for a change, default 2 |
| `--format=text\|json\|html` | the HTML page is one file and makes no network requests |
| `--output=FILE` | write to a file |
| `--no-index` | do not read or write the [index](#index) |

## Index

Parsing PHP takes most of the time, so the tool keeps what it has read in an index. It is on by default.

- **Where:** `var/impact-graph/index` in the Magento project, one file. For Magento Open Source it is about 15–20 MB. The folder has its own `.gitignore`, so it does not get into git. If the project has no writable `var` folder, the tool works without an index.
- **What:** classes, method calls and types from PHP files. XML is quick to read and is read again on every run.
- **When:** it is filled as files are needed. The first run on a project is the slowest, for example 19 seconds for `Quote::collectTotals` and 3.5 seconds after that.
- **Is it up to date?** Yes. Every file is compared by its content, also after you edit it or switch branches.
- **How to remove it:** delete `var/impact-graph`. The next run creates it again.

To run without it, add `--no-index`. The result is the same, only slower. For the MCP server, add it to the command: `impact-graph mcp --no-index`.

## Connect an AI agent

`impact-graph mcp` is a [Model Context Protocol](https://modelcontextprotocol.io) server on stdin/stdout. It works with any MCP client and is read-only.

```bash
claude mcp add magento-impact -- /path/to/vendor/bin/impact-graph mcp --path=/path/to/magento
```

| Tool | Answers |
|---|---|
| `magento_module_graph` | How is this module built? |
| `magento_impact_of_diff` | What do the current changes affect? |
| `magento_impact_of_symbol` | What depends on this class or method? |

## How far to trust it

- **Certain** links are proven by declared types, inheritance and `di.xml`, virtual types and arguments included.
- **Possible** links: the caller knows only a parent class or interface, and DI does not map it to the changed class.
- **Not certain** calls have a matching method name on a receiver of unknown type. They are listed, never dropped silently.

Not followed: variable method names, event names built at runtime, and the module sequence. An empty result means "nothing found", not "safe".

## Develop

```bash
composer install
vendor/bin/phpunit tests
```

## Credits

Created by [Mykola Silin](https://github.com/SilinMykola) together with [Claude](https://claude.com) by Anthropic: the idea, requirements and direction are mine, and most of the code was written by Claude.
