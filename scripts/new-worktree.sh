#!/usr/bin/env bash
# Creates a git worktree ready for the API and panel tests: the ignored env
# files (api/.env, api/.env.testing, admin/.env, admin/.env.testing) are
# copied from the main checkout. Without api/.env.testing, `--env=testing`
# would fall back to .env and the dev database (the testing-database guard
# now refuses that run; this script keeps a new worktree from hitting it).
#
# Usage: scripts/new-worktree.sh <path> <new-branch> [<start-point>, default origin/main]
set -euo pipefail

if [ $# -lt 2 ]; then
    echo "Usage: $0 <path> <new-branch> [<start-point>]" >&2
    exit 2
fi
path=$1
branch=$2
start=${3:-origin/main}
# The main checkout is the first entry of the worktree list.
main=$(git worktree list --porcelain | sed -n '1s/^worktree //p')
files="api/.env api/.env.testing admin/.env admin/.env.testing"

for file in $files; do
    if [ ! -f "$main/$file" ]; then
        echo "Missing $main/$file; create it first (api/README.md, admin/README.md)." >&2
        exit 1
    fi
done
for file in api/.env.testing admin/.env.testing; do
    # Env files written on Windows may end lines with CRLF.
    if ! tr -d '\r' < "$main/$file" | grep -qx 'DB_DATABASE=clintra_test'; then
        echo "$main/$file must set DB_DATABASE=clintra_test." >&2
        exit 1
    fi
done

git worktree add -b "$branch" "$path" "$start"
for file in $files; do
    cp "$main/$file" "$path/$file"
done
echo "Worktree $path on $branch with $files copied. Next: composer install in api and admin, pnpm install in web."
