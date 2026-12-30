#!/usr/bin/env bash
# Decide whether the newest CHANGELOG.md version still needs a release.
# Usage: release-info.sh NOTES_FILE
# Prints "release=true|false" and "tag=vX.Y.Z", and writes that version's notes to NOTES_FILE.
set -euo pipefail

notes_file="$1"

tag="$(grep -m1 -oE '^## v[0-9]+\.[0-9]+\.[0-9]+[[:space:]]*$' CHANGELOG.md | grep -oE 'v[0-9.]+' || true)"
if [ -z "$tag" ]; then
  echo "No '## vX.Y.Z' heading found in CHANGELOG.md" >&2
  exit 1
fi
echo "tag=$tag"

if git rev-parse -q --verify "refs/tags/$tag" >/dev/null; then
  echo "$tag is already released" >&2
  echo "release=false"
  exit 0
fi

latest="$(git tag -l 'v[0-9]*.[0-9]*.[0-9]*' | sort -V | tail -n1)"
if [ -n "$latest" ] && [ "$(printf '%s\n%s\n' "$latest" "$tag" | sort -V | tail -n1)" != "$tag" ]; then
  echo "CHANGELOG.md starts with $tag, which is older than the latest tag $latest" >&2
  exit 1
fi

# The README install commands must name the version that is about to exist.
version="${tag#v}"
documented="$(grep -oE 'community/librenms-akvorado [0-9]+\.[0-9]+\.[0-9]+' README.md | awk '{print $2}' | sort -u)"
if [ "$documented" != "$version" ]; then
  echo "README.md installs '$(echo $documented)', but CHANGELOG.md is at $version" >&2
  exit 1
fi

awk -v heading="## $tag" '
  { line = $0; sub(/[[:space:]]+$/, "", line) }
  line == heading { found = 1; next }
  found && /^## / { exit }
  found { print }
' CHANGELOG.md | sed '/./,$!d' > "$notes_file"
if ! grep -q '[^[:space:]]' "$notes_file"; then
  echo "CHANGELOG.md has no notes for $tag" >&2
  exit 1
fi
echo "release=true"
