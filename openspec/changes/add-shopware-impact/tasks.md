# Tasks

## 1. Separate the engine, Magento stays the same
- [x] 1.1 Save the JSON of `project`, `module`, `symbol` and `diff` on two real shops as the baseline
- [x] 1.2 Add the interface of a platform and move the Magento rules to `src/Magento`; the output is identical and `compare-with-magento.php` shows 0 differences
- [x] 1.3 Test: the engine names no class of a platform
- [x] 1.4 `bin/impact-graph` names `composer install` if its packages are missing; CI installs a fresh clone and runs it

## 2. Shopware: callers
- [x] 2.0 Detect the platform; clear message for no project
- [x] 2.1 Files and classes of a project: core, packages, `custom/plugins`, `custom/static-plugins`, `src`
- [x] 2.2 `symbol` and `diff` show callers; other commands refuse Shopware

## 3. Shopware: container
- [x] 3.1 Read services, constructor arguments, decorators, listeners and tags
- [x] 3.2 Warnings: missing, old, several, plugin not active
- [x] 3.3 Certain and possible callers through abstract classes
- [x] 3.4 Decorators in both directions, in order
- [x] 3.5 Events in both directions

## 4. Shopware: what to check
- [ ] 4.1 Routes from attributes and comments
- [ ] 4.2 Message handlers, scheduled tasks, console commands
- [ ] 4.3 Tests and their commands
- [ ] 4.4 Names of Shopware in the texts and on the HTML page; the heading "Changed files without symbols" also has to fit service files with changed methods

## 5. Check on real shops
- [ ] 5.1 6.7.17.1: decorators and listeners equal the answer of `bin/console debug:container` and `debug:event-dispatcher`
- [ ] 5.2 The same on one real installation each of 6.4, 6.5, 6.6 and 6.7.0
- [ ] 5.3 Break three methods in a plugin, run its tests, compare with the tests that the tool named
- [ ] 5.4 The page in a browser: search, click, drag, filter
- [ ] 5.5 README: Shopware, supported versions, installation from a clone
