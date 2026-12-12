#!/usr/bin/env bash
#
# Package an already-built GitCloud checkout into a release tarball.
#
# Run by .github/workflows/release.yml after `npm run build` and
# `composer install --no-dev`; also safe to run locally to inspect what a
# release would contain (it only reads the checkout and writes to OUT_DIR).
#
# Usage: build/package-release.sh VERSION OUT_DIR
#   VERSION  the version being released, without a leading "v" (e.g. 0.3.5).
#            Must match <version> in appinfo/info.xml.
#   OUT_DIR  where to write the outputs (created if missing):
#              gitcloud-VERSION.tar.gz         the app, top-level dir gitcloud/
#              gitcloud-VERSION.tar.gz.sha256  checksum, for `sha256sum -c`
#              release-notes.md                beta preamble + this version's
#                                              CHANGELOG.md section
#
# Static git (bin/) is deliberately not packaged: it is per-architecture and
# large. build/git-static.json and build/fetch-git-static.php are, so the
# settings page's "Download static git" button and the CLI fetch both work.

set -euo pipefail

if [[ $# -ne 2 || "$1" == -h || "$1" == --help ]]; then
	sed -n '2,20p' "$0" | sed 's/^# \{0,1\}//'
	exit 2
fi

VERSION="$1"
OUT_DIR="$2"
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

# Files and directories that make up the installed app.
RUNTIME_PATHS=(appinfo lib templates img js css vendor LICENSE README.md CHANGELOG.md)
BUILD_FILES=(build/git-static.json build/fetch-git-static.php)

fail() {
	echo "error: $*" >&2
	exit 1
}

# 1. The tag must match info.xml, so a release can't ship under the wrong version.
info_version="$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' "$APP_DIR/appinfo/info.xml" | head -n1)"
[[ "$info_version" == "$VERSION" ]] \
	|| fail "version $VERSION does not match appinfo/info.xml's <version>$info_version</version>"

# 2. Build output must exist - this script packages, it doesn't build.
for path in "${RUNTIME_PATHS[@]}" "${BUILD_FILES[@]}"; do
	[[ -e "$APP_DIR/$path" ]] || fail "$path is missing (run npm run build and composer install --no-dev first)"
done
[[ -f "$APP_DIR/vendor/autoload.php" ]] || fail "vendor/autoload.php is missing (run composer install --no-dev first)"
[[ -n "$(find "$APP_DIR/js" -name '*.mjs' -o -name '*.js' | head -n1)" ]] || fail "js/ is empty (run npm run build first)"

# 3. Release notes: a short beta preamble, then this version's CHANGELOG section
# (everything between "## [VERSION]" and the next "## [" heading).
section="$(awk -v v="$VERSION" '
	index($0, "## [" v "]") == 1 { found = 1; next }
	found && /^## \[/ { exit }
	found { print }
' "$APP_DIR/CHANGELOG.md")"
[[ -n "${section//[[:space:]]/}" ]] || fail "CHANGELOG.md has no \"## [$VERSION]\" section"

mkdir -p "$OUT_DIR"
OUT_DIR="$(cd "$OUT_DIR" && pwd)"
tarball="gitcloud-$VERSION.tar.gz"

{
	echo "> **Beta.** GitCloud is pre-1.0 software. Back up important files, and keep a copy of your"
	echo "> GitCloud history (Settings > Personal > GitCloud > Download backup)."
	echo "> See [Known limitations](https://github.com/zschaub/gitcloud#known-limitations) before installing."
	echo
	echo "**Install:** download \`$tarball\`, extract it into your Nextcloud \`apps/\` (or \`custom_apps/\`)"
	echo "directory, and enable GitCloud. See the [README](https://github.com/zschaub/gitcloud#installation)."
	echo "Don't use GitHub's *Source code* downloads below: they aren't built and won't run as an app."
	echo "To try it in a throwaway Docker container instead, run [\`quickstart.sh\`](https://github.com/zschaub/gitcloud#try-it-with-docker)."
	echo
	echo "$section"
} > "$OUT_DIR/release-notes.md"

# 4. Stage only the runtime files under a top-level gitcloud/ directory.
stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
mkdir -p "$stage/gitcloud/build"
for path in "${RUNTIME_PATHS[@]}"; do
	cp -a "$APP_DIR/$path" "$stage/gitcloud/"
done
for path in "${BUILD_FILES[@]}"; do
	cp -a "$APP_DIR/$path" "$stage/gitcloud/build/"
done

# Reproducible-ish archive: sorted entries, fixed owner.
tar --sort=name --owner=0 --group=0 --numeric-owner \
	-czf "$OUT_DIR/$tarball" -C "$stage" gitcloud
(cd "$OUT_DIR" && sha256sum "$tarball" > "$tarball.sha256")

echo "Packaged $OUT_DIR/$tarball ($(du -h "$OUT_DIR/$tarball" | cut -f1))"
echo "Wrote $OUT_DIR/$tarball.sha256 and $OUT_DIR/release-notes.md"
