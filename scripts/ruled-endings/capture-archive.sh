#!/usr/bin/env bash
# Plan the whole local archive with the code as it stands, for compare-archive.php to set beside another capture (#1546).
# Reads only: nothing is cut, queued, published or paid for. Never run it while the code is being edited.
#
#     scripts/ruled-endings/capture-archive.sh NAME [SHARDS [RUN...]]
#     DRIFT=late:0.1 scripts/ruled-endings/capture-archive.sh NAME ...
#
# DRIFT moves every saved word timing early, late or mixed by that many seconds, to see which decisions rest on it.
# The whole archive takes about seven minutes in nine shards. Name a few runs to try a change on them in seconds first.
# Results go to storage/scratch/edge-archive/NAME, which must not exist: a capture is never added to or replaced.
set -euo pipefail
cd "$(dirname "$0")/../.."
name="${1:?Name the capture}"
shards="${2:-6}"
runs=("${@:3}")
[[ "$name" =~ ^[A-Za-z0-9_-]+$ && "$shards" =~ ^[1-9][0-9]*$ ]] || { echo 'Use letters, digits, - and _ in the name, and a number of shards.' >&2; exit 2; }
directory="storage/scratch/edge-archive/$name"
mkdir -p storage/scratch/edge-archive
drift="${DRIFT:-none}"
[[ "$drift" =~ ^(none|(early|late|mixed):[0-9]+(\.[0-9]+)?)$ ]] || { echo 'DRIFT is early, late or mixed, a colon and a number of seconds.' >&2; exit 2; }
mkdir "$directory"
label="$(git rev-parse --short HEAD)$(git diff --quiet HEAD -- app config database resources routes bootstrap composer.lock || echo ' with uncommitted changes')"
[[ "$drift" == none ]] || label="$label, word timings moved $drift"

workers=()
for ((shard = 0; shard < shards; shard++)); do
    vendor/bin/sail php -d memory_limit=2G scripts/ruled-endings/capture-archive.php "$shard" "$shards" "$label" "$drift" ${runs[@]+"${runs[@]}"} \
        > "$directory/$shard.jsonl" 2> "$directory/$shard.err" < /dev/null &
    workers+=("$!")
done

failed=0
for worker in "${workers[@]}"; do
    wait "$worker" || failed=1
done
find "$directory" -name '*.err' -empty -delete
echo "$(cat "$directory"/*.jsonl | grep -c '^{"run":') recordings captured in $directory, $(cat "$directory"/*.jsonl | grep -c '"error":' || true) with an error"
exit "$failed"
