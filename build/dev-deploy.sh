#!/usr/bin/env bash
#
# Deploy the current GitCloud checkout to the local nextcloud-docker-dev
# containers (master-stable33-1, master-stable34-1, master-stable35-1).
#
# All three containers bind-mount this same checkout, so nothing is copied in.
# This script:
#   1. builds the frontend (npm run build), unless --no-build;
#   2. checks each container sees exactly the host's files (md5) and restarts it
#      if the bind mount is serving stale code (see AGENTS.md);
#   3. runs `occ upgrade` when appinfo/info.xml's version differs from the
#      installed one (this runs new migrations and repair steps), or a
#      disable/enable cycle with --force when the version is unchanged;
#   4. runs `occ migrations:migrate gitcloud` for any migration not yet
#      executed. Between releases <version> stays at the last release (see
#      .github/workflows/release.yml), so a new migration added during
#      development would otherwise never run. Repair steps only run on a
#      version change, so bump <version> locally if you need to test one.
#
# Usage: build/dev-deploy.sh [--no-build] [--restart] [--force] [33 34 35 ...]
#   --no-build  skip npm run build (PHP-only changes)
#   --restart   always restart the containers (also clears OPcache)
#   --force     disable + enable the app even if the version didn't change
#   33 34 35    which stable majors to deploy to (default: all three)

set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CONTAINER_APP_DIR=/var/www/html/apps-extra/gitcloud
# Directories that make up the deployed app (js/ and css/ are build output).
HASH_DIRS=(appinfo lib templates img js css)

build=1
restart=0
force=0
majors=()

for arg in "$@"; do
	case "$arg" in
		--no-build) build=0 ;;
		--restart) restart=1 ;;
		--force) force=1 ;;
		-h|--help) sed -n '2,25p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
		[0-9][0-9]) majors+=("$arg") ;;
		*) echo "Unknown argument: $arg" >&2; exit 2 ;;
	esac
done
[[ ${#majors[@]} -eq 0 ]] && majors=(33 34 35)

hash_cmd="find ${HASH_DIRS[*]} -type f -print0 2>/dev/null | LC_ALL=C sort -z | xargs -0 md5sum | md5sum"

occ() {
	local container=$1; shift
	docker exec -u www-data "$container" php /var/www/html/occ "$@"
}

wait_until_ready() {
	local container=$1
	for _ in $(seq 1 60); do
		if occ "$container" status --output=json >/dev/null 2>&1; then
			return 0
		fi
		sleep 1
	done
	echo "  ! $container did not come back within 60s" >&2
	return 1
}

restart_container() {
	local container=$1
	echo "  restarting $container"
	docker restart "$container" >/dev/null
	wait_until_ready "$container"
}

container_hash() {
	docker exec "$1" sh -c "cd $CONTAINER_APP_DIR && $hash_cmd"
}

cd "$APP_DIR"

if [[ $build -eq 1 ]]; then
	echo "==> npm run build"
	npm run build
fi

app_version=$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml | head -n1)
host_hash=$(sh -c "$hash_cmd")
echo "==> GitCloud $app_version (host hash ${host_hash%% *})"

failed=()
for major in "${majors[@]}"; do
	container="master-stable${major}-1"
	echo "==> $container"

	if ! docker ps --format '{{.Names}}' | grep -qx "$container"; then
		echo "  ! not running, skipped" >&2
		failed+=("$container")
		continue
	fi

	if [[ $restart -eq 1 ]]; then
		restart_container "$container"
	fi

	if [[ "$(container_hash "$container")" != "$host_hash" ]]; then
		echo "  bind mount is stale"
		restart_container "$container"
		if [[ "$(container_hash "$container")" != "$host_hash" ]]; then
			echo "  ! files still differ from the host after a restart" >&2
			failed+=("$container")
			continue
		fi
	fi
	echo "  files in sync"

	installed=$(occ "$container" config:app:get gitcloud installed_version 2>/dev/null \
		| grep -Eo '^[0-9]+(\.[0-9]+)+$' | head -n1 || true)

	if [[ "$installed" != "$app_version" ]]; then
		echo "  upgrading ${installed:-<not installed>} -> $app_version"
		if [[ -z "$installed" ]]; then
			step=(app:enable gitcloud)
		else
			step=(upgrade)
		fi
		if ! occ "$container" "${step[@]}"; then
			# `occ upgrade` checks every enabled app, not just GitCloud, and
			# leaves the instance in maintenance mode when any of them fails.
			echo "  ! occ ${step[*]} failed; see the output above." >&2
			echo "    If it names another app, that app's files are missing or" >&2
			echo "    incompatible in this container - fix it, then re-run." >&2
			echo "    'occ upgrade' turns maintenance mode off again once it succeeds." >&2
			failed+=("$container")
			continue
		fi
	elif [[ $force -eq 1 ]]; then
		echo "  re-enabling gitcloud $app_version (--force)"
		if ! occ "$container" app:disable gitcloud || ! occ "$container" app:enable gitcloud; then
			echo "  ! re-enabling gitcloud failed; see the output above." >&2
			failed+=("$container")
			continue
		fi
	else
		echo "  already at $app_version"
	fi

	pending=$(occ "$container" migrations:status gitcloud 2>/dev/null \
		| sed -n 's/.*Pending Migrations:[[:space:]]*//p' | head -n1 || true)
	if [[ -n "$pending" && "$pending" != "None" ]]; then
		echo "  running pending migrations: $pending"
		if ! occ "$container" migrations:migrate gitcloud; then
			echo "  ! occ migrations:migrate gitcloud failed; see the output above." >&2
			failed+=("$container")
			continue
		fi
	fi

	now=$(occ "$container" config:app:get gitcloud installed_version 2>/dev/null \
		| grep -Eo '^[0-9]+(\.[0-9]+)+$' | head -n1 || true)
	if [[ "$now" != "$app_version" ]]; then
		echo "  ! installed version is '${now}', expected $app_version" >&2
		failed+=("$container")
	fi
done

if [[ ${#failed[@]} -gt 0 ]]; then
	echo "==> Problems with: ${failed[*]}" >&2
	exit 1
fi
echo "==> Done. Hard-refresh the browser (Ctrl+Shift+R) to load the new frontend."
