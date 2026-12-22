#!/bin/bash
# Run the full test suite from a temporary copy on the app container's own disk.
#
# Docker Desktop's shared folder makes every file read slow, which roughly doubles the suite's
# time. The copy avoids it. It holds .env.testing under both names, so nothing in it names the
# live database, and the script refuses to start the tests unless the copy resolves to `testing`.
# See AGENTS.md "Local hazards". Extra arguments go to `artisan test`.
#
#   scripts/test-suite.sh [--filter=... | --exclude-group=... | ...]

set -uo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)" || exit 1
CONTAINER=crockenhill-laravel.test-1
COPY=/tmp/crockenhill-suite
CREATED=0
CLONE=""

cd "$ROOT" || exit 1

refuse() { echo "Refused: $*" >&2; exit 1; }
in_container() { docker exec -u sail "$CONTAINER" "$@" < /dev/null; }
in_copy() { docker exec -u sail -w "$COPY" "$CONTAINER" "$@" < /dev/null; }
unpack() { docker exec -i -u sail "$CONTAINER" tar -xf - -C "$COPY"; }
pack() { COPYFILE_DISABLE=1 tar --no-xattrs --no-fflags -cf - "$@"; }

clean_up() {
    [ -n "$CLONE" ] && rm -rf "$CLONE"
    if [ "$CREATED" = 1 ]; then
        # An interrupted run leaves its workers going: stop only those started in the copy.
        in_container sh -c "for p in /proc/[0-9]*; do
            [ \"\$(readlink \$p/cwd 2>/dev/null)\" = $COPY ] && kill \${p#/proc/} 2>/dev/null; done; sleep 1; rm -rf $COPY"
    fi
}
trap clean_up EXIT
trap 'exit 130' INT TERM

# --- Before copying -------------------------------------------------------------------------
[ -d .git ] || refuse "run this from the main checkout."
case "$ROOT" in *crockenhill-round*) refuse "never run tests from a round clone." ;; esac
[ -f .env.testing ] || refuse "there is no .env.testing."
grep -qx 'DB_DATABASE=testing' .env.testing || refuse ".env.testing does not name the testing database."
mounted="$(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/var/www/html"}}{{.Source}}{{end}}{{end}}' "$CONTAINER" 2>/dev/null)"
[ "${mounted#/host_mnt}" = "$ROOT" ] || refuse "$CONTAINER is not running this checkout (it has '$mounted')."

busy="$(ps -eo command | grep -E 'artisan|phpunit|paratest' | grep -vE 'grep|boost:mcp|test-suite\.sh')"
[ -z "$busy" ] || refuse "another artisan command or test run is active:
$busy"
if in_container pgrep -f 'phpunit|paratest' > /dev/null; then
    refuse "tests are already running in $CONTAINER."
fi

# mkdir also stops two of these running at once.
in_container mkdir "$COPY" || refuse "$COPY already exists in $CONTAINER; check nothing is using it, then delete it."
CREATED=1

# --- Copy -----------------------------------------------------------------------------------
echo "Copying the checkout into $CONTAINER..."
CLONE="$(mktemp -d)" || refuse "could not make a temporary folder."
# Some tests read the commit and the list of tracked files from .git: the last commit and this
# checkout's own index are enough.
git clone -q --depth 1 --no-checkout "file://$ROOT" "$CLONE/repo" || refuse "could not copy the git data."
cp .git/index "$CLONE/repo/.git/index" || refuse "could not copy the git index."
(cd "$CLONE/repo" && pack .git) | unpack || refuse "could not copy the git data."

# Tracked and new files as they are on disk, uncommitted edits included.
git ls-files -z --cached --others --exclude-standard \
    | while IFS= read -r -d '' file; do
        if [ -e "$file" ] || [ -L "$file" ]; then printf '%s\0' "$file"; fi
    done > "$CLONE/files"
pack --null -T "$CLONE/files" | unpack || refuse "could not copy the project files."
pack vendor public/build | unpack || refuse "could not copy vendor and the built assets."

docker exec -i -u sail "$CONTAINER" sh -c "cat > $COPY/.env.testing && cp $COPY/.env.testing $COPY/.env" < .env.testing \
    || refuse "could not write the test settings."
in_copy mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/testing \
    storage/framework/views storage/logs bootstrap/cache || refuse "could not make the storage folders."

# --- Check the copy before any test runs ----------------------------------------------------
in_copy cmp -s .env .env.testing || refuse "the copy's two settings files differ."
in_copy test ! -e bootstrap/cache/config.php || refuse "the copy holds a cached configuration."
outside="$(in_copy sh -c "find . -type l -exec readlink -m {} + | grep -v '^$COPY/'")"
[ -z "$outside" ] || refuse "the copy links to files outside it:
$outside"

resolved="$(in_copy env APP_ENV=testing php artisan tinker --execute \
    'echo base_path()."|".config("database.default")."|".config("database.connections.mysql.database")."|".storage_path();' | tail -1)"
[ "$resolved" = "$COPY|mysql|testing|$COPY/storage" ] || refuse "the copy resolves to unexpected settings: $resolved"

# --- Test -----------------------------------------------------------------------------------
in_copy php artisan test --parallel --compact "$@"
