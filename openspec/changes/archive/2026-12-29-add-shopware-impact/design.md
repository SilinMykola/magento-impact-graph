# Design

## Facts

| Shopware | Symfony | Services are described in | Routes |
|---|---|---|---|
| 6.4.8.1, 6.4.20.2 | 5.4 | XML | `@Route` in comments |
| 6.5.8.19 | 6.4 | XML | `#[Route]` |
| 6.6.10.34, 6.7.0.0 | 7.4, 7.2 | XML | `#[Route]` |
| 6.7.17.1 | 7.4 | PHP | `#[Route]` |

So the place of the service descriptions depends on the version. The tool does not read them.

## Decision 1: read the compiled container

In debug mode Symfony writes the finished container to `var/cache/<environment>_h<hash>/<Kernel>DebugContainer.xml`. Shopware before 6.4.8 has Symfony 5.3 and is not supported. The file was read on real installations of 6.4.20.2, 6.5.8.19, 6.6.10.34, 6.7.0.0 and 6.7.17.1. The file has, after all rules of Symfony were applied:

- decorators: the wrapped service has the name `<decorator>.inner`, if the decorator does not choose another one, and the decorated name is an alias of the last decorator. Symfony 6.4 and 7 add the tag `container.decorator`, but only to the last decorator, with the innermost service, and not if the decorated name was an alias already. Symfony 5.4 writes no tag, except its last releases, and there the tag does not name the inner service;
- listeners: `addListener` calls with event, service, method and priority;
- the services that each constructor receives;
- the lists that Symfony builds of messages with their handlers, and of console commands with their names.

On the shop used for the measurements it had 5,236 services, 49 decorators with a tag and 543 listeners.

**Rejected: read the service files.** This needs one reader for XML and one for PHP code, plus a copy of Symfony's rules for priorities, autowiring and compiler passes. It would have to follow every version.

**Costs.** The file exists only in debug mode. It can be older than the code. It knows only the plugins that are active. The tool says so in each case, and still shows the callers, which come from PHP.

- Several files: the newest one is used, and the report names it.
- Too old: one of these is newer than the container: `composer.lock`, a service file (`DependencyInjection/`, `Resources/config/`), or a PHP file that declares which events it listens to, with `getSubscribedEvents()` or an attribute such as `#[AsEventListener]`.
- Names of the folder and of the file are not fixed: the kernel class and the hash differ between projects.

## Decision 2: what the graph shows

| Shopware | Shown like in Magento |
|---|---|
| a decorator | an `around` plugin: a changed method is wrapped by the decorator; a changed decorator changes the result of the method that it wraps |
| an event listener with priority | an observer |
| a route, message handler, scheduled task, console command | a way into the code, for "What to check" |
| a service passed to a constructor | an argument in `di.xml`: a call through an abstract class is certain when the container passes this class |

Events have a class name or a text name. A text name that no code dispatches directly, such as `product.written`, is shown without a dispatcher.

Routes are read from PHP, from attributes and from comments, because the container does not list them.

## Decision 3: engine and platforms in one repository first

- `src/`: the engine, namespace `ImpactGraph`.
- `src/Magento/` and `src/Shopware/`: the rules, namespaces `ImpactGraph\Magento` and `ImpactGraph\Shopware`.
- The engine asks a platform through one interface. It has only what `Analyzer`, `CallFinder`, `ChangeDetector` and `Checklist` ask today: which files and classes the project has, what is attached to a method, where the platform runs a method, which class an injected type becomes, and how a test is run.
- The engine never names a class of a platform. A test checks it. Then the split is moving folders.

Magento moves first, without any change in its output. Shopware comes after that.

## Decision 4: installation

After the split, `silin/magento-impact-graph` requires the engine as a Composer package. Users of Composer notice nothing.

A git clone needs `composer install` in its folder already today, because of `nikic/php-parser`. The same command will bring the engine, so the steps stay the same. This is also how the GitHub Action installs the tool. Today a clone without `composer install` ends with a PHP error about a missing class; it will name the command instead.

A clone is also the way for older shops: the tool needs PHP 8.2, and its packages must not collide with those of the shop.

**Rejected: git submodules.** A clone without `--recursive` would be broken, and archives of a release do not contain them.
