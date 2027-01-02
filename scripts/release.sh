#!/usr/bin/env bash
#
# The one production release procedure, run on the host by both the Deploy and
# the Rollback workflows (docs/plans/DEPLOYMENT-IMPROVEMENTS-2026-12-15.md, D2/D5/D6).
#
#   scripts/release.sh deploy <git-sha> <sha256:digest> <backup-file>
#   scripts/release.sh rollback [previous|last-good|<git-sha>]
#
# Both paths share every step after the image is chosen: drain Horizon, replace
# only the app container, invalidate cached data, rebuild the bootstrap caches
# (never views), sync schedule monitoring, prebuild the sitemap and run the smoke
# checks. Only deploy takes a verified backup and runs forward migrations;
# rollback never touches the schema, so a database restore stays a manual step.
#
# State lives in $RELEASE_STATE_DIR:
#   attempted.env   the last release attempted, written before the swap
#   known-good.env  CURRENT_* and PREVIOUS_* releases that passed every check,
#                   advanced together (one atomic rename) only after the smoke
#                   checks pass, so a failed candidate never becomes known good
#   hold            placed by the operator while a historic batch is open; its
#                   presence refuses every release, and its text says why
#   lock            locked while a deploy or rollback runs, so that a second one is
#                   refused. The file stays; deleting it would let two overlap
#   logs/           the last five outgoing containers' logs, which Docker
#                   deletes with the container
#
# The image is addressed by digest throughout. The git SHA is kept only as the
# release identifier the app reports (APP_RELEASE_IDENTIFIER).

# ShellCheck takes the `exit` on the last line to mean that nothing calls the functions.
# shellcheck disable=SC2329
set -euo pipefail

COMPOSE_FILE="${COMPOSE_FILE:-docker-compose.prod.yml}"
ENV_FILE="${ENV_FILE:-.env.production}"
IMAGE_REPO="${IMAGE_REPO:-ghcr.io/garethclarridge/crockenhill}"
RELEASE_STATE_DIR="${RELEASE_STATE_DIR:-releases}"
SMOKE_SCRIPT="${SMOKE_SCRIPT:-./scripts/post-deploy-smoke.sh}"
# The app image is several gigabytes. Pulling into a nearly full disk is what
# takes Docker, and the database with it, down.
MIN_FREE_GB="${MIN_FREE_GB:-8}"
DEPENDENCY_SERVICES="${DEPENDENCY_SERVICES:-mysql redis caddy}"
# The sha256 of docker-compose.prod.yml the repository has approved. The host
# file must match it exactly: infrastructure changes are staged by the operator
# (docs/operations/production.md), never by a release.
APPROVED_COMPOSE_SHA256="${APPROVED_COMPOSE_SHA256:-}"
# Read once, here, so a value left in $ENV_FILE cannot lift a hold.
hold_override="${RELEASE_HOLD_OVERRIDE:-}"

mode=''
target_sha=''
target_digest=''
known_good_file="$RELEASE_STATE_DIR/known-good.env"
attempted_file="$RELEASE_STATE_DIR/attempted.env"
hold_file="$RELEASE_STATE_DIR/hold"
lock_file="$RELEASE_STATE_DIR/lock"
held=''
# What to do about a refusal made before anything changed; empty once that is past.
refusal_advice=''
dependency_ids_before=''

CURRENT_SHA=''
CURRENT_DIGEST=''
PREVIOUS_SHA=''
PREVIOUS_DIGEST=''

log() {
  printf '==> %s\n' "$*"
}

die() {
  printf 'ERROR: %s\n' "$*" >&2
  exit 1
}

# Every Docker command goes through here, without the release lock (descriptor 9): one
# that outlived this script would otherwise keep it. `env` makes it a plain program,
# because a function or builtin can leave a copy of the descriptor open.
docker() {
  env docker "$@" 9<&-
}

# docker-compose.prod.yml requires APP_IMAGE_DIGEST and RELEASE_SHA, and Compose
# interpolates the whole file for every command. Until release() exports the
# real values, read-only calls (ps, exec, images, config) get a placeholder that
# names no image, so nothing can be started from it by mistake.
compose() {
  APP_IMAGE_DIGEST="${APP_IMAGE_DIGEST:-sha256:0000000000000000000000000000000000000000000000000000000000000000}" \
    RELEASE_SHA="${RELEASE_SHA:-unset}" \
    docker compose -f "$COMPOSE_FILE" --env-file "$ENV_FILE" "$@"
}

app_exec() {
  compose exec -T app "$@"
}

image_ref() {
  printf '%s@%s' "$IMAGE_REPO" "$1"
}

is_sha() {
  [[ "$1" =~ ^[0-9a-f]{40}$ ]]
}

is_digest() {
  [[ "$1" =~ ^sha256:[0-9a-f]{64}$ ]]
}

# ---------------------------------------------------------------------------
# Failure report
# ---------------------------------------------------------------------------

report_failure() {
  local status="$1"

  [ "$status" -eq 0 ] && return 0

  # Nothing went wrong and nothing changed, so there is nothing to recover.
  if [ -n "$held" ]; then
    printf '\nRelease held (%s %s). The running release was not changed.\n' "$mode" "${target_sha:-?}" >&2
    printf '  Remove %s when the batch is finished, then re-run this workflow.\n' "$hold_file" >&2
    return 0
  fi

  if [ -n "$refusal_advice" ]; then
    printf '\nThis %s changed nothing. %s\n' "$mode" "$refusal_advice" >&2
    [ -z "$CURRENT_SHA" ] ||
      printf '  Recovery target:     last known good %s (%s)\n' "$CURRENT_SHA" "$(image_ref "$CURRENT_DIGEST")" >&2
    return 0
  fi

  local running_sha running_image
  running_sha="$(running_release_sha 2>/dev/null || true)"
  running_image="$(running_image_id 2>/dev/null || true)"

  {
    printf '\n'
    printf 'RELEASE FAILED (%s %s).\n' "$mode" "${target_sha:-?}"
    printf '  Running app release: %s\n' "${running_sha:-unknown}"
    printf '  Running app image:   %s\n' "${running_image:-unknown}"
    if [ -n "$CURRENT_SHA" ]; then
      printf '  Recovery target:     last known good %s (%s)\n' "$CURRENT_SHA" "$(image_ref "$CURRENT_DIGEST")"
      printf '  Recover with the Rollback workflow, target "last-good".\n'
    else
      printf '  Recovery target:     none recorded; see docs/operations/production.md.\n'
    fi
    printf '  The database is never restored automatically.\n'
  } >&2
}

trap 'report_failure $?' EXIT

# ---------------------------------------------------------------------------
# Release records
# ---------------------------------------------------------------------------

load_known_good() {
  if [ -f "$known_good_file" ]; then
    # shellcheck source=/dev/null
    . "$known_good_file"
  fi
}

write_state_file() {
  local file="$1"
  shift
  local tmp="${file}.tmp.$$"

  printf '%s\n' "$@" >"$tmp"
  mv -f "$tmp" "$file"
}

write_known_good() {
  write_state_file "$known_good_file" \
    "CURRENT_SHA=$1" "CURRENT_DIGEST=$2" "PREVIOUS_SHA=$3" "PREVIOUS_DIGEST=$4"
  CURRENT_SHA="$1"
  CURRENT_DIGEST="$2"
  PREVIOUS_SHA="$3"
  PREVIOUS_DIGEST="$4"
}

record_attempt() {
  write_state_file "$attempted_file" \
    "ATTEMPTED_KIND=$mode" \
    "ATTEMPTED_SHA=$target_sha" \
    "ATTEMPTED_DIGEST=$target_digest" \
    "ATTEMPTED_AT=$(date -u +%Y-%m-%dT%H:%M:%SZ)"
}

# ---------------------------------------------------------------------------
# What is running
# ---------------------------------------------------------------------------

app_container() {
  compose ps -q app | head -n 1
}

running_image_id() {
  local container
  container="$(app_container)"
  [ -n "$container" ] || return 1
  docker inspect --format '{{.Image}}' "$container"
}

running_release_sha() {
  local container sha
  container="$(app_container)"
  [ -n "$container" ] || return 1
  sha="$(docker inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$container" |
    sed -n 's/^APP_RELEASE_IDENTIFIER=//p' | head -n 1)"

  # Releases before this script did not set APP_RELEASE_IDENTIFIER; their
  # image was pulled by its SHA tag.
  if [ -z "$sha" ]; then
    sha="$(docker inspect --format '{{.Config.Image}}' "$container" |
      sed -n -E "s|^${IMAGE_REPO}:([0-9a-f]{40})$|\\1|p")"
  fi

  printf '%s\n' "$sha"
}

app_answers_up() {
  [ "$(app_exec curl -sS -o /dev/null -w '%{http_code}' --max-time 5 http://127.0.0.1/up 2>/dev/null | tr -d '\r')" = '200' ]
}

# The first release under this script has no record to roll back to. Seed one
# from the image that is running now, but only once it has proved it serves.
seed_known_good() {
  [ -f "$known_good_file" ] && return 0

  local sha image digest
  sha="$(running_release_sha || true)"
  image="$(running_image_id || true)"

  if ! is_sha "${sha:-}" || [ -z "$image" ] || ! app_answers_up; then
    log "No known-good record, and the running app cannot be verified; none seeded."
    return 0
  fi

  digest="$(docker image inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "$image" |
    sed -n "s|^${IMAGE_REPO}@||p" | head -n 1)"

  if ! is_digest "${digest:-}"; then
    log "No known-good record, and the running image has no registry digest; none seeded."
    return 0
  fi

  log "Seeding the known-good record from the verified running release ${sha}."
  write_known_good "$sha" "$digest" '' ''
}

# ---------------------------------------------------------------------------
# Preconditions
# ---------------------------------------------------------------------------

# GitHub runs one production job at a time, but it cannot see a release started by
# hand on the server, or one still going there after its job was cut off. The lock
# belongs to descriptor 9, so it ends with this script however that ends. It is
# opened for reading because the file may belong to another user.
#
# If the script is killed during a Docker command, the lock can free while that
# command, or a migration it started in a container, carries on. That is the lesser
# evil: a leftover that hung with the lock would refuse the rollback that recovery
# needs. After a kill, check `docker ps` before releasing again.
take_release_lock() {
  local status=0

  refusal_advice='Put that right on the server first.'
  mkdir -p "$RELEASE_STATE_DIR"
  [ -e "$lock_file" ] || : >"$lock_file"
  exec 9<"$lock_file"

  # 75 is ours for "already locked", because flock's own failures have other codes.
  flock -n -E 75 9 || status=$?

  case "$status" in
    0) refusal_advice='' ;;
    75)
      refusal_advice='Wait for the other one to finish, then check whether this is still needed.'
      die "Another release or rollback is running on this server (lock: $lock_file)."
      ;;
    127) die "flock is not installed, so nothing would stop a second release from overlapping this one." ;;
    *) die "Could not lock $lock_file: flock failed with status $status." ;;
  esac
}

# A historic batch can only be published by the release it was prepared on, so a
# release in the middle of one strands it. A rollback may still be needed to
# keep the site up; a deploy never is.
check_release_hold() {
  [ -e "$hold_file" ] || return 0

  local reason
  reason="$(cat "$hold_file" 2>/dev/null || true)"

  if [ "$mode" = 'rollback' ] && [ "$hold_override" = 'true' ]; then
    log "WARNING: overriding the release hold (${reason:-No reason was recorded}). Any historic batch now open must be prepared again."
    return 0
  fi

  held=1
  die "Releases are on hold: ${reason:-No reason was recorded}"
}

load_env_file() {
  [ -f "$ENV_FILE" ] || die "Missing $ENV_FILE."

  set -a
  # shellcheck source=/dev/null
  . "./$ENV_FILE"
  set +a

  : "${APP_URL:?Missing APP_URL in $ENV_FILE}"
}

check_compose_file() {
  [ -n "$APPROVED_COMPOSE_SHA256" ] || die "APPROVED_COMPOSE_SHA256 is not set."

  refusal_advice='Put the matching Compose file in place first: until then a rollback is refused as well.'
  [ -f "$COMPOSE_FILE" ] || die "Missing $COMPOSE_FILE."

  local actual
  actual="$(sha256sum "$COMPOSE_FILE" | cut -d' ' -f1)"

  if [ "$actual" != "$APPROVED_COMPOSE_SHA256" ]; then
    die "$COMPOSE_FILE on this host (sha256 $actual) is not the approved file ($APPROVED_COMPOSE_SHA256). Stage the approved file by hand (docs/operations/production.md, 'Changing infrastructure') before releasing or rolling back."
  fi

  refusal_advice=''

  compose config --quiet >/dev/null || die "$COMPOSE_FILE does not validate."
}

check_dependency_health() {
  local service status

  for service in mysql redis; do
    status="$(compose ps "$service" --format '{{.Status}}' 2>/dev/null || true)"

    case "$status" in
      *'(healthy)'*) ;;
      *) die "Dependency $service is not healthy (${status:-not running}). Releases never start or recreate dependencies; repair it by the maintenance procedure first." ;;
    esac
  done
}

dependency_container_ids() {
  local service
  for service in $DEPENDENCY_SERVICES; do
    printf '%s=%s\n' "$service" "$(compose ps -q "$service" | head -n 1)"
  done
}

check_dependencies_unchanged() {
  local after
  after="$(dependency_container_ids)"

  if [ "$after" != "$dependency_ids_before" ]; then
    printf 'Before:\n%s\nAfter:\n%s\n' "$dependency_ids_before" "$after" >&2
    die "A dependency container changed during the release."
  fi
}

# ---------------------------------------------------------------------------
# Images
# ---------------------------------------------------------------------------

image_id_for() {
  docker image inspect --format '{{.Id}}' "$1" 2>/dev/null
}

# Remove this repository's images other than the protected releases. Other
# images (MySQL, Redis, Caddy) are never touched by a release.
remove_unprotected_images() {
  local keep=() id ref

  for ref in "$@"; do
    [ -n "$ref" ] || continue
    id="$(image_id_for "$ref" || true)"
    [ -n "$id" ] && keep+=("$id")
  done

  id="$(running_image_id 2>/dev/null || true)"
  [ -n "$id" ] && keep+=("$id")

  docker image ls --no-trunc --format '{{.ID}}' "$IMAGE_REPO" | sort -u | while read -r id; do
    [ -n "$id" ] || continue
    if [[ " ${keep[*]:-} " == *" $id "* ]]; then
      continue
    fi
    docker image rm "$id" >/dev/null 2>&1 || log "Could not remove image $id; left in place."
  done
}

protected_refs() {
  local digest
  for digest in "$CURRENT_DIGEST" "$PREVIOUS_DIGEST" "$@"; do
    if [ -n "$digest" ]; then
      image_ref "$digest"
      printf '\n'
    fi
  done
}

free_kilobytes() {
  df -Pk "$(docker info --format '{{.DockerRootDir}}')" | awk 'NR == 2 { print $4 }'
}

ensure_image_present() {
  local ref
  ref="$(image_ref "$target_digest")"

  if image_id_for "$ref" >/dev/null; then
    log "Using the retained local image $ref."
    return 0
  fi

  # shellcheck disable=SC2046 # one ref per line, none contain spaces
  remove_unprotected_images $(protected_refs "$target_digest")

  local needed=$((MIN_FREE_GB * 1024 * 1024)) free
  free="$(free_kilobytes)"

  if [ "${free:-0}" -lt "$needed" ]; then
    die "Only $((free / 1024 / 1024)) GB free for Docker; ${MIN_FREE_GB} GB are needed to pull the image."
  fi

  log "Pulling $ref."
  docker pull "$ref" >/dev/null
}

verify_running_image() {
  local expected actual
  expected="$(image_id_for "$(image_ref "$target_digest")")"
  actual="$(running_image_id)"

  [ "$expected" = "$actual" ] ||
    die "The app is running image $actual, not the release image $expected."

  [ "$(running_release_sha)" = "$target_sha" ] ||
    die "The app reports release $(running_release_sha), not $target_sha."
}

# ---------------------------------------------------------------------------
# Release steps
# ---------------------------------------------------------------------------

backup_database() {
  local backup_file="$1"

  : "${DB_DATABASE:?Missing DB_DATABASE in $ENV_FILE}"
  : "${DB_USERNAME:?Missing DB_USERNAME in $ENV_FILE}"
  : "${DB_PASSWORD:?Missing DB_PASSWORD in $ENV_FILE}"

  log "Backing up the database to $backup_file."

  # A consistent InnoDB snapshot that takes no table locks, written to a
  # .partial name and only renamed once mysqldump and gzip -t have passed and the
  # dump ends with mysqldump's own closing line, which a dump cut short lacks even
  # when every command reports success. `tail` reads to the end, so gzip never
  # meets a closed pipe. Any failure stops the release before migrations.
  local partial="${backup_file}.partial"
  mkdir -p "$(dirname "$backup_file")"
  rm -f "$partial"

  if ! (
    umask 077
    compose exec -T -e MYSQL_PWD="$DB_PASSWORD" mysql \
      mysqldump --single-transaction --quick --skip-lock-tables --no-tablespaces --set-gtid-purged=OFF \
      --triggers --hex-blob -u"$DB_USERNAME" "$DB_DATABASE" | gzip >"$partial"
  ) || ! gzip -t "$partial" || [[ "$(gzip -dc "$partial" | tail -n 1)" != '-- Dump completed'* ]]; then
    rm -f "$partial"
    die "The database backup failed; nothing was migrated."
  fi

  mv "$partial" "$backup_file"

  # Keep the five newest backups.
  # shellcheck disable=SC2012 # names are ours: db-<run>-<attempt>.sql.gz
  ls -t "$(dirname "$backup_file")"/*.sql.gz | tail -n +6 | xargs -r rm
}

migrate() {
  log "Migrating forward with the release image."
  compose run --rm --no-deps app php artisan migrate --pretend --force
  compose run --rm --no-deps app php artisan migrate --force
}

# Docker deletes a container's log with the container. Rollback shares this, so
# a failed release's log is kept as well. Called where `set -e` does not apply:
# a log that cannot be saved must never stop a release.
save_outgoing_log() {
  local container directory file
  directory="$RELEASE_STATE_DIR/logs"
  file="$directory/app-$(date -u +%Y%m%dT%H%M%SZ)-$(running_release_sha 2>/dev/null || true).log.gz"
  container="$(app_container)"
  [ -n "$container" ] || return 1

  if ! (
    umask 077
    mkdir -p "$directory" &&
      docker logs --timestamps "$container" 2>&1 | gzip >"$file.partial" &&
      mv "$file.partial" "$file"
  ); then
    rm -f "$file.partial"
    return 1
  fi

  # Keep the five newest.
  # shellcheck disable=SC2012 # names are ours: app-<time>-<sha>.log.gz
  ls -t "$directory"/*.log.gz | tail -n +6 | xargs -r rm
}

swap_app() {
  # First, because Supervisor restarts Horizon once it has stopped: any wait
  # between the two steps below is time for it to take a job the swap then kills.
  save_outgoing_log || log "Could not save the outgoing container's log; continuing."

  # Ask the outgoing Horizon to finish and stop consuming before the swap.
  # Tolerated because an unhealthy outgoing release must still be replaceable.
  app_exec php artisan horizon:terminate || log "horizon:terminate failed on the outgoing release; continuing."

  log "Replacing the app container."
  compose up -d --no-deps app
}

after_swap() {
  # Values serialized by another release must not rehydrate under this one.
  # Job locks and scheduler mutexes live in their own Redis database
  # (config/database.php, `locks`), so this clear cannot release them.
  app_exec php artisan cache:clear

  # Never view:cache or view:clear: live PHP-FPM workers are reading compiled
  # views (scripts/check-deploy-view-cache-safety.sh).
  app_exec php artisan optimize --except=views

  app_exec php artisan schedule-monitor:sync

  # public/ is the container's ephemeral layer, so a fresh container has no
  # sitemap and nginx serves the file statically; build it before the canaries.
  app_exec php artisan sitemap:generate
}

smoke() {
  CANARY_BASE_URL="$APP_URL" "$SMOKE_SCRIPT" 9<&-
}

promote() {
  if [ "$target_sha" = "$CURRENT_SHA" ] && [ "$target_digest" = "$CURRENT_DIGEST" ]; then
    log "Release $target_sha was already the known-good release."
    return 0
  fi

  if [ "$mode" = 'rollback' ] && [ "$target_sha" = "$PREVIOUS_SHA" ]; then
    # Rolling back: the release just left is not offered as the next
    # rollback target.
    write_known_good "$target_sha" "$target_digest" '' ''
  else
    write_known_good "$target_sha" "$target_digest" "$CURRENT_SHA" "$CURRENT_DIGEST"
  fi

  log "Known good: $CURRENT_SHA; previous: ${PREVIOUS_SHA:-none}."
}

common_preflight() {
  check_release_hold
  load_env_file
  # Before the checks below, so that a refusal can name the recovery target.
  load_known_good
  check_compose_file
  check_dependency_health
  dependency_ids_before="$(dependency_container_ids)"
  seed_known_good
  log "Running dependency images:"
  compose images mysql redis caddy || true
}

release() {
  local backup_file="${1:-}"

  export APP_IMAGE_DIGEST="$target_digest"
  export RELEASE_SHA="$target_sha"

  ensure_image_present
  # Again: a pull takes minutes, and a batch may have been opened in them.
  check_release_hold
  record_attempt

  if [ "$mode" = 'deploy' ]; then
    backup_database "$backup_file"
    migrate
  fi

  swap_app
  verify_running_image

  # For manual commands: docker compose ... --env-file releases/running.env
  write_state_file "$RELEASE_STATE_DIR/running.env" \
    "APP_IMAGE_DIGEST=$target_digest" "RELEASE_SHA=$target_sha"

  after_swap
  smoke
  check_dependencies_unchanged
  promote

  # shellcheck disable=SC2046
  remove_unprotected_images $(protected_refs)

  log "Release $target_sha ($(image_ref "$target_digest")) is live and known good."
}

# ---------------------------------------------------------------------------
# Entry points
# ---------------------------------------------------------------------------

deploy_command() {
  [ $# -eq 3 ] || die "Usage: release.sh deploy <git-sha> <sha256:digest> <backup-file>"

  target_sha="$1"
  target_digest="$2"
  is_sha "$target_sha" || die "Not a full git SHA: $target_sha"
  is_digest "$target_digest" || die "Not an image digest: $target_digest"

  common_preflight
  release "$3"
}

# Choose the rollback target. With no argument: the previous successful release
# when the known-good release is the one running, or the last known-good release
# when a failed swap has left something else running.
resolve_rollback_target() {
  local requested="${1:-}" running
  running="$(running_release_sha || true)"

  if [ -z "$requested" ]; then
    if [ -n "$CURRENT_SHA" ] && [ "$running" != "$CURRENT_SHA" ]; then
      requested='last-good'
    else
      requested='previous'
    fi
    log "No target given; using $requested."
  fi

  case "$requested" in
    previous)
      [ -n "$PREVIOUS_SHA" ] || die "No previous successful release is recorded."
      target_sha="$PREVIOUS_SHA"
      target_digest="$PREVIOUS_DIGEST"
      ;;
    last-good)
      [ -n "$CURRENT_SHA" ] || die "No known-good release is recorded."
      target_sha="$CURRENT_SHA"
      target_digest="$CURRENT_DIGEST"
      ;;
    *)
      is_sha "$requested" || die "Rollback target must be previous, last-good or a full git SHA, not: $requested"
      if [ "$requested" = "$CURRENT_SHA" ]; then
        target_sha="$CURRENT_SHA"
        target_digest="$CURRENT_DIGEST"
      elif [ "$requested" = "$PREVIOUS_SHA" ]; then
        target_sha="$PREVIOUS_SHA"
        target_digest="$PREVIOUS_DIGEST"
      else
        die "$requested is not a recorded successful release (known good ${CURRENT_SHA:-none}, previous ${PREVIOUS_SHA:-none})."
      fi
      ;;
  esac

  is_digest "$target_digest" || die "The record for $target_sha has no usable digest."

  if [ "$target_sha" = "$running" ] && [ "$(running_image_id || true)" = "$(image_id_for "$(image_ref "$target_digest")" || true)" ]; then
    die "Release $target_sha is already running."
  fi
}

rollback_command() {
  [ $# -le 1 ] || die "Usage: release.sh rollback [previous|last-good|<git-sha>]"

  common_preflight
  resolve_rollback_target "${1:-}"
  log "Rolling back to $target_sha ($(image_ref "$target_digest")). The schema is left as it is."
  release
}

main() {
  mode="${1:-}"
  shift || true

  case "$mode" in
    deploy | rollback) ;;
    *) die "Usage: release.sh deploy <git-sha> <sha256:digest> <backup-file> | rollback [target]" ;;
  esac

  take_release_lock
  "${mode}_command" "$@"
}

# On one line, so that Bash has read `exit` before main starts. The workflows upload this
# file over itself, and Bash would otherwise go on reading the new one when main returns.
# Not `main && exit`, which would switch off `set -e` inside main.
main "$@"; exit
