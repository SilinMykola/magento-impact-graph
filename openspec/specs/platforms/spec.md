# platforms Specification

## Purpose
How the tool chooses between the rules of Magento and Shopware, and how the shared engine stays independent of both.

## Requirements

### Requirement: The platform is detected
The tool SHALL find the root of the project at or above the given path and SHALL choose the rules of Magento or Shopware by itself.

#### Scenario: Shopware project
- **WHEN** the path is inside a project with `vendor/shopware/core` and `bin/console`
- **THEN** the rules of Shopware are used

#### Scenario: Magento project
- **WHEN** the path is inside a project with `app/etc/di.xml`
- **THEN** the rules of Magento are used

#### Scenario: Neither
- **WHEN** no root is found
- **THEN** the tool stops and names both platforms and the path

### Requirement: Magento stays the same
The separation of the engine SHALL NOT change the output for a Magento project, except for a file that becomes a declaration file.

#### Scenario: Same output
- **WHEN** `project`, `module`, `symbol` and `diff` run on a Magento shop before and after the separation, and no file became a declaration file
- **THEN** the JSON is identical

#### Scenario: A file becomes a declaration file
- **WHEN** a file such as `di.xml.sample` is renamed to `di.xml`
- **THEN** its declarations are shown as added; before the separation they were not shown

### Requirement: The engine does not know the platforms
The engine SHALL NOT name classes of a platform.

#### Scenario: A platform is named in the engine
- **WHEN** a file of the engine uses the namespace of a platform
- **THEN** a test fails

### Requirement: Unsupported commands say so
The tool SHALL refuse `project`, `module`, `pr`, `mcp` and `--coverage` in a Shopware project.

#### Scenario: Module graph in Shopware
- **WHEN** `module SwagPayPal` runs in a Shopware project
- **THEN** the tool stops and says that this command does not support Shopware yet
