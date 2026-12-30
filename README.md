# magento-impact-graph

**See what a Magento 2 change really touches, before you merge it.** Magento connects code through plugins, preferences, observers, virtual types and layout XML, so "find usages" shows only a part of the picture. This tool reads PHP and XML together and draws the rest.

[![CI](https://github.com/SilinMykola/magento-impact-graph/actions/workflows/ci.yml/badge.svg)](https://github.com/SilinMykola/magento-impact-graph/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/silin/magento-impact-graph.svg)](https://packagist.org/packages/silin/magento-impact-graph)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP 8.2+](https://img.shields.io/badge/php-8.2%2B-777bb4.svg)](composer.json)

![The map of a Magento 2.4.9 project: the modules that are not from Magento, then all 384 modules](docs/project.gif)

| Graph | Question it answers |
|---|---|
| [`diff`, `pr`](#a-change) | What does my branch or a pull request affect, and which tests should I run? |
| [`module`](#a-module) | What makes Magento run this module, and how do its classes work together? |
| [`project`](#a-project) | How are all modules of this shop connected, and where do they conflict? |

Each graph is an interactive HTML page in one file, a text report for the terminal, JSON, or an answer to your AI agent through [MCP](#connect-an-ai-agent). It works with Magento Open Source and Mage-OS, and [`diff` and `symbol` also with Shopware 6](#shopware-6). No project code is executed, and no database, container or running store is needed.

## Quick start

```bash
composer require --dev silin/magento-impact-graph
vendor/bin/impact-graph project --format=html --output=project.html
```

Open `project.html` in a browser. The examples below write `impact-graph` for `vendor/bin/impact-graph`.

Or keep it outside the project, for example to look at a shop without changing its `composer.json`:

```bash
git clone https://github.com/SilinMykola/magento-impact-graph.git
cd magento-impact-graph && composer install
bin/impact-graph project --path=/path/to/magento --format=html --output=project.html
```

## A change

```bash
impact-graph diff origin/2.4-develop                                  # report in the terminal
impact-graph diff origin/2.4-develop --format=html --output=change.html
impact-graph symbol 'Magento\Catalog\Model\ProductRepository::save'   # before you change anything
```

![The graph of a change: changed methods on the left, their effects step by step to the right](docs/change.png)

The report starts with **what to check**:

- the ways into the affected code: controllers, cron jobs and Web API routes;
- the tests that reach it, with the commands that run them;
- changed methods that no test was found to reach.

Then it follows the change through callers, plugins, preferences, virtual types, `di.xml` arguments and observers.

`diff` compares the working tree with the commit where your branch left the base. Without a base it shows uncommitted changes. New files must be known to git (`git add`).

### A pull request from GitHub

```bash
impact-graph pr 42110
impact-graph pr 42110 --format=html --output=pr.html
```

This command is newer than release 0.2.0. Until the next release, install the tool with `composer require --dev silin/magento-impact-graph:dev-develop`.

You get the same report for a pull request without switching branches. Run it in a clone of the repository that the pull request belongs to. The tool looks for the pull request in the git remote `upstream`, or in `origin` if there is no `upstream`; `--remote=NAME` names another one.

- The code goes into a temporary copy that is deleted at the end. Your branch, your files and your `.git` stay as they are. The copy of Magento Open Source needs about 300 MB of disk space.
- The pull request is analysed as GitHub merges it with the base branch. A pull request that is already merged has no such version: use `diff` for it.
- Packages in `vendor` and the list of modules come from your project, unless they are in git and the pull request changes or deletes them. A change in `composer.lock` alone does not install other packages.
- Links in the HTML page open the files of your project. The line numbers are those of the pull request.

### In every pull request on GitHub

The repository is also a GitHub Action. It writes what to check in a comment and in the summary of the job, with a link to the graph:

```yaml
on: pull_request

permissions:
  contents: read
  pull-requests: write # for the comment

concurrency: # a new commit stops the run of the commit before it
  group: impact-graph-${{ github.event.pull_request.number }}
  cancel-in-progress: true

jobs:
  impact:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7
        with:
          fetch-depth: 2
      # A shop that gets Magento from Composer needs "composer install" here.
      - uses: SilinMykola/magento-impact-graph@e9692e8820304eb8878b95dfd38598cec4ba114c
```

- No release has the action yet, so the example names a commit. It stays the same until you change it.
- There is one comment per pull request; every run updates it. GitHub does not let a pull request from a fork write comments: there you find the report in the summary of the job.
- The graph is a file of the run. You need to be signed in to GitHub to open it, and GitHub deletes it after 90 days by default.
- If Magento is in a folder of the repository, name it: `with: { path: src }`.
- The runner needs PHP 8.2 or newer and Composer. `ubuntu-latest` has both.
- It needs a whole Magento project. The repository of a single module is not enough.

### Which E2E tests to run

If the project measures its Cypress or Playwright tests with [MageLens](https://github.com/MageLens/MageLens) 1.10 or newer, its report knows which test ran which line of PHP. Give the tool the `coverage` folder of the last run, and it lists the tests that ran the code you changed:

```bash
impact-graph diff origin/main --coverage=/path/to/magelens/coverage
```

- Tests that ran a changed method come first. For a method that is not in the report, and for a change in XML, you get the tests that ran the code around it. They are marked as less exact.
- A changed template gets the tests that rendered it. The graph does not follow which block or layout renders it.
- A method that no test ran, a file that is not in the report and a new method or template are listed apart: they mean different things.
- The report knows line numbers, so it is compared with the code before your change. Use a run on the base branch. Files that changed after the run are named.
- `symbol` has no base: it needs a run on the current commit. On a branch with its own commits, use `diff`.
- It shows that a test ran the code, not that the test checked the result.

In the HTML page, **E2E coverage** colors the graph by what the tests ran: every line of a method, some lines, or none. The box has the numbers, for example "8 tests, 5 of 6 lines". Gray is code without data: Magento core, new methods, PHPUnit and other test code.

Only `attribution/index.json`, `attribution/php.json` and `php/line-coverage.json` are read. By default MageLens measures `app/code` and the active themes, not `vendor`.

## A module

```bash
impact-graph module Magento_Wishlist --format=html --output=wishlist.html
impact-graph module Magento_Catalog Model/Product                     # one folder of a large module
```

![Dragging a class in the network of Magento_Wishlist: its neighbours follow](docs/module.gif)

On the left is everything that makes Magento run the module: events, plugins, routes, cron, GraphQL, layout. Its classes follow, then the modules it needs.

## A project

```bash
impact-graph project --format=html --output=project.html
```

Every enabled module is a dot. The map opens with the modules that are not from Magento and what they touch; turn on *Magento core* to see everything. You can search, filter by kind of link (code, plugins, preferences, observers, DI arguments), or keep only one module with its neighbours. Red lines are dependencies that the code has and `composer.json` does not name.

## Shopware 6

`diff` and `symbol` also work in a Shopware 6 project, with the command `shopware-impact-graph`. No release has this yet, so take the branch `develop`:

```bash
git clone --branch develop https://github.com/SilinMykola/magento-impact-graph.git
cd magento-impact-graph && composer install
bin/shopware-impact-graph diff origin/main --path=/path/to/shopware
bin/shopware-impact-graph symbol 'Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingRoute::load' --path=/path/to/shopware
```

The report has the same parts as for Magento:

- **What to check:** routes, message handlers, scheduled tasks and console commands that lead to the change, and the tests that reach it. The command of a test uses the nearest `phpunit.xml` or `phpunit.xml.dist`.
- **Decorators** of a changed service in the order in which they run, and for a changed decorator the service that it wraps.
- **Events** that the code dispatches, with their listeners and priorities, and for a changed listener the places that dispatch its event.

Decorators, listeners, message handlers and commands come from the service container that Symfony writes to `var/cache` in debug mode. If it is not there, the report says so and shows the rest. Run this command in the folder of the shop to create it:

```bash
APP_ENV=dev APP_DEBUG=1 bin/console cache:clear
```

The report also says when the container can be older than your code, and when the plugin that you changed is not active.

**Versions.** The rules cover Shopware 6.4.8 to 6.7. They were checked on real installations of 6.4.20.2, 6.5.8.19, 6.6.10.34, 6.7.0.0 and 6.7.17.1. In all of them the event listeners and their order are the same as in the answer of `bin/console debug:event-dispatcher`.

**Not supported yet:** `project`, `module`, `pr`, `--coverage` and the MCP server. Twig, JavaScript, apps and the repository `shopware/shopware` itself are not followed. A changed service configuration is listed, but not followed. A route is not shown if the tool cannot read its path, for example the value of an enum.

## Details that are easy to get wrong

- **Plugin order.** If several plugins meet on a method, you see the order in which Magento runs them, for each area where it differs: `sortOrder`, module load order, inheritance and "around" plugins included. On a Magento 2.4.9 project the order was compared with the one that Magento itself builds, for 2642 combinations of method and area: all of them were the same.
- **Several preferences for the same type.** Which module wins, and which preferences are not used.
- **Load order** comes from `app/etc/config.php`, or from `<sequence>` if there is no such file. Disabled modules are left out.

## The HTML page

Two views: **Steps**, from the cause to its effects, and **Network**, a live map. Select an item to see its details and double-click it to open the file in PhpStorm. In the network, drag a dot and its neighbours follow, point at it to see its neighbours, select a group to hide it. The page makes no network requests.

## Options

| Option | Meaning |
|---|---|
| `--path=DIR` | a path inside the Magento or Shopware project, default: current directory |
| `--depth=N` | levels of callers to follow for a change, default 2 |
| `--coverage=DIR` | the `coverage` folder of a MageLens run, for `diff`, `pr` and `symbol`: [also list the E2E tests](#which-e2e-tests-to-run) |
| `--remote=NAME` | the git remote that has the pull request, for `pr`. Default: `upstream`, or `origin` without it |
| `--format=text\|json\|html\|markdown` | default: text. `markdown` has only what to check, for `diff`, `pr` and `symbol` |
| `--output=FILE` | write to a file |
| `--editor=phpstorm\|none` | links that open PhpStorm at the right line. They contain the path of the project on your machine: use `none` for a page that you share |
| `--editor-path=DIR` | the project folder on your machine, if you run the tool in a container |
| `--no-index` | do not read or write the [index](#index) |

## Connect an AI agent

`impact-graph mcp` is a [Model Context Protocol](https://modelcontextprotocol.io) server on stdin/stdout. It works with any MCP client. It changes nothing in your code; it only writes its index.

```bash
claude mcp add magento-impact -- /path/to/vendor/bin/impact-graph mcp --path=/path/to/magento
```

| Tool | Answers |
|---|---|
| `magento_project_map` | Which modules does this project add, and how do they change Magento? |
| `magento_module_graph` | How is this module built? |
| `magento_impact_of_diff` | What do the current changes affect? |
| `magento_impact_of_symbol` | What depends on this class or method? |

The last two also take `coverage`, the folder of a MageLens run, to list the E2E tests.

## Index

Parsing PHP takes most of the time, so the tool keeps what it has read in an index. It is on by default.

- **Where:** `var/impact-graph/index` in the Magento or Shopware project, one file. For Magento Open Source it is about 15–20 MB. The folder has its own `.gitignore`, so it does not get into git. If the project has no writable `var` folder, the tool works without an index.
- **What:** classes, method calls and types from PHP files. XML is quick to read and is read again on every run.
- **When:** it is filled as files are needed. The first run on a project is the slowest, for example 19 seconds for `Quote::collectTotals` and 3.5 seconds after that.
- **Is it up to date?** Yes. Every file is compared by its content, also after you edit it or switch branches.
- **How to remove it:** delete `var/impact-graph`. The next run creates it again.

To run without it, add `--no-index`. The result is the same, only slower. For the MCP server, add it to the command: `impact-graph mcp --no-index`.

## How far to trust it

- **Certain** links are proven by declared types, inheritance and `di.xml`, virtual types and arguments included. One area of Magento is enough: a call that reaches the class only in the admin panel is certain too.
- **Possible** links: the caller knows only a parent class or interface, and DI does not map it to the changed class.
- **Not certain** calls have a matching method name on a receiver of unknown type. They are listed, never dropped silently.

An object that is called as a function, `$tool()`, leads to its `__invoke`. If its type is not known, the call is not listed, because it is nearly always a closure.

Not followed: variable method names, event names built at runtime, and trait methods that are renamed with `as` or chosen with `insteadof`. A change of a `use` line alone is listed, but not followed. An empty result means "nothing found", not "safe".

## Develop

```bash
composer install
composer test
```

Changes go to the branch `develop`. [CONTRIBUTING.md](https://github.com/SilinMykola/magento-impact-graph/blob/develop/CONTRIBUTING.md) explains the branches and how a release is made.

## Credits

Created by [Mykola Silin](https://github.com/SilinMykola) together with [Claude](https://claude.com) by Anthropic: the idea, requirements and direction are mine, and most of the code was written by Claude.
