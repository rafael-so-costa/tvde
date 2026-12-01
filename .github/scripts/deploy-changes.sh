#!/usr/bin/env bash
set -euo pipefail

AFTER="$GITHUB_SHA"

REMOTE_HEAD="$(git ls-remote origin refs/heads/main | awk '{print $1}')"

if [ "$REMOTE_HEAD" != "$AFTER" ] || [ "$(git rev-parse HEAD)" != "$AFTER" ]; then
  echo '::error::Execucao desatualizada; main ja mudou.'
  exit 1
fi

gh api --method GET "repos/$GITHUB_REPOSITORY/actions/workflows/deploy-staging.yml/runs" \
  -f branch=main \
  -f event=push \
  -f status=success \
  -F per_page=100 \
  --jq '.workflow_runs[] | [.id, .head_sha] | @tsv' > successful-runs.tsv

BEFORE="$(awk -F '\t' -v current="$GITHUB_RUN_ID" '$1 != current {print $2; exit}' successful-runs.tsv)"

if [[ ! "$BEFORE" =~ ^[0-9a-f]{40}$ ]]; then
  echo '::error::Nao existe deploy incremental anterior aprovado.'
  exit 1
fi

git rev-list --first-parent "$AFTER" > first-parent.txt

if ! grep -Fxq "$BEFORE" first-parent.txt; then
  echo '::error::Base de deploy fora da linha principal.'
  exit 1
fi

printf 'Base publicada: %s\nDestino: %s\n' "$BEFORE" "$AFTER"

: > deploy-paths.raw

git rev-list --first-parent "$BEFORE..$AFTER" > deploy-commits.txt

while IFS= read -r COMMIT; do
  git diff --name-only --no-renames -z "${COMMIT}^1" "$COMMIT" >> deploy-paths.raw
done < deploy-commits.txt

LC_ALL=C sort -zu deploy-paths.raw > deploy-paths.sorted

while IFS= read -r -d '' FILE_PATH; do

  if [[ ! "$FILE_PATH" =~ ^[A-Za-z0-9._/-]+$ ]]; then
    echo '::error::Caminho nao suportado pelo deploy incremental.'
    exit 1
  fi

  if git cat-file -e "$AFTER:$FILE_PATH" 2>/dev/null; then
    printf 'M\t%s\n' "$FILE_PATH"
  else
    printf 'D\t%s\n' "$FILE_PATH"
  fi

done < deploy-paths.sorted > changed-files.txt
