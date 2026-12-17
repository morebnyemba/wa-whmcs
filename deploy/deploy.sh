#!/usr/bin/env bash
# Deploy the central app to the cPanel account over SSH (ARCHITECTURE.md §10.3, ADR-011).
#
#   deploy/deploy.sh build                     build central-<sha>.tgz locally (vendor included, no dev deps)
#   deploy/deploy.sh release  central-X.tgz    upload, migrate, switch the `current` symlink, smoke test
#   deploy/deploy.sh rollback                  point `current` back at the previous release
#
# Required environment:
#   DEPLOY_SSH     ssh target, e.g. cpuser@server.example.com (key-based auth)
#   APP_URL        public URL, e.g. https://wagw-central.credible.host
# Optional:
#   DEPLOY_ROOT    remote app root (default: ~/wagw)
#   REMOTE_PHP     remote PHP 8.3+ binary (default: php); use the path hostcheck.php recommends
#   DEPLOY_SSH_OPTS extra ssh options
#
# Remote layout:  $DEPLOY_ROOT/releases/<timestamp>/   $DEPLOY_ROOT/current -> releases/<ts>
#                 $DEPLOY_ROOT/shared/.env (600)        $DEPLOY_ROOT/shared/storage/
# The messaging subdomain's document root must be $DEPLOY_ROOT/current/public.
set -euo pipefail

DEPLOY_ROOT="${DEPLOY_ROOT:-wagw}"
REMOTE_PHP="${REMOTE_PHP:-php}"
KEEP_RELEASES=3
HERE="$(cd "$(dirname "$0")/.." && pwd)"

die() { echo "deploy: $*" >&2; exit 1; }
remote() { ssh ${DEPLOY_SSH_OPTS:-} "$DEPLOY_SSH" "$@"; }

cmd_build() {
  local sha; sha="$(git -C "$HERE" rev-parse --short HEAD 2>/dev/null || date +%Y%m%d%H%M%S)"
  local out="$HERE/central-$sha.tgz"
  (cd "$HERE/central" && composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist)
  tar -C "$HERE" -czf "$out" \
      --exclude='central/.env' --exclude='central/storage' --exclude='central/tests' \
      --exclude='central/node_modules' --exclude='central/database/database.sqlite' central
  # restore dev dependencies for local work
  (cd "$HERE/central" && composer install --no-interaction --prefer-dist >/dev/null)
  echo "$out"
}

cmd_release() {
  local artifact="${1:-}"
  [ -f "$artifact" ] || die "artifact not found: $artifact"
  [ -n "${DEPLOY_SSH:-}" ] || die "DEPLOY_SSH is not set"
  [ -n "${APP_URL:-}" ] || die "APP_URL is not set"
  local ts; ts="$(date -u +%Y%m%d%H%M%S)"
  local rel="$DEPLOY_ROOT/releases/$ts"

  echo "==> upload $artifact -> $rel"
  remote "mkdir -p '$rel' '$DEPLOY_ROOT/shared/storage'"
  scp ${DEPLOY_SSH_OPTS:-} "$artifact" "$DEPLOY_SSH:$rel/release.tgz"

  echo "==> unpack, link shared files, back up, migrate, switch"
  remote "set -euo pipefail
    cd ~ && ROOT=\"\$(cd '$DEPLOY_ROOT' && pwd)\"
    cd \"\$ROOT/releases/$ts\"
    tar -xzf release.tgz --strip-components=1 && rm release.tgz
    test -f \"\$ROOT/shared/.env\" || { echo 'shared/.env missing: create it from .env.example (chmod 600)'; exit 1; }
    ln -sfn \"\$ROOT/shared/.env\" .env
    rm -rf storage && ln -sfn \"\$ROOT/shared/storage\" storage
    mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs storage/app/media storage/backups
    if [ -L \"\$ROOT/current\" ]; then
      (cd \"\$ROOT/current\" && '$REMOTE_PHP' artisan wagw:backup 2>/dev/null || echo 'note: pre-deploy backup failed (is mysqldump available?)')
      (cd \"\$ROOT/current\" && '$REMOTE_PHP' artisan down --retry=15 || true)
    fi
    '$REMOTE_PHP' artisan migrate --force
    '$REMOTE_PHP' artisan config:cache
    '$REMOTE_PHP' artisan route:cache
    '$REMOTE_PHP' artisan view:cache
    ln -sfn \"releases/$ts\" \"\$ROOT/current.tmp\" && mv -Tf \"\$ROOT/current.tmp\" \"\$ROOT/current\"
    cd \"\$ROOT/current\" && '$REMOTE_PHP' artisan up
    ls -1dt \"\$ROOT\"/releases/* | tail -n +$((KEEP_RELEASES + 1)) | xargs -r rm -rf"

  echo "==> smoke test $APP_URL/up"
  if ! curl -fsS --max-time 15 "$APP_URL/up" >/dev/null; then
    echo "smoke test FAILED: rolling back" >&2
    cmd_rollback
    exit 1
  fi
  echo "deployed release $ts"
}

cmd_rollback() {
  [ -n "${DEPLOY_SSH:-}" ] || die "DEPLOY_SSH is not set"
  remote "set -euo pipefail
    cd ~ && ROOT=\"\$(cd '$DEPLOY_ROOT' && pwd)\"
    cur=\"\$(basename \"\$(readlink \"\$ROOT/current\")\")\"
    prev=\"\$(ls -1t \"\$ROOT/releases\" | grep -v \"^\$cur\$\" | head -n1)\"
    [ -n \"\$prev\" ] || { echo 'no previous release'; exit 1; }
    ln -sfn \"releases/\$prev\" \"\$ROOT/current.tmp\" && mv -Tf \"\$ROOT/current.tmp\" \"\$ROOT/current\"
    cd \"\$ROOT/current\" && '$REMOTE_PHP' artisan config:cache && '$REMOTE_PHP' artisan up
    echo \"rolled back to \$prev (migrations are additive, so the old code runs on the new schema; restore the predeploy dump only if a migration must be undone)\""
}

case "${1:-}" in
  build) cmd_build ;;
  release) shift; cmd_release "$@" ;;
  rollback) cmd_rollback ;;
  *) sed -n '2,20p' "$0"; exit 2 ;;
esac
