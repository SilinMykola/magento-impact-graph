# Design

## Facts

The split was tried on 2026-12-30 on throwaway clones of `develop` (`b1bf296`), with the engine connected as a Composer package from a neighbouring folder.

- **Magento:** without the import of Shopware in `bin/impact-graph` and `McpServer`, all 90 tests pass that remain in this repository.
- **Shopware:** without a `bin/impact-graph` of its own, 25 of 29 tests pass. One of the others needs only that file. Two test the choice between the platforms, and one tests the commands that Shopware refuses; these three have to change.
- **Output:** identical to that of `develop` in the four reports that were compared: `project` and `module Magento_Wishlist` (JSON) and `symbol Quote::collectTotals` (HTML) on Magento 2.4.9, `symbol ProductListingRoute::load` (text) on Shopware 6.7.17.1.
- **Size:** the engine has 2,028 lines of PHP, Magento 2,110, Shopware 775.
- **Names:** `impact-graph-engine` and `shopware-impact-graph` are free on GitHub and Packagist.

## Decision 1: one tool, one platform

Each package has its own `bin/impact-graph` and passes its platform to the engine.

**Rejected: detect the platform among the installed packages.** It helps only if one installation has both tools. In a shop that never happens, and somebody who clones a tool chooses it by its name. The detection was planned for one tool with both platforms; with separate tools it has no purpose.

A Magento project in a folder of a Shopware project, or the other way round, is no longer noticed: each tool looks only for its own root.

## Decision 2: the common part of the command line goes into the engine

`bin/impact-graph` has 122 lines, most of them for options, formats, output and errors. The engine gets them together with `diff` and `symbol`, in the class `Cli`. The Magento tool adds `project`, `module`, `pr`, `mcp` and `--coverage`. Two copies would drift apart.

The check that the packages are installed stays in each `bin/impact-graph`, because it runs before the engine can be loaded.

## Decision 3: files keep their paths

`src/Magento` and `src/Shopware` stay where they are, only the mapping in `composer.json` changes. `git blame` and open branches keep working.

The new repositories are made with `git filter-repo` and keep the history of their files: 50 commits for the engine, 23 for Shopware in the trial. Numbers such as `#16` in the messages are rewritten to `SilinMykola/magento-impact-graph#16`, or they would lead to other pull requests in the new repository.

## Decision 4: the tests of the tools test the engine

The engine has almost no tests of its own today: the tests of Magento and Shopware run it through a small shop. They stay with their platform. The CI of the engine takes `develop` of both tools, puts the changed engine into them and runs their tests.

A red result there means that the change breaks a tool: change it, or release it as the next `0.x` of the engine and adapt the tools.

`tests/Shop.php` (48 lines) is copied into both tools. In the engine it would be installed in every shop.

## Decision 5: versions

The three packages have their own version numbers. The tools require `^0.1` of the engine: Composer takes 0.1.x by itself and never 0.2.

A tool never requires a branch of the engine, not even on `develop`. Tried: `composer require --dev silin/magento-impact-graph:dev-develop` then fails in a shop, because the branch of the engine does not match its minimum stability. So the engine is released first, then the tool raises its requirement. For work on both at once, the engine is connected from a neighbouring folder on the own machine.

A tag of the engine is not a release for users: it is not announced. The Shopware tool 0.1.0 and the Magento tool 0.3.0 are one release, on one day.

## Costs

- **Two pull requests for most features.** Six pull requests changed the code of the tool on the way to Shopware (#11 to #16). Five of them changed the engine and a platform together. That was the time when the engine was made, so the share should fall, but this was not measured.
- **The GitHub Action.** A workflow that names a commit of `magento-impact-graph` still gets the newest 0.1.x of the engine. The sentence "It stays the same until you change it" in the README becomes wrong and is corrected.
- **Three places** for CI, branch rules, reviews and issues.

**Considered: one repository that publishes three packages.** It needs no second pull request, but a fourth repository or a tool that copies the code into the others. The decision of 2026-12-28 is three repositories.

## Order

1. Separate the platforms inside this repository. Shopware gets its own command, `bin/shopware-impact-graph`, which becomes `bin/impact-graph` in its repository. No release has Shopware yet, so this changes nothing for users of a release.
2. Make the engine, release 0.1.0.
3. Make the Shopware tool on top of it.
4. Remove the engine and Shopware here, require `^0.1`.

Until step 4 this repository has everything, so the split can stop after any step without harm. After step 4, going back means to revert one pull request.

The specification `shopware-impact` moves with its code to the Shopware repository, unchanged. Its folder here is deleted in step 4.
