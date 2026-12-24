#!/bin/bash
# Opens the issue "COBI manuals may be back" (one, deduplicated by title) when the probe of
# bin/cobi-probe.php found them (#207); comments on it when it is open already. Nothing else changes.
#   tools/cobi-probe-report.sh probe.json
# Needs gh (GH_TOKEN with issues: write), jq, GITHUB_REPOSITORY; GITHUB_SERVER_URL, GITHUB_RUN_ID,
# GITHUB_STEP_SUMMARY and GITHUB_REPOSITORY_OWNER when set.
set -euo pipefail
result=$1
repo=${GITHUB_REPOSITORY:?GITHUB_REPOSITORY is not set}
run_url="${GITHUB_SERVER_URL:-https://github.com}/$repo/actions/runs/${GITHUB_RUN_ID:-0}"
summary=${GITHUB_STEP_SUMMARY:-/dev/null}
title="COBI manuals may be back"

if [ ! -s "$result" ]; then
  echo "The probe wrote no result: $run_url"
  exit 1
fi
found=$(jq -r '.found' "$result")
where=$(jq -r '.where' "$result")
error=$(jq -r '.error' "$result")
printf '## COBI manuals probe\n\nfound: %s %s %s\n' "$found" "$where" "$error" >> "$summary"
if [ "$found" != "true" ]; then
  echo "No COBI manuals online${error:+ ($error)}."
  exit 0
fi
number=$(gh issue list --repo "$repo" --state open --search "\"$title\" in:title" --json number,title \
  --jq "map(select(.title == \"$title\"))[0].number // empty")
body=$(printf 'The monthly probe (%s) found what may be COBI manuals online again:\n\n%s\n\nCheck the page, read its terms again (docs/SOURCES.md, cobi.eu section), then update CobiSource and switch on `sources.cobi_manuals` if allowed. Nothing was switched on.\n' "$run_url" "$where")
if [ -n "$number" ]; then
  gh issue comment "$number" --repo "$repo" --body "$body"
else
  gh issue create --repo "$repo" --title "$title" --label "area: sources" --assignee "${GITHUB_REPOSITORY_OWNER:-${repo%%/*}}" --body "$body"
fi
