#!/usr/bin/env bash
# Analyses the pull request in $MAGENTO and shows what to check in the summary of the job.
set -euo pipefail

# pull_request_target is refused on purpose: it gives the code of a stranger the rights of the repository.
if [ "$GITHUB_EVENT_NAME" != pull_request ]; then
    echo "::error::magento-impact-graph works on the pull_request event, not on $GITHUB_EVENT_NAME"
    exit 1
fi
cd "$MAGENTO"
if [ "$(git rev-parse HEAD)" != "$GITHUB_SHA" ] || ! git rev-parse --quiet --verify 'HEAD^2' > /dev/null; then
    echo "::error::Check out the pull request with actions/checkout, without \"ref\" and with \"fetch-depth: 2\""
    exit 1
fi
files="$RUNNER_TEMP/impact-graph"
mkdir -p "$files"
impact() {
    php "$GITHUB_ACTION_PATH/bin/impact-graph" diff 'HEAD^1' --no-index "$@"
}
impact --format=html --editor=none --output="$files/impact-graph.html"
impact --format=markdown --output="$files/report.md"
cat "$files/report.md" >> "$GITHUB_STEP_SUMMARY"
