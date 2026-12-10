#!/usr/bin/env bash
# Usage: bin/release.sh 1.7.0
# Bumps the version, commits, tags vX.Y.Z and pushes. The tag triggers
# .github/workflows/release.yml, which publishes the zip that sites update from.
set -euo pipefail

version="${1:-}"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Usage: $0 X.Y.Z" >&2; exit 1; }

cd "$(dirname "$0")/.."

[[ -z "$(git status --porcelain)" ]] || { echo "Working tree is not clean." >&2; exit 1; }
git rev-parse "v$version" >/dev/null 2>&1 && { echo "Tag v$version already exists." >&2; exit 1; }

main="cb_openporte_companion.php"

sed -i.bak -E "s/^( \* Version:[[:space:]]*).*/\1$version/" "$main"
sed -i.bak -E "s/(define\('CB_OPENPORTE_COMPANION_VERSION', ')[^']*/\1$version/" "$main"
sed -i.bak -E "s/^(Stable tag:[[:space:]]*).*/\1$version/" readme.txt
rm -f "$main.bak" readme.txt.bak

git commit -am "Release $version"
git tag "v$version"

branch=$(git rev-parse --abbrev-ref HEAD)
echo "About to push $branch and v$version to 'github' (public release repo)."
read -r -p "Continue? [y/N] " answer
[[ "$answer" == "y" ]] || { echo "Not pushed. Push manually: git push github $branch v$version"; exit 0; }

git push github "$branch" "v$version"
