#!/bin/bash
# Runs N load generator processes in parallel against one backend and prints
# a summary. A separate process serves the fake ACL endpoint on port 18099.
#
# Usage: run-parallel.sh <processes> <ve dir> <ws url> <health url> <out dir> [loadtest args...]
set -euo pipefail
N="$1"; VE="$2"; URL="$3"; HEALTH="$4"; OUT="$5"; shift 5
mkdir -p "$OUT"
cd "$(dirname "$0")"
node loadtest.js --ve "$VE" --acl-only --acl-port 18099 > "$OUT/acl.log" 2>&1 &
acl_pid=$!
trap 'kill "$acl_pid" 2>/dev/null || true' EXIT
sleep 1
pids=()
for i in $(seq 0 $((N - 1))); do
	node loadtest.js --ve "$VE" --url "$URL" --acl-port 0 --user-offset $((i * 1000000)) \
		--seed $((i + 1)) --page "Load $(date +%s) p$i" --json "$OUT/part-$i.json" "$@" > "$OUT/part-$i.log" 2>&1 &
	pids+=($!)
done
fail=0
for pid in "${pids[@]}"; do wait "$pid" || fail=1; done
curl -s "$HEALTH" > "$OUT/health.json" || true
node -e '
const fs = require("fs"), dir = process.argv[1];
const parts = fs.readdirSync(dir).filter(f => /^part-\d+\.json$/.test(f)).map(f => JSON.parse(fs.readFileSync(dir + "/" + f)));
const sum = k => parts.reduce((a, p) => a + p[k], 0);
const max = (k, s) => Math.max(...parts.map(p => p[k][s] ?? 0));
console.log(JSON.stringify({
	users: sum("users"), connected: sum("connected"),
	submissionsPerSecond: Math.round(sum("submissionsPerSecond")), transactionsPerSecond: Math.round(sum("transactionsPerSecond")),
	latencyP50: max("confirmLatencyMs", "p50"), latencyP95: max("confirmLatencyMs", "p95"), latencyP99: max("confirmLatencyMs", "p99"), latencyMax: max("confirmLatencyMs", "max"),
	joinP95: max("joinMs", "p95"), joinMax: max("joinMs", "max"),
	diverged: sum("sessionsDiverged"), errors: sum("errorCount"), closed: sum("closedUnexpectedly")
}));
' "$OUT"
exit $fail
