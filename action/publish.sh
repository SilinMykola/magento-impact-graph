#!/usr/bin/env bash
# Adds the link to the page, and writes the report in one comment that later runs update.
set -euo pipefail

marker='<!-- magento-impact-graph -->'
link="**[Open the graph]($PAGE)** (you need to be signed in to GitHub)"
printf '\n%s\n' "$link" >> "$GITHUB_STEP_SUMMARY"

files="$RUNNER_TEMP/impact-graph"
{
    # The link comes first: a long report must not hide it.
    printf '%s\n%s\n\n' "$marker" "$link"
    cat "$files/report.md"
    printf '\n%s\n' 'Made with [magento-impact-graph](https://github.com/SilinMykola/magento-impact-graph).'
} > "$files/comment.md"

comment() {
    local comments ids
    comments="repos/$GITHUB_REPOSITORY/issues/$NUMBER/comments"
    ids=$(gh api --paginate "$comments" --jq ".[] | select(.user.login == \"github-actions[bot]\" and (.body | startswith(\"$marker\"))) | .id") || return
    if [ -n "$ids" ]; then
        gh api --silent --method PATCH "repos/$GITHUB_REPOSITORY/issues/comments/${ids%%$'\n'*}" -F "body=@$files/comment.md"
    else
        gh api --silent --method POST "$comments" -F "body=@$files/comment.md"
    fi
}
if ! comment; then
    echo '::notice::No comment was written, the report is in the summary of the job. A comment needs the permission "pull-requests: write", and pull requests from forks never have it.'
fi
