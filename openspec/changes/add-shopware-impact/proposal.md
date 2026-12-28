# Show what a change affects in Shopware 6

## Why

The questions "who calls this method" and "what else runs when I change it" are the same in Shopware as in Magento, and most of the code that answers them is not about Magento. Measured on Shopware 6.7.17.1: with only the check for a Magento root removed, the tool knows the type of the object in 91% of the method calls of the core and the storefront (65,529 calls), and in 94% in the plugin SwagPayPal. In five Magento modules it is 94%.

What is missing are the rules of Shopware: decorators, event listeners, and what starts the code.

## What Changes

- `symbol` and `diff` work in a Shopware 6 project. The tool finds out by itself which platform it is in.
- Shopware 6.4.8 to 6.7 are supported, not only the newest version.
- The rules of Magento and of Shopware are separated from the common engine inside this repository. The output for Magento stays the same.
- The tool works from Composer and from a git clone, also after the engine has moved to its own package.

## Non-goals

- `project`, `module`, `pr`, `--coverage` and the MCP server for Shopware. They say that they do not support Shopware yet.
- Twig, JavaScript, apps, and the core repository `shopware/shopware`.
- Changes in service configuration. They are listed as not followed.
- Three repositories. The split comes with a release and is a separate change; this one only prepares it.

## Impact

- `Analyzer`, `CallFinder`, `ChangeDetector`, `Checklist` and `Project` are divided into an engine and the rules of a platform.
- The index is built again once, because more facts are read from PHP.
