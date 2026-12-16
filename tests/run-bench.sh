#!/bin/bash
# Runs the database benchmark (tests/bench/dbbench.php) against throw-away MariaDB
# and PostgreSQL containers with their default settings (durable commits, data on
# the Docker volume of the host). Needs Docker; vendor/ must be installed.
#
# Usage: tests/run-bench.sh [mysql|postgres|all] [flushes per batch size] [payload bytes]
set -euo pipefail
cd "$(dirname "$0")/.."

TARGET="${1:-all}"
shift || true
NET="collabpads-bench-$$"
PW="$(head -c 18 /dev/urandom | base64 | tr -dc 'A-Za-z0-9')"
IMAGE="collabpads-backend-test:php8.5"

cleanup() {
	docker rm -f "$NET-mariadb" "$NET-postgres" >/dev/null 2>&1 || true
	docker network rm "$NET" >/dev/null 2>&1 || true
}
trap cleanup EXIT

docker build -q -t "$IMAGE" tests/docker >/dev/null
docker network create "$NET" >/dev/null

run_tests() {
	local type="$1" host="$2"
	shift 2
	echo "== $type"
	docker run --rm --network "$NET" -u "$(id -u):$(id -g)" -v "$PWD:/app:ro" -w /app \
		-e COLLABPADS_TEST_DB_TYPE="$type" -e COLLABPADS_TEST_DB_HOST="$host" \
		-e COLLABPADS_TEST_DB_NAME=collabpads -e COLLABPADS_TEST_DB_USER=collabpads \
		-e COLLABPADS_TEST_DB_PASSWORD="$PW" \
		"$IMAGE" php -d display_errors=1 -d memory_limit=1G tests/bench/dbbench.php "$@"
}

wait_for() {
	local name="$1"; shift
	for _ in $(seq 1 60); do
		if docker exec "$name" "$@" >/dev/null 2>&1; then
			return 0
		fi
		sleep 1
	done
	echo "$name did not start" >&2
	docker logs "$name" >&2
	return 1
}

if [ "$TARGET" = all ] || [ "$TARGET" = mysql ]; then
	docker run -d --name "$NET-mariadb" --network "$NET" \
		-e MARIADB_DATABASE=collabpads -e MARIADB_USER=collabpads -e MARIADB_PASSWORD="$PW" \
		-e MARIADB_RANDOM_ROOT_PASSWORD=1 mariadb:11.8 >/dev/null
	wait_for "$NET-mariadb" sh -c "mariadb -ucollabpads -p\"\$MARIADB_PASSWORD\" -e 'SELECT 1' collabpads"
	run_tests mysql "$NET-mariadb" "$@"
fi
if [ "$TARGET" = all ] || [ "$TARGET" = postgres ]; then
	docker run -d --name "$NET-postgres" --network "$NET" \
		-e POSTGRES_DB=collabpads -e POSTGRES_USER=collabpads -e POSTGRES_PASSWORD="$PW" \
		postgres:17-alpine >/dev/null
	wait_for "$NET-postgres" sh -c "psql -U collabpads -h 127.0.0.1 -c 'SELECT 1' collabpads"
	run_tests postgres "$NET-postgres" "$@"
fi
