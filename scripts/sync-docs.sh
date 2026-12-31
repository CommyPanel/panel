#!/usr/bin/env bash
# Copies the documentation into the release, for the assistant to search.
#
#   scripts/sync-docs.sh [PATH_TO_THE_DOCS_REPOSITORY]
#
# Run it before a release and commit the result, so every release holds the
# documentation of its own version. The default path is ../docs. Release notes
# and pictures are left out.
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SOURCE="${1:-$ROOT/../docs}/docs"
TARGET="$ROOT/resources/assistant/docs"

[ -f "$SOURCE/intro.md" ] || { echo "error: no documentation in $SOURCE" >&2; exit 1; }

rm -rf "${TARGET:?}"
mkdir -p "$TARGET"
(cd "$SOURCE" && find . -name '*.md' ! -path './releases/*' ! -name 'contributing.md' -print) | while IFS= read -r file; do
    mkdir -p "$TARGET/$(dirname "$file")"
    cp "$SOURCE/$file" "$TARGET/$file"
done

echo "Copied $(find "$TARGET" -name '*.md' | wc -l | tr -d ' ') pages"
