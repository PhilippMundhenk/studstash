#!/bin/bash
# Opens or updates ONE issue "Source check failing: <source>" for every source with a failed
# reference, and closes it again when the source is green (#211; issues opened before under the
# old title "Source check failed: <source>" are found and reused, never duplicated). Writes the
# results to the job summary. Exits 1 when any source failed, so the run is red.
#   tools/source-check-report.sh results.json check.log
# Needs gh (GH_TOKEN with issues: write), jq, and GITHUB_REPOSITORY, GITHUB_SERVER_URL, GITHUB_RUN_ID;
# GITHUB_STEP_SUMMARY and GITHUB_REPOSITORY_OWNER (the assignee of a new issue) when set.
set -euo pipefail
results=$1
log=$2
repo=${GITHUB_REPOSITORY:?GITHUB_REPOSITORY is not set}
run_url="${GITHUB_SERVER_URL:-https://github.com}/$repo/actions/runs/${GITHUB_RUN_ID:-0}"
summary=${GITHUB_STEP_SUMMARY:-/dev/null}

if [ ! -s "$results" ]; then
  echo "The check wrote no results (see the log of the run): $run_url"
  printf '## Source check\n\nThe check wrote no results, see the log of the run.\n' >> "$summary"
  exit 1
fi

{
  printf '## Source check\n\n| | Source | Set | Reference | Problems |\n|---|---|---|---|---|\n'
  jq -r '.results[] | "| \(if .ok then "ok" else "**FAIL**" end) | \(.source) | `\(.set)` | \(.label | gsub("\\|"; "/")) | \((.problems | join("; ")) + (if .note then " " + .note else "" end) | gsub("\\|"; "/")) |"' "$results"
} >> "$summary"

# the open issue of a source under the new or the old title (exact match, oldest first)
find_issue() {
  local source=$1
  gh issue list --repo "$repo" --state open --search "\"Source check\" \"$source\" in:title" --json number,title --limit 100 \
    --jq "map(select(.title == \"Source check failing: $source\" or .title == \"Source check failed: $source\")) | sort_by(.number) | .[0].number // empty"
}

failed=0
while read -r source; do
  title="Source check failing: $source"
  number=$(find_issue "$source")
  bad=$(jq --arg s "$source" '[.results[] | select(.source == $s and (.ok | not))] | length' "$results")
  if [ "$bad" -gt 0 ]; then
    failed=1
    problems=$(jq -r --arg s "$source" '.results[] | select(.source == $s and (.ok | not)) | "- `\(.set)` \(.label): \(.problems | join("; "))"' "$results" | head -c 3000)
    excerpt=$(head -c 2000 "$log")
    body=$(printf 'The weekly source check failed for %s (%s).\n\n%s\n\nLog excerpt:\n\n```\n%s\n```\n\nSee docs/SOURCES.md for what each source fetches. This issue closes itself when the check is green again.\n' \
      "$source" "$run_url" "$problems" "$excerpt")
    if [ -n "$number" ]; then
      gh issue comment "$number" --repo "$repo" --body "$body"
    else
      # assigned to the owner of the repository, so it reaches someone (#211: red for ten days unnoticed)
      gh issue create --repo "$repo" --title "$title" --label "area: sources" --assignee "${GITHUB_REPOSITORY_OWNER:-${repo%%/*}}" --body "$body"
    fi
  elif [ -n "$number" ]; then
    gh issue comment "$number" --repo "$repo" --body "Green again in $run_url, closing."
    gh issue close "$number" --repo "$repo"
  fi
done < <(jq -r '.results[].source' "$results" | sort -u)
exit "$failed"
