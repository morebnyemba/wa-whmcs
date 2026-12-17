#!/usr/bin/env bash
# WhatsApp Gateway: central dashboard installer for a cPanel account (ARCHITECTURE.md §10, ADR-011).
# Developed by Slyker Tech Web Services (https://slykertech.net).
#
# Run it on the server, from the unpacked release package (cPanel > Terminal, or SSH):
#
#   bash install.sh                       first install (asks a few questions), or upgrade if already installed
#   bash install.sh --upgrade             install this package as a new release of an existing install
#   bash install.sh --rollback            switch back to the previous release
#   bash install.sh --check               only run the preflight checks
#
# Options (all optional; you are asked for anything missing unless --non-interactive):
#   --dir=PATH            app root, outside public_html (default: ~/wagw)
#   --url=URL             public https URL of the dashboard, e.g. https://wagw-central.credible.host
#   --php=PATH            PHP 8.3+ CLI binary (default: auto-detect cPanel EA-PHP, then `php`)
#   --db-host=HOST  --db-port=PORT  --db-name=NAME  --db-user=USER
#                         MySQL/MariaDB database created in cPanel > MySQL Databases.
#                         The password is asked for, or read from the WAGW_DB_PASSWORD environment variable.
#   --admin-email=EMAIL  --admin-name=NAME
#                         first super admin (its password is asked for; skipped with --non-interactive)
#   --alert-email=EMAIL   where operational alerts go (default: the admin email)
#   --install-cron        add the scheduler line to this account's crontab (otherwise it is printed)
#   --db-driver=sqlite    trial/test installs only; production uses MySQL (ADR-002)
#   --non-interactive     never prompt; fail if something required is missing
#   --yes                 assume "yes" to confirmations
#
# What it does: preflight checks, then $DIR/releases/<timestamp> + $DIR/shared/{.env,storage},
# database migrations, caches, an atomic switch of $DIR/current, the first admin, cron, and a smoke test.
# It never overwrites an existing shared/.env and never drops data. Re-running it upgrades.
# The subdomain's document root must point at $DIR/current/public (see INSTALL.md, step 3).
set -Eeuo pipefail
# The web server reads files as a different user from the account (cPanel): web files must be 0644/0755.
# Secrets stay private: shared/.env is chmod 600 and shared/ is 750.
umask 022

PKG="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_SRC="$PKG/central"
KEEP_RELEASES=3
MODE="auto"; DIR="${HOME}/wagw"; URL=""; PHP_BIN=""; DB_DRIVER="mysql"
DB_HOST="localhost"; DB_PORT="3306"; DB_NAME=""; DB_USER=""; ADMIN_EMAIL=""; ADMIN_NAME=""; ALERT_EMAIL=""
INSTALL_CRON=0; INTERACTIVE=1; ASSUME_YES=0

for arg in "$@"; do
  case "$arg" in
    --upgrade) MODE="upgrade" ;;
    --rollback) MODE="rollback" ;;
    --check) MODE="check" ;;
    --dir=*) DIR="${arg#*=}" ;;
    --url=*) URL="${arg#*=}" ;;
    --php=*) PHP_BIN="${arg#*=}" ;;
    --db-driver=*) DB_DRIVER="${arg#*=}" ;;
    --db-host=*) DB_HOST="${arg#*=}" ;;
    --db-port=*) DB_PORT="${arg#*=}" ;;
    --db-name=*) DB_NAME="${arg#*=}" ;;
    --db-user=*) DB_USER="${arg#*=}" ;;
    --admin-email=*) ADMIN_EMAIL="${arg#*=}" ;;
    --admin-name=*) ADMIN_NAME="${arg#*=}" ;;
    --alert-email=*) ALERT_EMAIL="${arg#*=}" ;;
    --install-cron) INSTALL_CRON=1 ;;
    --non-interactive) INTERACTIVE=0 ;;
    --yes|-y) ASSUME_YES=1 ;;
    -h|--help) sed -n '2,32p' "$0"; exit 0 ;;
    *) echo "install: unknown option $arg (see --help)" >&2; exit 2 ;;
  esac
done

# ---- output helpers -------------------------------------------------------------------------------------------
if [ -t 1 ]; then B=$'\e[1m'; G=$'\e[32m'; Y=$'\e[33m'; R=$'\e[31m'; C=$'\e[36m'; N=$'\e[0m'; else B=; G=; Y=; R=; C=; N=; fi
step() { printf '\n%s==> %s%s\n' "$B$C" "$*" "$N"; }
ok()   { printf '  %s✓%s %s\n' "$G" "$N" "$*"; }
warn() { printf '  %s!%s %s\n' "$Y" "$N" "$*"; }
die()  { printf '\n%sinstall: %s%s\n' "$R" "$*" "$N" >&2; exit 1; }

ask() { # ask VAR "Question" [default] [secret]
  local __var="$1" __q="$2" __def="${3:-}" __secret="${4:-}" __ans=""
  if [ -n "${!__var:-}" ]; then return 0; fi
  if [ "$INTERACTIVE" -eq 0 ]; then
    [ -n "$__def" ] && { printf -v "$__var" '%s' "$__def"; return 0; }
    die "$__q is required (pass it as an option; see --help)"
  fi
  while [ -z "$__ans" ]; do
    if [ -n "$__secret" ]; then read -r -s -p "  $__q: " __ans; echo; else read -r -p "  $__q${__def:+ [$__def]}: " __ans; fi
    __ans="${__ans:-$__def}"
  done
  printf -v "$__var" '%s' "$__ans"
}

confirm() { # confirm "Question" -> 0 for yes
  [ "$ASSUME_YES" -eq 1 ] && return 0
  [ "$INTERACTIVE" -eq 0 ] && return 1
  local a; read -r -p "  $1 [y/N]: " a; [[ "$a" =~ ^[Yy] ]]
}

# ---- PHP detection and preflight ------------------------------------------------------------------------------
find_php() {
  local c
  for c in "$PHP_BIN" /opt/cpanel/ea-php84/root/usr/bin/php /opt/cpanel/ea-php83/root/usr/bin/php \
           /usr/local/bin/ea-php84 /usr/local/bin/ea-php83 /usr/local/bin/php /usr/bin/php php; do
    [ -n "$c" ] || continue
    command -v "$c" >/dev/null 2>&1 || [ -x "$c" ] || continue
    if "$c" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' 2>/dev/null; then PHP_BIN="$c"; return 0; fi
  done
  return 1
}

preflight() {
  step "Preflight checks"
  find_php || die "no PHP 8.3+ CLI found. In cPanel > MultiPHP Manager pick PHP 8.3 or 8.4, then re-run with --php=/opt/cpanel/ea-php83/root/usr/bin/php"
  ok "PHP $("$PHP_BIN" -r 'echo PHP_VERSION;') at $PHP_BIN"

  local missing
  missing="$("$PHP_BIN" -r '
    $need = ["ctype","curl","dom","fileinfo","filter","hash","mbstring","openssl","pdo","session","tokenizer","xml"];
    $need[] = getenv("WAGW_DB_DRIVER") === "sqlite" ? "pdo_sqlite" : "pdo_mysql";
    $m = array_values(array_filter($need, fn ($e) => ! extension_loaded($e)));
    if (! defined("PASSWORD_ARGON2ID")) { $m[] = "argon2 (password_hash PASSWORD_ARGON2ID; enable sodium)"; }
    echo implode(", ", $m);' 2>/dev/null)" || true
  [ -z "$missing" ] || die "missing PHP extensions: $missing. Enable them in cPanel > Select PHP Version (or MultiPHP INI / ask your host)."
  ok "PHP extensions present"

  [ -d "$APP_SRC/vendor" ] || die "$APP_SRC/vendor is missing: this is not a release package (build one with deploy/package.sh)"
  ok "release package: $(cat "$PKG/VERSION" 2>/dev/null || echo unknown)"

  case "$DIR" in "$HOME"/public_html*|*/public_html/*) die "--dir must be outside public_html (only the public/ folder may be web-served)";; esac
  command -v crontab >/dev/null 2>&1 && ok "crontab available" || warn "crontab command not available: add the cron line in cPanel > Cron Jobs"
  command -v mysqldump >/dev/null 2>&1 || warn "mysqldump not found: database backups (wagw:backup) will not work until it is available"
  if [ -f "$PKG/hostcheck.php" ]; then
    if "$PHP_BIN" "$PKG/hostcheck.php" --cli >"$PKG/hostcheck-report.txt" 2>&1; then
      ok "host check passed (full report: hostcheck-report.txt)"
    else
      warn "host check reported problems; read hostcheck-report.txt before going live"
    fi
  fi
}

# ---- helpers on the server side -------------------------------------------------------------------------------
artisan() { (cd "$1" && "$PHP_BIN" artisan "${@:2}"); }

link_shared() { # link_shared <release dir>
  local rel="$1"
  ln -sfn "$DIR/shared/.env" "$rel/.env"
  rm -rf "$rel/storage"
  ln -sfn "$DIR/shared/storage" "$rel/storage"
  mkdir -p "$rel/bootstrap/cache"
  rm -f "$rel"/bootstrap/cache/*.php
}

make_shared_storage() {
  mkdir -p "$DIR/shared/storage/app/media" "$DIR/shared/storage/backups" "$DIR/shared/storage/logs" \
           "$DIR/shared/storage/framework/cache/data" "$DIR/shared/storage/framework/sessions" "$DIR/shared/storage/framework/views"
  [ "$DB_DRIVER" != "sqlite" ] || touch "$DIR/shared/database.sqlite"
  chmod 750 "$DIR/shared"
}

new_release() {
  local ts; ts="$(date -u +%Y%m%d%H%M%S)"
  local rel="$DIR/releases/$ts"
  mkdir -p "$rel"
  cp -R "$APP_SRC/." "$rel/"
  chmod -R u+rwX,go+rX,go-w "$rel"
  chmod 755 "$DIR" "$DIR/releases"
  echo "$rel"
}

switch_current() { # atomic switch of $DIR/current to the release
  ln -sfn "releases/$(basename "$1")" "$DIR/current.tmp"
  mv -Tf "$DIR/current.tmp" "$DIR/current"
}

prune_releases() {
  local old
  old="$(ls -1dt "$DIR"/releases/* 2>/dev/null | tail -n +$((KEEP_RELEASES + 1)))" || true
  [ -z "$old" ] || { echo "$old" | xargs rm -rf; ok "removed old releases (keeping $KEEP_RELEASES)"; }
}

caches() { artisan "$1" config:cache >/dev/null; artisan "$1" route:cache >/dev/null; artisan "$1" view:cache >/dev/null; }

random_hex() { "$PHP_BIN" -r "echo bin2hex(random_bytes($1));"; }

write_env() { # writes shared/.env from .env.example with the collected values; never overwrites
  local env="$DIR/shared/.env"
  [ ! -e "$env" ] || die "$env already exists (use --upgrade)"
  local app_key; app_key="$(cd "$APP_SRC" && "$PHP_BIN" -r 'echo "base64:".base64_encode(random_bytes(32));')"
  local host; host="$(printf '%s' "$URL" | sed -E 's#^https?://##; s#/.*$##')"
  E_APP_KEY="$app_key" E_APP_URL="$URL" E_DB_CONNECTION="$DB_DRIVER" E_DB_HOST="$DB_HOST" E_DB_PORT="$DB_PORT" \
  E_DB_DATABASE="$([ "$DB_DRIVER" = sqlite ] && echo "$DIR/shared/database.sqlite" || echo "$DB_NAME")" \
  E_DB_USERNAME="$DB_USER" E_DB_PASSWORD="${WAGW_DB_PASSWORD:-}" \
  E_MAIL_FROM_ADDRESS="no-reply@$host" E_WAGW_ALERT_EMAIL="$ALERT_EMAIL" \
  E_WAGW_META_VERIFY_TOKEN="$(random_hex 24)" E_WAGW_BACKUP_PASSPHRASE="$(random_hex 32)" \
  "$PHP_BIN" "$PKG/envwrite.php" "$APP_SRC/.env.example" "$env"
  chmod 600 "$env"
  ok "wrote $env (permissions 600; APP_KEY, webhook verify token and backup passphrase generated)"
}

test_db() {
  [ "$DB_DRIVER" != "sqlite" ] || { ok "SQLite database at $DIR/shared/database.sqlite (trial install)"; return 0; }
  WAGW_DB_PASSWORD="${WAGW_DB_PASSWORD:-}" "$PHP_BIN" -r '
    try {
        $pdo = new PDO(sprintf("mysql:host=%s;port=%s;dbname=%s", $argv[1], $argv[2], $argv[3]), $argv[4], (string) getenv("WAGW_DB_PASSWORD"),
            [PDO::ATTR_TIMEOUT => 5, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $v = $pdo->query("SELECT VERSION()")->fetchColumn();
        fwrite(STDOUT, $v);
    } catch (Throwable $e) { fwrite(STDERR, $e->getMessage()); exit(1); }' "$DB_HOST" "$DB_PORT" "$DB_NAME" "$DB_USER" >"$PKG/.dbcheck" 2>&1 \
    || die "cannot connect to the database: $(cat "$PKG/.dbcheck"). Check cPanel > MySQL Databases: the user must be added to the database with ALL PRIVILEGES."
  ok "database connection OK (server $(cat "$PKG/.dbcheck"))"
  rm -f "$PKG/.dbcheck"
}

cron_line() { printf '* * * * * cd %s/current && %s artisan schedule:run >/dev/null 2>&1' "$DIR" "$PHP_BIN"; }

setup_cron() {
  step "Scheduler (cron)"
  local line; line="$(cron_line)"
  if [ "$INSTALL_CRON" -eq 1 ] && command -v crontab >/dev/null 2>&1; then
    if crontab -l 2>/dev/null | grep -Fq "$DIR/current && " ; then
      ok "cron line already present"
    else
      { crontab -l 2>/dev/null || true; echo "# wagw central scheduler (WhatsApp Gateway)"; echo "$line"; } | crontab -
      ok "added to crontab: $line"
    fi
  else
    warn "add this line in cPanel > Cron Jobs (Common settings: once per minute):"
    printf '\n      %s\n\n' "$line"
  fi
}

smoke_test() {
  [ -n "$URL" ] || return 0
  if command -v curl >/dev/null 2>&1 && curl -fsS --max-time 15 "$URL/up" >/dev/null 2>&1; then
    ok "$URL/up answers"
  else
    warn "$URL/up does not answer yet: point the subdomain's document root at $DIR/current/public and enable AutoSSL (INSTALL.md step 3)"
  fi
}

# ---- modes ----------------------------------------------------------------------------------------------------
do_install() {
  step "Configuration"
  ask URL "Dashboard URL (https://...)" ""
  [[ "$URL" =~ ^https?://[^/]+$ ]] || die "--url must be like https://wagw-central.credible.host (no path, no trailing slash)"
  [[ "$URL" =~ ^https:// ]] || warn "the URL is not https; sessions use secure cookies, so sign-in needs https in production"
  if [ "$DB_DRIVER" = "mysql" ]; then
    ask DB_NAME "MySQL database name (cPanel prefixes it, e.g. cpuser_wagw)" ""
    ask DB_USER "MySQL user" ""
    ask WAGW_DB_PASSWORD "MySQL password" "" secret
    export WAGW_DB_PASSWORD
  fi
  ask ADMIN_EMAIL "First super admin email" ""
  ALERT_EMAIL="${ALERT_EMAIL:-$ADMIN_EMAIL}"

  printf '\n  Install to:   %s\n  URL:          %s\n  Database:     %s\n  Admin:        %s\n' \
    "$DIR" "$URL" "$([ "$DB_DRIVER" = sqlite ] && echo "SQLite (trial)" || echo "$DB_USER@$DB_HOST/$DB_NAME")" "$ADMIN_EMAIL"
  confirm "Continue?" || { [ "$INTERACTIVE" -eq 0 ] && [ "$ASSUME_YES" -eq 0 ] && die "add --yes to run non-interactively"; die "cancelled"; }

  step "Database"
  test_db

  step "Files"
  mkdir -p "$DIR/releases" "$DIR/shared"
  make_shared_storage
  write_env
  local rel; rel="$(new_release)"
  link_shared "$rel"
  ok "release $(basename "$rel") copied to $rel"

  step "Database schema"
  artisan "$rel" migrate --force --no-interaction
  caches "$rel"
  switch_current "$rel"
  ok "$DIR/current -> releases/$(basename "$rel")"

  step "First super admin"
  if [ "$INTERACTIVE" -eq 1 ]; then
    artisan "$DIR/current" wagw:admin:create "$ADMIN_EMAIL" --role=super_admin ${ADMIN_NAME:+--name="$ADMIN_NAME"}
  else
    warn "skipped (non-interactive). Create it with:  cd $DIR/current && $PHP_BIN artisan wagw:admin:create $ADMIN_EMAIL"
  fi

  setup_cron
  step "Checks"
  artisan "$DIR/current" wagw:doctor || warn "wagw:doctor reported items to fix (Meta credentials are expected to be missing until you add them)"
  smoke_test
  summary_install
}

do_upgrade() {
  [ -f "$DIR/shared/.env" ] || die "no install found at $DIR (shared/.env missing). Run without --upgrade for a first install."
  step "Upgrade $DIR to $(cat "$PKG/VERSION" 2>/dev/null || echo 'this package')"
  make_shared_storage
  local rel; rel="$(new_release)"
  link_shared "$rel"
  ok "release $(basename "$rel") copied"
  if [ -L "$DIR/current" ]; then
    artisan "$DIR/current" wagw:backup >/dev/null 2>&1 && ok "pre-upgrade backup written to $DIR/shared/storage/backups" \
      || warn "pre-upgrade backup failed (is mysqldump available?); continuing"
    artisan "$DIR/current" down --retry=15 >/dev/null 2>&1 || true
    # If anything below fails, take the old release out of maintenance mode again before exiting.
    trap 'printf "\n%s! upgrade failed: bringing the previous release back up%s\n" "$Y" "$N" >&2; artisan "$DIR/current" up >/dev/null 2>&1 || true' ERR
  fi
  artisan "$rel" migrate --force --no-interaction
  caches "$rel"
  switch_current "$rel"
  trap - ERR
  artisan "$DIR/current" up >/dev/null
  ok "$DIR/current -> releases/$(basename "$rel")"
  prune_releases
  URL="$(grep -E '^APP_URL=' "$DIR/shared/.env" | head -1 | cut -d= -f2- | tr -d "'\"" | sed 's/[[:space:]].*//')"
  smoke_test
  printf '\n%sUpgrade complete.%s Roll back with: bash install.sh --rollback --dir=%s\n' "$G$B" "$N" "$DIR"
}

do_rollback() {
  [ -L "$DIR/current" ] || die "no current release at $DIR"
  local cur prev
  cur="$(basename "$(readlink "$DIR/current")")"
  prev="$(ls -1t "$DIR/releases" | grep -vx "$cur" | head -n1)" || true
  [ -n "$prev" ] || die "no previous release to roll back to"
  switch_current "$DIR/releases/$prev"
  artisan "$DIR/current" config:cache >/dev/null && artisan "$DIR/current" up >/dev/null
  ok "rolled back from $cur to $prev"
  warn "migrations are additive, so the previous code runs on the current schema; restore the pre-upgrade backup only if a migration must be undone (docs/runbooks/restore-drill.md)"
}

summary_install() {
  cat <<EOF

${G}${B}Central dashboard installed.${N}

  App root:        $DIR   (current release: $DIR/current)
  Settings file:   $DIR/shared/.env   (chmod 600, never in public_html)
  Logs:            $DIR/shared/storage/logs

${B}Next steps${N} (details in INSTALL.md):
  1. cPanel > Domains: set the document root of $(printf '%s' "$URL" | sed -E 's#^https?://##') to  $DIR/current/public
     and run AutoSSL (cPanel > SSL/TLS Status). Then open $URL/login and sign in.
  2. Add your Meta WhatsApp Cloud API values to $DIR/shared/.env:
       WAGW_META_ACCESS_TOKEN, WAGW_META_APP_SECRET, WAGW_META_WABA_ID
     then run:  cd $DIR/current && $PHP_BIN artisan config:cache
     In the Meta app, set the webhook URL to $URL/webhooks/meta
     and the verify token to the WAGW_META_VERIFY_TOKEN value in .env.
  3. In the dashboard: Settings > Installations > Add installation (one per WHMCS site).
     Copy the installation ID and signing secret shown once.
  4. Configure each WHMCS site: see WHMCS_SETUP.md (upload the addon, activate, paste the values, add its cron).
  5. Sync templates (Settings > Templates) and enable rules (Settings > Rules).

Upgrade later by unpacking a newer package and running:  bash install.sh --upgrade --dir=$DIR

Developed by Slyker Tech Web Services - https://slykertech.net
EOF
}

# ---- main -----------------------------------------------------------------------------------------------------
# An existing install decides the database driver (so upgrades check the right PDO extension).
if [ -f "$DIR/shared/.env" ]; then
  DB_DRIVER="$(grep -E '^DB_CONNECTION=' "$DIR/shared/.env" | head -1 | cut -d= -f2 | tr -d "'\"" | sed 's/[[:space:]].*//')"
  DB_DRIVER="${DB_DRIVER:-mysql}"
fi
export WAGW_DB_DRIVER="$DB_DRIVER"
printf '%sWhatsApp Gateway - central dashboard installer%s\n' "$B" "$N"
case "$MODE" in
  check) preflight; echo; ok "preflight finished" ;;
  rollback) find_php || die "no PHP 8.3+ CLI found (use --php=)"; do_rollback ;;
  upgrade) preflight; do_upgrade ;;
  auto)
    preflight
    if [ -f "$DIR/shared/.env" ]; then
      echo; warn "existing install found at $DIR"
      confirm "Upgrade it to this package?" || die "nothing changed (pass --upgrade to skip this question)"
      do_upgrade
    else
      do_install
    fi ;;
esac
