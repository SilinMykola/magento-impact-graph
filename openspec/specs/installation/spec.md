# installation Specification

## Purpose
How the tool is installed: with Composer in a shop, or as a git clone next to it.

## Requirements

### Requirement: Installation from a git clone
The tool SHALL work from a git clone after `composer install` in its folder, without being installed in the shop. This SHALL stay true when the engine is a separate package.

#### Scenario: Clone
- **WHEN** the repository is cloned, `composer install --no-dev` runs in it, and `bin/impact-graph` is called with `--path` to a shop
- **THEN** the graph is the same as with an installation in the shop

#### Scenario: Clone without composer install
- **WHEN** `bin/impact-graph` is called and its packages are not installed
- **THEN** the tool stops and names the command to run and the folder

### Requirement: Installation with Composer
The command for users of Magento SHALL stay `composer require --dev silin/magento-impact-graph`. The command for users of Shopware SHALL be `composer require --dev silin/shopware-impact-graph`. Both SHALL provide `vendor/bin/impact-graph`.

#### Scenario: After the split
- **WHEN** one of these commands runs in a shop
- **THEN** Composer installs the engine as a dependency

#### Scenario: Branch of a tool
- **WHEN** the branch `develop` of a tool is required in a shop that accepts only stable packages
- **THEN** the installation works, because the tool requires a released version of the engine

#### Scenario: Engine that does not fit
- **WHEN** a new version of the engine breaks the tools
- **THEN** Composer does not install it with a tool that was made for the version before
