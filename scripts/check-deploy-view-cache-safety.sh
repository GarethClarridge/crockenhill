#!/usr/bin/env bash
#
# Live PHP-FPM workers read compiled Blade views during a release, so the
# release must rebuild bootstrap caches with `optimize --except=views` and never
# run view:cache or view:clear. The release steps live in scripts/release.sh,
# shared by the Deploy and Rollback workflows; the workflows are checked too so
# a step cannot creep back into them.
#
# Usage: check-deploy-view-cache-safety.sh [release-script [workflow ...]]

set -euo pipefail

release_script="${1:-scripts/release.sh}"
shift || true

if [[ $# -gt 0 ]]; then
  files=("$release_script" "$@")
else
  files=("$release_script" .github/workflows/deploy.yml .github/workflows/rollback.yml)
fi

for file in "${files[@]}"; do
  if [[ ! -f "$file" ]]; then
    echo "Missing $file"
    exit 1
  fi
done

if ! grep -Fq "php artisan optimize --except=views" "$release_script"; then
  echo "$release_script must use: php artisan optimize --except=views"
  exit 1
fi

for file in "${files[@]}"; do
  if grep -E "php artisan (view:cache|view:clear)\\b" "$file"; then
    echo "$file must not run view:cache or view:clear."
    exit 1
  fi

  if grep -F "php artisan optimize" "$file" | grep -Fv -- "--except=views" >/dev/null; then
    echo "Found unsafe optimize command in $file. Use --except=views."
    exit 1
  fi
done

echo "Deploy view cache safety check passed."
