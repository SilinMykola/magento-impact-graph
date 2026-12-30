## MODIFIED Requirements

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
