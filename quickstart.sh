#!/usr/bin/env bash
#
# GitCloud Docker quickstart: start a throwaway Nextcloud with GitCloud
# installed and enabled, to try it out. Not meant for production use.
#
# It runs the official nextcloud:<major>-apache image with SQLite, downloads a
# GitCloud release from GitHub (or uses a local tarball), checks its sha256,
# installs it into custom_apps/, provides a git binary and enables the app.
# Nextcloud's data lives in a Docker volume until you run --down.

set -euo pipefail

REPO=zschaub/gitcloud
APP_PATH=/var/www/html/custom_apps/gitcloud

usage() {
	cat <<'EOF'
Usage: quickstart.sh [options]

Start a throwaway Nextcloud on http://localhost:PORT with GitCloud enabled.

Options:
  --nextcloud MAJOR  Nextcloud major version: 33, 34 or 35 (default: 35)
  --port PORT        local port to listen on (default: 8080)
  --name NAME        container name; the volume is NAME-data (default: gitcloud-quickstart)
  --version X.Y.Z    GitCloud release to install (default: the latest release)
  --tarball PATH     install a local gitcloud-X.Y.Z.tar.gz instead of downloading one
  --down             remove the container and its volume, then exit
  -h, --help         show this help

Requires docker, curl and sha256sum. Nextcloud is published on 127.0.0.1 only.
EOF
}

fail() {
	echo "error: $*" >&2
	exit 1
}

# How to call this script again in messages; "bash" when piped from curl.
self="$0"
[[ -f "$self" ]] || self="quickstart.sh"

nextcloud=35
port=8080
name=gitcloud-quickstart
version=
tarball=
down=0

while [[ $# -gt 0 ]]; do
	case "$1" in
		--nextcloud|--port|--name|--version|--tarball)
			[[ $# -ge 2 ]] || fail "$1 needs a value" ;;
	esac
	case "$1" in
		--nextcloud) nextcloud="$2"; shift 2 ;;
		--port) port="$2"; shift 2 ;;
		--name) name="$2"; shift 2 ;;
		--version) version="${2#v}"; shift 2 ;;
		--tarball) tarball="$2"; shift 2 ;;
		--down) down=1; shift ;;
		-h|--help) usage; exit 0 ;;
		*) usage >&2; exit 2 ;;
	esac
done

volume="$name-data"

command -v docker >/dev/null || fail "docker is not installed"
docker info >/dev/null 2>&1 || fail "cannot talk to the Docker daemon (is it running, and may this user use it?)"

if [[ $down -eq 1 ]]; then
	docker rm -f "$name" >/dev/null 2>&1 && echo "Removed container $name" || echo "No container $name"
	docker volume rm "$volume" >/dev/null 2>&1 && echo "Removed volume $volume" || echo "No volume $volume"
	exit 0
fi

[[ "$nextcloud" =~ ^(33|34|35)$ ]] || fail "--nextcloud must be 33, 34 or 35 (GitCloud supports no other majors)"
[[ "$port" =~ ^[0-9]+$ ]] || fail "--port must be a number"
[[ -z "$version" || "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail "--version must look like 0.3.5"
if [[ -z "$tarball" ]]; then
	command -v curl >/dev/null || fail "curl is not installed"
	command -v sha256sum >/dev/null || fail "sha256sum is not installed"
else
	[[ -f "$tarball" ]] || fail "no such file: $tarball"
fi
if docker container inspect "$name" >/dev/null 2>&1; then
	fail "a container named $name already exists. Remove it with: $self --down --name $name"
fi

occ() {
	docker exec -u www-data "$name" php occ "$@"
}

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

# 1. Get the GitCloud tarball, before starting anything, so a bad download
# doesn't leave a half-set-up container behind.
if [[ -z "$tarball" ]]; then
	if [[ -z "$version" ]]; then
		echo "Looking up the latest GitCloud release..."
		latest_url="$(curl -fsSLI -o /dev/null -w '%{url_effective}' "https://github.com/$REPO/releases/latest")" \
			|| fail "could not reach github.com"
		version="${latest_url##*/tag/v}"
		[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail "no GitCloud release found at https://github.com/$REPO/releases"
	fi
	file="gitcloud-$version.tar.gz"
	base="https://github.com/$REPO/releases/download/v$version"
	echo "Downloading GitCloud $version..."
	curl -fsSL -o "$work/$file" "$base/$file" || fail "could not download $base/$file"
	curl -fsSL -o "$work/$file.sha256" "$base/$file.sha256" || fail "could not download $base/$file.sha256"
	(cd "$work" && sha256sum -c --quiet "$file.sha256") || fail "checksum mismatch for $file"
	tarball="$work/$file"
fi
mkdir "$work/app"
tar -xzf "$tarball" -C "$work/app"
[[ -f "$work/app/gitcloud/appinfo/info.xml" ]] || fail "$tarball does not contain a gitcloud/ app directory"

# 2. Start Nextcloud. The image installs itself on first start.
password="$(head -c 24 /dev/urandom | base64 | tr -d '/+=' | cut -c1-20)"
echo "Starting Nextcloud $nextcloud (container $name, volume $volume)..."
docker run -d --name "$name" \
	-p "127.0.0.1:$port:80" \
	-v "$volume:/var/www/html" \
	-e SQLITE_DATABASE=nextcloud \
	-e NEXTCLOUD_ADMIN_USER=admin \
	-e NEXTCLOUD_ADMIN_PASSWORD="$password" \
	-e NEXTCLOUD_TRUSTED_DOMAINS="localhost 127.0.0.1" \
	"nextcloud:$nextcloud-apache" >/dev/null

echo "Waiting for Nextcloud to finish installing (this can take a few minutes)..."
for _ in $(seq 1 300); do
	if occ status --output=json 2>/dev/null | grep -q '"installed":true'; then
		installed=1
		break
	fi
	if [[ "$(docker container inspect -f '{{.State.Running}}' "$name" 2>/dev/null)" != true ]]; then
		docker logs --tail 30 "$name" >&2 || true
		fail "the Nextcloud container stopped. Clean up with: $self --down --name $name"
	fi
	sleep 2
done
[[ "${installed:-0}" -eq 1 ]] || fail "Nextcloud did not finish installing within 10 minutes (see: docker logs $name)"

# 3. Install the app.
echo "Installing GitCloud into custom_apps/..."
docker cp "$work/app/gitcloud" "$name:$APP_PATH"
docker exec "$name" chown -R www-data:www-data "$APP_PATH"

# 4. Provide git: GitCloud's bundled static git first (kept in the volume), then
# the distribution's git package as a fallback.
echo "Fetching static git..."
if ! docker exec -u www-data "$name" php "$APP_PATH/build/fetch-git-static.php" >/dev/null 2>&1; then
	echo "Static git could not be fetched; installing git from the Debian packages instead..."
	docker exec "$name" sh -c 'apt-get update -qq && apt-get install -y -qq --no-install-recommends git >/dev/null' \
		|| fail "could not install git in the container"
	echo "Note: this git package is lost if the container is recreated; the static git in the volume is not."
fi

# 5. Enable it.
occ app:enable gitcloud

cat <<EOF

GitCloud is ready.

  URL:      http://localhost:$port
  User:     admin
  Password: $password   (shown only once)

Right-click a file in Files and choose "Add to GitCloud", then open GitCloud
from the top navigation.

Stop:     docker stop $name     (start again with: docker start $name)
Remove:   $self --down --name $name
EOF
