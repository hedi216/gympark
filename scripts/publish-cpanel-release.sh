#!/usr/bin/env bash
# Builds the package and records it as a new commit of the "cpanel-release" branch, the one cPanel pulls.
# The working copy and the current branch are not touched. Nothing is sent to GitHub without --push.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
branch="${GYMPARK_RELEASE_BRANCH:-cpanel-release}"
[ -z "$(git -C "$root" status --porcelain)" ] || { echo "Commit your changes first." >&2; exit 1; }
"$root/scripts/package-cpanel.sh"
source_commit="$(git -C "$root" rev-parse --short HEAD)"

git_dir="$(git -C "$root" rev-parse --absolute-git-dir)"
index="$(mktemp -d)"
trap 'rm -rf "$index"' EXIT
export GIT_INDEX_FILE="$index/index"
# -f: the vendor folder is part of a release although the sources ignore it.
(cd "$root/release/cpanel" && git --git-dir="$git_dir" --work-tree=. add -A -f -- gympark-api app www deploy.sh env.secrets.example VERSION .cpanel.yml)
if git --git-dir="$git_dir" ls-files --cached | grep -E '(^|/)\.env$|\.(sql|dump|keystore|jks|log)$' | grep -v '/vendor/'; then
    echo "Private files in the release." >&2
    exit 1
fi
tree="$(git --git-dir="$git_dir" write-tree)"

git -C "$root" fetch --quiet origin "$branch" 2>/dev/null || true
parent="$(git -C "$root" rev-parse -q --verify "refs/remotes/origin/$branch" || git -C "$root" rev-parse -q --verify "refs/heads/$branch" || true)"
if [ -n "$parent" ] && [ "$(git -C "$root" rev-parse "$parent^{tree}")" = "$tree" ]; then
    commit="$parent"
    echo "Release unchanged."
else
    commit="$(git -C "$root" commit-tree "$tree" ${parent:+-p "$parent"} -m "Release $source_commit")"
fi
git -C "$root" update-ref "refs/heads/$branch" "$commit"
echo "Branch $branch is at $(git -C "$root" rev-parse --short "$commit") (source $source_commit)."

if [ "${1:-}" = "--push" ]; then
    git -C "$root" push origin "$branch"
else
    echo "To send it to GitHub: git push origin $branch"
fi
