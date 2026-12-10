#!/usr/bin/env bash
# Install (or refresh) claude-cert-trainer on a Linux server with systemd. Run as uid 0 after bin/deploy copied the code
# (with the units, the Caddyfile and the cron rendered from deploy/site.env) to <APP_ROOT>/app and the binary to
# <APP_ROOT>/bin/frankenphp. APP_ROOT is the folder two levels above this script. Idempotent; prints each step.
# Starts nothing unless asked:
#
#   bash install.sh [--dry-run]               user, folders, ownership and modes, etc/, credentials, unit links,
#                                             cron (the full install)
#   bash install.sh --units [--dry-run]       binary check, etc/, unit links, cron and daemon-reload (bin/deploy
#                                             runs it after each sync)
#   bash install.sh --enable [--dry-run]      start claude-cert-trainer and the backup timer now and at every boot
#   bash install.sh --disable [--dry-run]     stop and disable them (ensure-running then leaves them off)
#   bash install.sh --status
#
# --dry-run prints every change it would make and makes none (the read-only checks still run).
#
# Layout under APP_ROOT:
#   bin/frankenphp   0:0 0755, sha256 checked against app/deploy/frankenphp.sha256sums (the asset of this CPU)
#   app/             0:0, the code (bin/deploy)
#   etc/             0:0, Caddyfile and php.d/app.ini (copied from app/deploy/)
#   credentials/     0:0 0700, files 0600: app_secret (the LoadCredential= source)
#   data/            claudecerttrainer 0700: db/, backups/, var/{cache,share,log}, home/, caddy/{data,config}
#   log/             0:0: the ensure-running log;  enabled: the on/off marker
# The units are symlinks into /etc/systemd/system, and /etc/cron.d/claude-cert-trainer starts them after boot (also when
# the data volume mounts after systemd loads its units). The cron runs as the name of uid 0 (getent passwd 0),
# and ownership is always written as 0:0: on some systems the name "root" is not uid 0. The script uses
# mkdir/cp/chmod/mv, not coreutils "install", which some systems replace.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
APP="$ROOT/app"
USER_NAME=claudecerttrainer
MAIN_UNIT=claude-cert-trainer.service
BACKUP_UNIT=claude-cert-trainer-backup.service
TIMER_UNIT=claude-cert-trainer-backup.timer
RUN_UNITS=("$MAIN_UNIT" "$TIMER_UNIT")
LINK_UNITS=("$MAIN_UNIT" "$BACKUP_UNIT" "$TIMER_UNIT")
CREDENTIALS=(app_secret)
SYSTEMD_DIR="${CLAUDE_CERT_TRAINER_SYSTEMD_DIR:-/etc/systemd/system}"
CRON="${CLAUDE_CERT_TRAINER_CRON:-/etc/cron.d/claude-cert-trainer}"
BINARY="$ROOT/bin/frankenphp"
BINARY_SUM_FILE="$APP/deploy/frankenphp.sha256sums"
CRON_TEMPLATE="$APP/deploy/claude-cert-trainer.cron"
CRON_PLACEHOLDER=@CRON_USER@
RENDERED=(Caddyfile "${LINK_UNITS[@]}")
ETC_DIR="$ROOT/etc"
CREDENTIALS_DIR="$ROOT/credentials"
DATA_DIR="$ROOT/data"
DATA_SUBDIRS=(db backups var var/cache var/share var/log home caddy caddy/data caddy/config)
STALE_CACHE="$DATA_DIR/var/cache/prod"
LOG_DIR="$ROOT/log"
MARKER="$ROOT/enabled"
SCRIPTS=(deploy/ensure-running deploy/install.sh deploy/render-site)
# The app user can write under data/, so root never acts on a path below data/: these steps run as that user.
AS_APP=(setpriv "--reuid=$USER_NAME" "--regid=$USER_NAME" --clear-groups)
SECRET_BYTES=32
MODE=--install
DRY_RUN=no

say() {
  printf '== %s\n' "$1"
}

die() {
  printf 'ERROR: %s\n' "$1" >&2
  exit 1
}

run() {
  # run COMMAND...: print the command; run it unless this is a dry run.
  printf '   %s\n' "$*"

  if [ "$DRY_RUN" = "no" ]; then
    "$@"
  fi
}

place() {
  # place SOURCE DEST MODE: copy next to DEST, set owner and mode, rename into place (only when it differs).
  if cmp -s "$1" "$2"; then
    say "$2 is up to date"
  fi

  if ! cmp -s "$1" "$2"; then
    say "copy $1 -> $2 (0:0, $3)"
    run cp "$1" "$2.tmp"
    run chown 0:0 "$2.tmp"
    run chmod "$3" "$2.tmp"
    run mv -f "$2.tmp" "$2"
  fi
}

parse_args() {
  local arg

  for arg in "$@"; do
    case "$arg" in
      --dry-run) DRY_RUN=yes ;;
      --install | --units | --enable | --disable | --status) MODE="$arg" ;;
      *) sed -n '2,15p' "$0"; exit 2 ;;
    esac
  done

  if [ "$DRY_RUN" = "yes" ]; then
    say "dry run: the commands below are printed, not run"
  fi
}

binary_asset() {
  # The FrankenPHP release asset for this CPU.
  case "$(uname -m)" in
    x86_64) echo frankenphp-linux-x86_64 ;;
    aarch64) echo frankenphp-linux-aarch64 ;;
    *) die "no FrankenPHP binary is pinned for $(uname -m)" ;;
  esac
}

check_rendered() {
  # The units, the Caddyfile and the cron must come from bin/deploy (deploy/render-site), not the raw templates.
  local name
  local left

  for name in "${RENDERED[@]}" claude-cert-trainer.cron; do
    if [ ! -f "$APP/deploy/$name" ]; then
      die "$APP/deploy/$name is missing: deploy with bin/deploy, which renders it from deploy/site.env"
    fi

    left="$(sed "s/$CRON_PLACEHOLDER//g" "$APP/deploy/$name" | grep -o -E '@[A-Z_]+@' | head -n 1 || true)"

    if [ -n "$left" ]; then
      die "$APP/deploy/$name still holds $left: deploy with bin/deploy, which renders it from deploy/site.env"
    fi
  done
}

check_host() {
  local uid
  local asset
  local expected
  local actual

  uid="$(id -u)"

  if [ "$uid" != "0" ] && [ "$DRY_RUN" = "no" ]; then
    die "run as uid 0"
  fi

  if [ ! -f "$APP/bin/console" ] || [ ! -f "$BINARY_SUM_FILE" ]; then
    die "$APP has no bin/console or deploy/frankenphp.sha256sums: run bin/deploy --apply on the PC first"
  fi

  check_rendered

  if ! command -v setpriv >/dev/null; then
    die "setpriv (util-linux) is missing: the data/ steps run as $USER_NAME through it"
  fi

  if [ ! -f "$BINARY" ]; then
    die "$BINARY is missing: run bin/deploy --apply on the PC first (it copies tools/frankenphp)"
  fi

  asset="$(binary_asset)"
  expected="$(awk -v asset="$asset" '$2 == asset { print $1 }' "$BINARY_SUM_FILE")"
  actual="$(sha256sum "$BINARY" | cut -d ' ' -f 1)"

  if [ -z "$expected" ] || [ "$expected" != "$actual" ]; then
    die "$BINARY has sha256 $actual, deploy/frankenphp.sha256sums says '$expected' for $asset: not installing"
  fi

  say "binary $BINARY: sha256 ok ($asset)"
}

install_user() {
  # A static system user with its own group (DynamicUser= is not resolved by the NSS of every system).
  if getent passwd "$USER_NAME" >/dev/null; then
    say "system user $USER_NAME exists ($(id "$USER_NAME"))"
  fi

  if ! getent passwd "$USER_NAME" >/dev/null; then
    say "create system user $USER_NAME"
    run useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$USER_NAME"
  fi
}

install_code() {
  local script

  say "code: $ROOT, app/, bin/ and log/ owned 0:0, dirs 0755, files 0644, binary and scripts 0755"
  run mkdir -p "$LOG_DIR" "$ROOT/bin"
  run chown 0:0 "$ROOT" "$LOG_DIR"
  run chmod 755 "$ROOT" "$LOG_DIR"
  run chown -R 0:0 "$APP" "$ROOT/bin"
  run find "$APP" "$ROOT/bin" -type d -exec chmod 755 {} +
  run find "$APP" "$ROOT/bin" -type f -exec chmod 644 {} +
  run chmod 755 "$BINARY"

  for script in "${SCRIPTS[@]}"; do
    run chmod 755 "$APP/$script"
  done
}

install_etc() {
  say "etc/: the Caddyfile and php.d/app.ini (0:0, 0644)"
  run mkdir -p "$ETC_DIR/php.d"
  run chown 0:0 "$ETC_DIR" "$ETC_DIR/php.d"
  run chmod 755 "$ETC_DIR" "$ETC_DIR/php.d"
  place "$APP/deploy/Caddyfile" "$ETC_DIR/Caddyfile" 644
  place "$APP/deploy/php.d/app.ini" "$ETC_DIR/php.d/app.ini" 644
}

install_data() {
  local subdir
  local paths=()

  for subdir in "${DATA_SUBDIRS[@]}"; do
    paths+=("$DATA_DIR/$subdir")
  done

  # data/ sits in the 0:0 folder $ROOT, so the app user cannot replace it; chown -R follows no link.
  if [ -L "$DATA_DIR" ]; then
    die "$DATA_DIR is a symlink: not touching it"
  fi

  say "data dir $DATA_DIR (owner $USER_NAME, 0700)"
  run mkdir -p "$DATA_DIR"
  run chown -R "$USER_NAME:$USER_NAME" "$DATA_DIR"
  run chmod 700 "$DATA_DIR"
  say "subdirs ${DATA_SUBDIRS[*]} as $USER_NAME (dirs 0700), so root follows no link the app put there"
  run "${AS_APP[@]}" mkdir -p "${paths[@]}"
  run "${AS_APP[@]}" chmod 700 "${paths[@]}"
}

install_credentials() {
  local name
  local secret="$CREDENTIALS_DIR/app_secret"

  say "credentials dir $CREDENTIALS_DIR (0:0, 0700; files 0600)"
  run mkdir -p "$CREDENTIALS_DIR"
  run chown 0:0 "$CREDENTIALS_DIR"
  run chmod 700 "$CREDENTIALS_DIR"

  if [ ! -s "$secret" ]; then
    say "generate $secret ($SECRET_BYTES random bytes as hex)"
    printf '   (umask 077; od -An -N%s -tx1 /dev/urandom | tr -d " \\n" > %s)\n' "$SECRET_BYTES" "$secret"

    if [ "$DRY_RUN" = "no" ]; then
      (umask 077; od -An -N"$SECRET_BYTES" -tx1 /dev/urandom | tr -d ' \n' > "$secret")
    fi
  fi

  for name in "${CREDENTIALS[@]}"; do
    run chown 0:0 "$CREDENTIALS_DIR/$name"
    run chmod 600 "$CREDENTIALS_DIR/$name"
  done
}

install_units() {
  local unit

  for unit in "${LINK_UNITS[@]}"; do
    if [ -e "$SYSTEMD_DIR/$unit" ] && [ ! -L "$SYSTEMD_DIR/$unit" ]; then
      die "$SYSTEMD_DIR/$unit exists and is not a symlink: not touching it"
    fi
  done

  for unit in "${LINK_UNITS[@]}"; do
    say "unit link $SYSTEMD_DIR/$unit -> $APP/deploy/$unit"
    run ln -sfn "$APP/deploy/$unit" "$SYSTEMD_DIR/$unit"
  done

  install_cron
  say "reload systemd"
  run systemctl daemon-reload

  for unit in "${LINK_UNITS[@]}"; do
    if [ "$DRY_RUN" = "no" ]; then
      systemd-analyze verify "$SYSTEMD_DIR/$unit" 2>&1 | grep -v '^$' || true
    fi
  done
}

install_cron() {
  # The cron runs as the name of uid 0, which install.sh reads on this server.
  local cron_user
  local rendered

  cron_user="$(getent passwd 0 | cut -d : -f 1)"

  if ! [[ $cron_user =~ ^[A-Za-z_][A-Za-z0-9_.-]*$ ]]; then
    die "getent passwd 0 gives the name '$cron_user': not writing $CRON"
  fi

  rendered="$(mktemp)"
  sed "s/$CRON_PLACEHOLDER/$cron_user/g" "$CRON_TEMPLATE" > "$rendered"
  say "cron $CRON runs as $cron_user (uid 0)"
  place "$rendered" "$CRON" 644
  rm -f "$rendered"
}

drop_stale_cache() {
  # A running unit rebuilds its cache at the next start; a stopped one would leave the backup timer with the
  # container of the previous deploy. The removal runs as the app user: the path is under data/.
  local active

  active="$(systemctl is-active "$MAIN_UNIT" 2>/dev/null || true)"

  if [ "$active" != "active" ] && [ -d "$STALE_CACHE" ]; then
    say "$MAIN_UNIT is $active: remove the old prod cache"
    run "${AS_APP[@]}" rm -rf "$STALE_CACHE"
  fi
}

do_install() {
  check_host
  install_user
  install_code
  install_etc
  install_data
  install_credentials
  install_units
  drop_stale_cache
  say "installed; nothing started (bash $0 --enable starts it)"
}

do_units() {
  check_host
  install_user
  install_code
  install_etc
  install_data
  install_units
  drop_stale_cache
}

do_enable() {
  if [ ! -s "$CREDENTIALS_DIR/app_secret" ]; then
    die "$CREDENTIALS_DIR/app_secret is missing or empty: run the install first"
  fi

  say "switch on: $MARKER, then ensure-running and enable --now ${RUN_UNITS[*]}"
  run touch "$MARKER"
  run "$APP/deploy/ensure-running"
  run systemctl enable --now "${RUN_UNITS[@]}"

  if [ "$DRY_RUN" = "no" ]; then
    sleep 3
    systemctl --no-pager --lines=15 status "${RUN_UNITS[@]}" || true
  fi
}

do_disable() {
  say "switch off: remove $MARKER, then disable --now ${RUN_UNITS[*]}"
  run rm -f "$MARKER"
  run systemctl disable --now "$TIMER_UNIT"
  run systemctl disable --now "$MAIN_UNIT"
}

do_status() {
  if [ -f "$MARKER" ]; then
    echo "switch: on ($MARKER)"
  fi

  if [ ! -f "$MARKER" ]; then
    echo "switch: off (no $MARKER)"
  fi

  systemctl --no-pager status "${RUN_UNITS[@]}" || true
  systemctl --no-pager list-timers "$TIMER_UNIT" || true
  ls -la "$CREDENTIALS_DIR" 2>/dev/null || echo "no $CREDENTIALS_DIR (run the install)"
  # shellcheck disable=SC2012 # the listing is only shown to the owner, never parsed
  ls -la "$DATA_DIR/backups" 2>/dev/null | tail -n 6 || true
  tail -n 5 "$LOG_DIR/ensure.log" 2>/dev/null || true
}

parse_args "$@"

case "$MODE" in
  --install) do_install ;;
  --units) do_units ;;
  --enable) do_enable ;;
  --disable) do_disable ;;
  --status) do_status ;;
esac
