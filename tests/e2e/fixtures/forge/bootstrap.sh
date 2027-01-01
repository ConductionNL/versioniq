#!/usr/bin/env bash
# Bootstraps the fixture forge for e2e: builds artifacts, starts the fixture
# container on a shared docker network with the Nextcloud container, points the
# self-hosted forgejo forge at it, enables local-address fetches, allowlists the fixture
# repo, and installs+binds a baseline fixture app. Idempotent.
#
# Usage: bootstrap.sh <nc-container> [<network>] [<fixture-port>]
set -euo pipefail
CT="${1:-av-e2e}"
NET="${2:-av-net}"
PORT="${3:-9099}"
HERE="$(cd "$(dirname "$0")" && pwd)"

"$HERE/build-artifacts.sh" "$HERE/artifacts" >/dev/null

docker network create "$NET" >/dev/null 2>&1 || true
docker network connect "$NET" "$CT" 2>/dev/null || true
docker rm -f forge-fixture >/dev/null 2>&1 || true
docker run -d --name forge-fixture --network "$NET" -p "$PORT:9099" -p "${TLS_PORT:-9443}:9443" \
	-v "$HERE":/fx -w /fx node:20-alpine node server.mjs >/dev/null
# wait for readiness
for _ in $(seq 1 30); do
	docker exec "$CT" sh -c "curl -sf -m2 http://forge-fixture:9099/health" >/dev/null 2>&1 && break
	sleep 1
done

occ() { docker exec -u www-data "$CT" php occ "$@"; }

# Point the self-hosted forgejo forge at the fixture and allow local-address fetches.
occ config:app:set versioniq forge.forgejo.api_base --value="http://forge-fixture:9099/api/v1" >/dev/null
occ config:app:set versioniq forge.forgejo.web_base --value="http://forge-fixture:9099" >/dev/null
# GitHub bases over the fixture's https listener: the settings API (and the
# Settings tab, which sends every stored address back on Save) accepts https only.
occ config:app:set versioniq forge.github.api_base --value="https://forge-fixture:9443" >/dev/null
occ config:app:set versioniq forge.github.web_base --value="https://forge-fixture:9443" >/dev/null
occ config:system:set allow_local_remote_servers --value=true --type=boolean >/dev/null

# Trust the fixture's self-signed certificate: the OSV double is reached over
# https (advisory.osv_api_base is https only; advisories-bundled-libraries).
docker cp "$HERE/artifacts/tls/fixture.crt" "$CT":/tmp/forge-fixture.crt >/dev/null
docker exec -u root "$CT" chown www-data:www-data /tmp/forge-fixture.crt
occ security:certificates:import /tmp/forge-fixture.crt >/dev/null
occ config:app:set versioniq trusted_sources \
	--value='["github:ConductionNL/*","codeberg:Conduction/*","forgejo:fixtureowner/*","github:fixtureowner/*"]' >/dev/null

# Install the baseline fixture apps (1.0.0) and bind each to its fixture source.
# fixtureapp2 carries the same release line, for update groups and run limits.
for app in fixtureapp fixtureapp2; do
	tmp="$(mktemp -d)"; tar -C "$tmp" -xzf "$HERE/artifacts/$app-1.0.0.tar.gz"
	docker exec "$CT" rm -rf "/var/www/html/custom_apps/$app"
	docker cp "$tmp/$app" "$CT":"/var/www/html/custom_apps/$app" >/dev/null
	docker exec -u root "$CT" chown -R www-data:www-data "/var/www/html/custom_apps/$app"
	rm -rf "$tmp"
	# Pin the stored version to the baseline the files carry, so re-running after a
	# prior install-under-test does not leave the app in a "needs upgrade" state.
	occ config:app:set "$app" installed_version --value=1.0.0 >/dev/null
	occ app:enable "$app" >/dev/null
	occ maintenance:mode --off >/dev/null 2>&1 || true
	occ config:app:set versioniq "source.$app" \
		--value="{\"kind\":\"github-release\",\"forge\":\"forgejo\",\"owner\":\"fixtureowner\",\"repo\":\"$app\",\"assetPattern\":\"*.tar.gz\"}" >/dev/null
done

echo "forge fixture bootstrapped for $CT (fixtureapp and fixtureapp2 bound to forgejo:fixtureowner/*)"
