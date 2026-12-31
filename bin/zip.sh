#!/usr/bin/env bash
# Build an installable WordPress archive with the connector's readable sources.
set -euo pipefail
cd "$(dirname "$0")/.."

slug=$(node -p "require('./package.json').name")
output=${1:-"$slug.zip"}
if [[ $# -gt 1 || "$output" != *.zip || -d "$output" ]]; then
	echo "Usage: npm run zip -- [output.zip]" >&2
	exit 1
fi
[[ "$output" = /* ]] || output="$PWD/$output"

npm run build

# Stage only the release manifest. A fresh archive cannot retain deleted files.
stage=$(mktemp -d)
trap 'rm -rf -- "$stage"' EXIT
mkdir "$stage/$slug"
node -p "require('./package.json').files.join('\n')" > "$stage/manifest"
while IFS= read -r entry; do
	cp -R -- "$entry" "$stage/$slug/"
done < "$stage/manifest"

(
	cd "$stage"
	find "$slug" -name '.*' -prune -o -type d -print -o \
		-type f ! -iname '*.po' ! -iname '*.zip' ! -name '*.log' ! -name '*.map' -print |
		LC_ALL=C sort | zip -q -T "$slug.zip" -@
)
mv -f -- "$stage/$slug.zip" "$output"
echo "Release ZIP: $output"
