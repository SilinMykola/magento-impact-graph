# Contributing

- `main` has the releases.
- `develop` has the finished work for the next release.
- A release is prepared in a branch with its number, for example `0.3.0`.

## A change

Make a branch from `develop`, write a test that fails without your change, run `composer test` and open a pull request against `develop`. GitHub suggests `main`, so change the base.

## A release

1. Make the branch `0.3.0` from `develop`. Raise the version in `src/Magento/McpServer.php`. In the README, put the release into the example of the GitHub Action and remove the notes about features that are not released yet.
2. Test it: `composer test`; `project`, `module` and `diff` on a real shop, compared with the release before; the pages in a browser, they have no automated tests; the README examples. Fix what you find in this branch.
3. Merge it into `main`, tag `v0.3.0` there and publish the GitHub release.
4. Merge `main` into `develop` and go on there.

Use merge commits. A squashed release makes `main` and `develop` drift apart.
