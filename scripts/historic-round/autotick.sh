#!/bin/bash
# The round's cutting loop, inside round-tools (the clone's code). Start once:
#   docker exec -d -u sail -w /var/www/html crockenhill-round-round-tools-1 \
#       env ROUND_SNAPSHOT=<dir> bash scripts/historic-round/autotick.sh
#
# Every 10 minutes: cut ready runs from the snapshot directory’s explicit extract-runs.txt.
# rerun-extract enforces the watcher decision and canary approval before each dispatch.
# The list is always explicit; an empty one dispatches nothing (rerun-extract refuses it besides).
# Logs each pass to storage/logs/round-autotick/<UTC>.log and latest.log.
set -uo pipefail
cd /var/www/html || exit 1
DIR="storage/app/private/${ROUND_SNAPSHOT:?set ROUND_SNAPSHOT}"
LOG=storage/logs/round-autotick
mkdir -p "$LOG"
echo $$ > "$LOG/pid"

while true; do
    T=$(date -u +%Y%m%dT%H%M%SZ)
    {
        echo "== $T"
        state=$(php scripts/historic-round/queue-state.php | tail -1)
        echo "$state"
        if [ -f "$DIR/watch-stop.json" ]; then
            echo "watcher stopped: dispatching nothing"
        elif ! echo "$state" | grep -q "^all queues: 0 paused"; then
            echo "queues paused: dispatching nothing"
        else
            runs=$(php -r '
                $directory = $argv[1];
                $status = json_decode((string) @file_get_contents($directory."/watch-status.json"), true) ?: [];
                $decision = $status["dispatch"] ?? [];
                $hash = is_file($directory."/snapshot.json") ? hash_file("sha256", $directory."/snapshot.json") : false;
                if (!$hash || ($decision["snapshot_sha256"] ?? null) !== $hash
                    || ($decision["expires_at"] ?? 0) <= time()
                    || ($decision["held_stages"]["cut"] ?? true) || !in_array("cut", $decision["approved_stages"] ?? [], true)) {
                    exit(1);
                }
                $listed = array_filter(array_map("intval", preg_split("/\s+/", trim((string) @file_get_contents($directory."/extract-runs.txt")))));
                echo implode(" ", array_diff($listed, $decision["excluded_runs"] ?? []));' "$DIR")
            if [ "$?" -ne 0 ]; then
                echo "no fresh watcher permission to cut: dispatching nothing"
            elif [ -z "$runs" ]; then
                echo "no eligible runs listed to cut"
            else
                php artisan historic-import:rerun-extract "$ROUND_SNAPSHOT/snapshot.json" $runs --max=500 --execute --no-interaction > "$LOG/$T-extract.txt" 2>&1
                echo "extract: $(tail -1 "$LOG/$T-extract.txt")"
            fi
        fi
    } > "$LOG/$T.log" 2>&1
    cp "$LOG/$T.log" "$LOG/latest.log"
    sleep 600
done
