#!/bin/bash
# Control a historic round running from its frozen clone (docs/plans/HISTORIC-ROUND-RUNBOOK.md §5.2).
# Runs on the host. Every command goes to the round's own `round-tools` container, so it runs the
# clone's code against the round's Redis databases; nothing here touches the working checkout.
#
#   ROUND_SNAPSHOT=<dir below storage/app/private> scripts/historic-round/round.sh <command>
#
#   status          paused or not, queue depths, watcher progress, recent stop
#   pause           pause every worker queue, then wait until no job is reserved (a cut can take 15 min)
#   resume          resume every queue; refused while the watcher's stop file stands
#   stop | start    latch a manual stop and shut down the round workers | start after release
#   watch [opts]    start the watcher for ROUND_SNAPSHOT (restart it to re-read watch-state.json);
#                   options pass through, e.g. --auto-approve
#   artisan ...     run an artisan command in round-tools (e.g. historic-import:rerun-extract …)
set -euo pipefail

TOOLS=${ROUND_TOOLS:-crockenhill-round-round-tools-1}
PROJECT=${ROUND_PROJECT:-crockenhill-round}
in_tools() { docker exec -u sail -w /var/www/html "$TOOLS" "$@"; }
art() { in_tools php artisan "$@"; }
queues() { in_tools php artisan tinker --execute 'echo implode(" ", app(App\Services\HistoricMedia\HistoricRerunWatch::class)->queues());'; }
connection() { in_tools php artisan tinker --execute 'echo config("queue.default");'; }
snapshot_dir() { echo "storage/app/private/${ROUND_SNAPSHOT:?set ROUND_SNAPSHOT to the round snapshot directory}"; }
workers() { docker ps -a --filter "label=com.docker.compose.project=$PROJECT" --format '{{.Names}}' | grep -v round-tools; }

wait_idle() {
    while true; do
        reserved=$(in_tools php scripts/historic-round/queue-state.php --reserved)
        [ "$reserved" = "0" ] && { echo "idle: no job reserved"; return; }
        echo "$(date -u +%H:%M:%S) waiting for $reserved reserved job(s) to finish"
        sleep 30
    done
}

case "${1:-status}" in
    status)
        in_tools php scripts/historic-round/queue-state.php
        dir=$(snapshot_dir)
        in_tools php -r '$s = json_decode((string) @file_get_contents($argv[1]."/watch-status.json"), true) ?: []; $p = $s["progress"] ?? []; echo "watcher checked ", $p["checked_at"] ?? "never", ": ", json_encode($p["runs"] ?? []), "; failed jobs since start ", $p["failed_jobs_since_start"] ?? "?", PHP_EOL;' "$dir"
        in_tools php -r '
            $status = json_decode((string) @file_get_contents($argv[1]."/watch-status.json"), true) ?: [];
            $decision = $status["dispatch"] ?? [];
            if (($decision["expires_at"] ?? 0) > time()) {
                echo "Canary ", $decision["canary_run_id"] ?? "unselected",
                    " | approved stages ", implode(",", $decision["approved_stages"] ?? []) ?: "none",
                    " | held stages ", implode(",", array_keys(array_filter($decision["held_stages"] ?? []))) ?: "none", PHP_EOL;
            } else {
                echo "Dispatch withheld (no fresh decision)", PHP_EOL;
            }
            foreach ($status["exceptions"] ?? [] as $exception) {
                if (($exception["action"] ?? "") === "review" && ($exception["kind"] ?? "") !== "job_failed") {
                    continue;
                }
                printf("%s %s | %s | first %s | last %s%s\n",
                    $exception["active"] ? $exception["action"] : "cleared",
                    implode(",", $exception["members"]),
                    $exception["message"], $exception["first_seen"], $exception["last_seen"],
                    $exception["cleared_at"] ? " | cleared ".$exception["cleared_at"] : "");
            }' "$dir"
        if in_tools test -f "$dir/watch-stop.json"; then
            in_tools php -r '
                $stop = json_decode((string) @file_get_contents($argv[1]), true) ?: [];
                echo "Round stop latched | reserved ", array_sum($stop["reserved"] ?? []), PHP_EOL;
                foreach ($stop["stops"] ?? [] as $reason) echo "  ", $reason, PHP_EOL;
                foreach ($stop["errors"] ?? [] as $queue => $error) echo "  ", $queue, " | ", $error, PHP_EOL;
            ' "$dir/watch-stop.json"
        fi
        ;;
    pause)
        c=$(connection)
        for q in $(queues); do art queue:pause "$c:$q" >/dev/null; done
        echo "paused every queue"
        wait_idle
        ;;
    resume)
        dir=$(snapshot_dir)
        if in_tools test -f "$dir/watch-stop.json"; then
            echo "refused: the watcher stopped ($dir/watch-stop.json). Fix the cause and archive the stop file before resuming." >&2
            in_tools cat "$dir/watch-stop.json" >&2
            exit 1
        fi
        c=$(connection)
        for q in $(queues); do art queue:resume "$c:$q" >/dev/null; done
        echo "resumed every queue"
        ;;
    stop)
        shift
        art historic-import:rerun-watch "${ROUND_SNAPSHOT:?set ROUND_SNAPSHOT}/snapshot.json" --stop="${*:-manual round stop}" || true
        in_tools test -f "$(snapshot_dir)/watch-stop.json"
        wait_idle
        workers | xargs -r docker stop
        echo "round workers stopped"
        ;;
    start)
        if in_tools test -f "$(snapshot_dir)/watch-stop.json"; then
            echo "refused: fix and archive the latched stop before starting workers" >&2
            exit 1
        fi
        workers | xargs -r docker start
        "$0" resume
        ;;
    watch)
        shift
        dir=$(snapshot_dir)
        in_tools pkill -f "historic-import:rerun-watch" || true
        docker exec -d -u sail -w /var/www/html "$TOOLS" sh -c 'snap="$1"; shift; exec php artisan historic-import:rerun-watch "$snap" "$@" >> storage/logs/round-watch.log 2>&1' sh "$ROUND_SNAPSHOT/snapshot.json" "$@"
        echo "watcher started for $ROUND_SNAPSHOT $* (log storage/logs/round-watch.log)"
        ;;
    artisan)
        shift
        art "$@"
        ;;
    *)
        sed -n '2,17p' "$0"
        exit 1
        ;;
esac
