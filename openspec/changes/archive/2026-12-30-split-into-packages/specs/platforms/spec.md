## MODIFIED Requirements

### Requirement: The platform is detected
Each tool SHALL find the root of a project of its own platform at or above the given path.

#### Scenario: Shopware project
- **WHEN** the Shopware tool runs and the path is inside a project with `vendor/shopware/core` and `bin/console`
- **THEN** this project is used

#### Scenario: Magento project
- **WHEN** the Magento tool runs and the path is inside a project with `app/etc/di.xml`
- **THEN** this project is used

#### Scenario: Neither
- **WHEN** no root of the platform of the tool is found, also in a project of the other platform
- **THEN** the tool stops and names its platform and the path

### Requirement: Magento stays the same
The split into packages SHALL NOT change the output for a Magento project.

#### Scenario: Same output
- **WHEN** `project`, `module`, `symbol` and `diff` run on a Magento shop before and after the split
- **THEN** the JSON is identical

#### Scenario: A file becomes a declaration file
- **WHEN** a file such as `di.xml.sample` is renamed to `di.xml`
- **THEN** its declarations are shown as added, before and after the split

#### Scenario: Same answers for an AI agent
- **WHEN** an MCP client asks for the list of tools and calls one of them before and after the split
- **THEN** the answers are identical

### Requirement: The engine does not know the platforms
The engine SHALL NOT name classes of a platform and SHALL NOT require the package of a platform.

#### Scenario: A platform is named in the engine
- **WHEN** a file of the engine uses the namespace of a platform, or its `composer.json` requires the package of a platform
- **THEN** a test fails

#### Scenario: A change of the engine breaks a tool
- **WHEN** a pull request in the engine makes a test of the Magento or the Shopware tool fail
- **THEN** the CI of this pull request shows it

## REMOVED Requirements

### Requirement: Unsupported commands say so
**Reason**: The Shopware tool has its own command line without `project`, `module`, `pr`, `mcp` and `--coverage`.
**Migration**: None. No release had these messages. The tool shows its help, as for every unknown command.
