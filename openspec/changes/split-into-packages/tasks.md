# Tasks

## 1. Separate the platforms in this repository
- [x] 1.1 Save the reports of `develop` on the real shops as the baseline
- [x] 1.2 Move the common part of the command line into the engine; one entry for Magento, one for Shopware
- [x] 1.3 `Project::find()` looks for one platform; `McpServer` does not name Shopware
- [x] 1.4 The tests of Magento and Shopware do not use classes of each other
- [x] 1.5 The reports are identical to the baseline

## 2. Engine
- [x] 2.1 Create the repository from the history of its files, with rewritten numbers of pull requests
- [x] 2.2 `composer.json`, README ("install one of the two tools"), `CONTRIBUTING.md`, test that it names no platform
- [x] 2.3 CI: PHP 8.2 to 8.5, and the tests of both tools with the changed engine; the tools come from `develop` of this repository until steps 3 and 4 are done
- [x] 2.4 Break a method of the engine that both tools use and see this CI fail
- [ ] 2.5 Branch rules, Packagist, tag 0.1.0

## 3. Shopware tool
- [x] 3.1 Create the repository from the history of its files, with the specification `shopware-impact`
- [x] 3.2 `composer.json`, `bin/impact-graph` (also in the help, which says `shopware-impact-graph` until then), README, CI with the test of a fresh clone, check of releases
- [x] 3.3 The reports on Shopware 6.7.17.1 are identical to the baseline
- [ ] 3.4 Branch rules, Packagist

## 4. Magento tool
- [x] 4.1 Remove the engine, Shopware and the specification `shopware-impact`; require `^0.1` of the engine
- [x] 4.2 README: a link to the Shopware tool instead of its section, the sentence about the commit of the action
- [x] 4.3 `CONTRIBUTING.md`: the order of releases, and work on the engine and a tool at once
- [x] 4.4 The reports are identical to the baseline; `compare-with-magento.php` shows 0 differences
- [ ] 4.5 The GitHub Action in a trial pull request
- [ ] 4.6 Engine, right after the merge of this step: CI and `CONTRIBUTING.md` take `develop` of the two tools and connect the engine as a path package

## 5. Release
- [ ] 5.1 Shopware tool 0.1.0 and Magento tool 0.3.0, as described in `CONTRIBUTING.md`
- [ ] 5.2 Install both with Composer in a real shop, and from a fresh clone
