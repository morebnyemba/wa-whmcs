#!/usr/bin/env bash
# WhatsApp Gateway: one-command bootstrapper for the central dashboard (cPanel Terminal or SSH).
# Developed by Slyker Tech Web Services (https://slykertech.net).
#
# It downloads a release package, checks its SHA-256 against the release's SHA256SUMS, unpacks it
# outside public_html and runs install.sh. Every option it does not know is passed on to install.sh,
# so the same command installs the first time and upgrades after that.
#
#   curl -fsSL https://raw.githubusercontent.com/morebnyemba/wa-whmcs/main/deploy/bootstrap.sh | bash
#                                     latest release, asks the install questions
#   curl -fsSL …/bootstrap.sh | bash -s -- --upgrade      install the latest release as an upgrade
#   bash bootstrap.sh --version=0.1.0 --url=https://wagw-central.credible.host
#
# Where the package comes from (one of):
#   (default)             GitHub Releases of --repo (default morebnyemba/wa-whmcs), --version=latest|X.Y.Z
#   --package=PATH|URL    a wagw-central-X.Y.Z.tar.gz you host yourself; a URL needs --sha256=HEX,
#                         a local file is checked against a SHA256SUMS beside it, or --sha256=HEX
#
# The repository is public, so no token is needed. If it is made private, export a GitHub token that can
# read the repository's contents first, e.g.
#   read -rs GITHUB_TOKEN && export GITHUB_TOKEN
# (never put the token on the command line, where it lands in shell history and the process list).
# Without the variable you are asked for it when a terminal is attached.
#
# Bootstrapper options:
#   --repo=OWNER/NAME  --version=latest|X.Y.Z  --package=PATH|URL  --sha256=HEX
#   --workdir=PATH        where packages are unpacked (default: ~/wagw-installer)
#   --php=PATH            PHP 8.3+ CLI (also passed to install.sh)
#   --download-only       stop after downloading, checking and unpacking
#   -h, --help
set -Eeuo pipefail
umask 022   # unpacked web files must stay readable by the web server; install.sh keeps secrets at 600

main() {
  local REPO="${WAGW_REPO:-morebnyemba/wa-whmcs}" VERSION="latest" PACKAGE="" SHA="" WORKDIR="${HOME}/wagw-installer"
  local PHP_BIN="" DOWNLOAD_ONLY=0 TOKEN="${GITHUB_TOKEN:-${WAGW_GITHUB_TOKEN:-}}"
  local -a PASS=()

  while [ $# -gt 0 ]; do
    case "$1" in
      --repo=*) REPO="${1#*=}" ;;
      --version=*) VERSION="${1#*=}"; VERSION="${VERSION#v}" ;;
      --package=*) PACKAGE="${1#*=}" ;;
      --sha256=*) SHA="$(printf '%s' "${1#*=}" | tr 'A-F' 'a-f')" ;;
      --workdir=*) WORKDIR="${1#*=}" ;;
      --php=*) PHP_BIN="${1#*=}"; PASS+=("$1") ;;
      --download-only) DOWNLOAD_ONLY=1 ;;
      --token=*) die "do not pass the token on the command line; export GITHUB_TOKEN instead" ;;
      -h|--help) sed -n '2,31p' "${BASH_SOURCE[0]:-$0}" 2>/dev/null || echo "see deploy/bootstrap.sh in the repository"; exit 0 ;;
      --) shift; PASS+=("$@"); break ;;
      *) PASS+=("$1") ;;
    esac
    shift
  done

  command -v curl >/dev/null 2>&1 || die "curl is required"
  command -v tar >/dev/null 2>&1 || die "tar is required"
  find_php "$PHP_BIN" || die "no PHP 8.3+ CLI found. In cPanel > MultiPHP Manager pick PHP 8.3 or 8.4, or pass --php=/opt/cpanel/ea-php83/root/usr/bin/php"
  case "$WORKDIR" in */public_html|*/public_html/*) die "--workdir must be outside public_html" ;; esac
  mkdir -p "$WORKDIR/downloads"

  local TARBALL=""
  if [ -n "$PACKAGE" ]; then
    TARBALL="$(fetch_package "$PACKAGE" "$SHA" "$WORKDIR/downloads")"
  else
    TARBALL="$(fetch_release "$REPO" "$VERSION" "$WORKDIR/downloads")"
  fi

  local NAME DEST
  NAME="$(basename "$TARBALL" .tar.gz)"
  [[ "$NAME" =~ ^wagw-central-[0-9A-Za-z._-]+$ ]] || die "unexpected package name: $NAME"
  DEST="$WORKDIR/$NAME"
  rm -rf "$DEST.tmp" && mkdir -p "$DEST.tmp"
  tar -xzf "$TARBALL" --no-same-owner -C "$DEST.tmp"
  [ -f "$DEST.tmp/$NAME/install.sh" ] || die "package has no $NAME/install.sh"
  rm -rf "$DEST" && mv "$DEST.tmp/$NAME" "$DEST" && rm -rf "$DEST.tmp"
  say "unpacked to $DEST"

  if [ "$DOWNLOAD_ONLY" = 1 ]; then
    say "download only: run  bash $DEST/install.sh  when ready"
    return 0
  fi

  say "running install.sh ${PASS[*]:-}"
  cd "$DEST"
  # When piped through `curl | bash`, stdin is the script itself: give the installer the terminal.
  if [ ! -t 0 ] && { : </dev/tty; } 2>/dev/null; then
    exec bash ./install.sh "${PASS[@]}" </dev/tty
  fi
  exec bash ./install.sh "${PASS[@]}"
}

say()  { printf '\033[1;34m==>\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31merror:\033[0m %s\n' "$*" >&2; exit 1; }

find_php() {
  local c
  for c in "$1" /opt/cpanel/ea-php84/root/usr/bin/php /opt/cpanel/ea-php83/root/usr/bin/php \
           /usr/local/bin/ea-php84 /usr/local/bin/ea-php83 /usr/local/bin/php /usr/bin/php php; do
    [ -n "$c" ] || continue
    command -v "$c" >/dev/null 2>&1 || [ -x "$c" ] || continue
    if "$c" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' 2>/dev/null; then PHP="$c"; return 0; fi
  done
  return 1
}

sha256_of() { "$PHP" -r 'echo hash_file("sha256", $argv[1]);' "$1"; }

# curl with explicit timeouts (AGENT_RULES: every outbound call has connect and total timeouts).
# No -L here: callers decide whether to follow redirects (see gh_asset).
http() { curl -fsS --proto '=https' --connect-timeout 15 --max-time 900 --retry 3 --retry-delay 2 "$@"; }

gh_get() {
  # $1 = URL, rest = extra curl args. The token goes in through `-K -` (stdin), never in argv,
  # and works on old cPanel curl (7.29) that has no `-H @file`.
  local url="$1"; shift
  if [ -n "$TOKEN" ]; then
    printf 'header = "Authorization: Bearer %s"\n' "$TOKEN" | http -K - -H 'X-GitHub-Api-Version: 2022-11-28' "$@" "$url"
  else
    http -H 'X-GitHub-Api-Version: 2022-11-28' "$@" "$url"
  fi
}

gh_asset() {
  # GitHub answers an asset download with a redirect to its storage host. Resolve it with the token,
  # then fetch the signed URL without it: curl before 7.58 would forward Authorization across hosts.
  local url="$1" out="$2" loc
  loc="$(gh_get "$url" -H 'Accept: application/octet-stream' -o /dev/null -w '%{redirect_url}')" || die "cannot download $url"
  if [ -n "$loc" ]; then
    case "$loc" in https://*) ;; *) die "unexpected redirect for $url" ;; esac
    http -o "$out" "$loc"
  else
    gh_get "$url" -H 'Accept: application/octet-stream' -o "$out"
  fi
}

fetch_release() {
  local repo="$1" version="$2" dir="$3" api json
  [[ "$repo" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] || die "--repo must look like owner/name"
  if [ "$version" = "latest" ]; then api="https://api.github.com/repos/$repo/releases/latest"
  else api="https://api.github.com/repos/$repo/releases/tags/v$version"; fi

  say "looking up release ${version} of $repo"
  if ! json="$(gh_get "$api" -L -H 'Accept: application/vnd.github+json' 2>/dev/null)"; then
    if [ -z "$TOKEN" ] && { : </dev/tty; } 2>/dev/null; then
      say "release not visible without a token (private repository?)"
      printf '  GitHub token (input hidden): ' >/dev/tty
      IFS= read -r -s TOKEN </dev/tty; echo >/dev/tty
      json="$(gh_get "$api" -L -H 'Accept: application/vnd.github+json')" || die "cannot read $api with that token"
    else
      die "cannot read $api (no such release, or a private repository: export GITHUB_TOKEN)"
    fi
  fi

  # Prints "<asset id> <asset name>" for the central package and SHA256SUMS.
  local assets
  assets="$(printf '%s' "$json" | "$PHP" -r '
    $r = json_decode(stream_get_contents(STDIN), true);
    if (!is_array($r) || !isset($r["assets"])) { fwrite(STDERR, "bad release JSON\n"); exit(1); }
    foreach ($r["assets"] as $a) {
      if (preg_match("/^(wagw-central-[0-9A-Za-z._-]+\\.tar\\.gz|SHA256SUMS)$/", $a["name"])) echo $a["id"], " ", $a["name"], "\n";
    }')" || die "could not read the release's assets"

  local pkg_id="" pkg_name="" sums_id=""
  while read -r id name; do
    case "$name" in SHA256SUMS) sums_id="$id" ;; *) pkg_id="$id"; pkg_name="$name" ;; esac
  done <<<"$assets"
  [ -n "$pkg_id" ] || die "release has no wagw-central-*.tar.gz asset"
  [ -n "$sums_id" ] || die "release has no SHA256SUMS asset; refusing to install an unchecked package"

  say "downloading $pkg_name"
  gh_asset "https://api.github.com/repos/$repo/releases/assets/$sums_id" "$dir/SHA256SUMS"
  gh_asset "https://api.github.com/repos/$repo/releases/assets/$pkg_id" "$dir/$pkg_name"
  verify "$dir/$pkg_name" "$(expected_from_sums "$dir/SHA256SUMS" "$pkg_name")" downloaded
  printf '%s\n' "$dir/$pkg_name"
}

fetch_package() {
  local src="$1" sha="$2" dir="$3" file
  case "$src" in
    https://*)
      [ -n "$sha" ] || die "--package=URL needs --sha256=HEX (from the release's SHA256SUMS)"
      file="$dir/$(basename "${src%%\?*}")"
      say "downloading $src"
      http -L -o "$file" "$src"
      ;;
    http://*) die "--package URL must use https" ;;
    *)
      [ -f "$src" ] || die "no such file: $src"
      file="$src"
      if [ -z "$sha" ] && [ -f "$(dirname "$src")/SHA256SUMS" ]; then
        sha="$(expected_from_sums "$(dirname "$src")/SHA256SUMS" "$(basename "$src")")"
      fi
      [ -n "$sha" ] || die "no checksum for $src: put SHA256SUMS beside it or pass --sha256=HEX"
      ;;
  esac
  case "$src" in https://*) verify "$file" "$sha" downloaded ;; *) verify "$file" "$sha" ;; esac
  printf '%s\n' "$file"
}

expected_from_sums() {
  local line
  line="$(grep -E "[[:space:]]\*?$(printf '%s' "$2" | sed 's/[.]/\\./g')\$" "$1" | head -n1 || true)"
  [ -n "$line" ] || die "SHA256SUMS has no entry for $2"
  printf '%s' "${line%% *}" | tr 'A-F' 'a-f'
}

verify() {
  local got
  got="$(sha256_of "$1")"
  [[ "$2" =~ ^[0-9a-f]{64}$ ]] || die "checksum for $(basename "$1") is not a SHA-256"
  if [ "$got" != "$2" ]; then
    [ "${3:-}" = downloaded ] && rm -f "$1"
    die "checksum mismatch for $(basename "$1"): expected $2, got $got"
  fi
  say "checksum OK ($(basename "$1"))"
}

PHP=""
main "$@"
