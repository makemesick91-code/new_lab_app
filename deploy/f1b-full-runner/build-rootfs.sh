#!/usr/bin/env bash
# F1-B full-pass harness — build the synthetic host's root filesystem on the DISPOSABLE runner while it has network.
#
#   build-rootfs.sh <workspace> <warmed cache dir> <node 22 install dir> <composer phar>
#
# Produces /var/lib/machines/f1b: Ubuntu 24.04 (noble) with systemd, PHP 8.3 + php-fpm, nginx, PostgreSQL 16, git,
# acl, sudo, openssh-client (ssh-keygen), nftables, inotify-tools; Node 22 and Composer 2 copied from the runner;
# the build identity with the offline package caches; and a local bare origin whose base branch carries the
# OBJECTS of the tested commit plus five synthetic commits with exactly the tested tree. After this step the
# file system holds no resolver configuration: the container boots with no network at all.
set -euo pipefail
[ "${GITHUB_ACTIONS:-}" = true ] && [ "$(id -u)" = 0 ] || { echo "refusing: only as root on a disposable GitHub-hosted runner"; exit 2; }
WS="${1:?workspace}"
CACHE="${2:?cache dir}"
NODE_DIR="${3:?node install dir}"
COMPOSER_BIN="${4:?composer phar}"
TESTED="${F1B_TESTED_SHA:?}"
EARLIER="${F1B_EARLIER_SHA:?}"
ROOT=/var/lib/machines/f1b
MIRROR=http://azure.archive.ubuntu.com/ubuntu
g() { git -c safe.directory='*' "$@"; }

AUTHF="$(mktemp)"
g -C "$WS" show "${TESTED}:deploy/production-host.conf" > "$AUTHF"
av() { grep -E "^$1=" "$AUTHF" | tail -n 1 | cut -d= -f2- | sed 's/^"//; s/"$//'; }
PROD_HOST="$(av DMS_PRODUCTION_HOSTNAME)"
BASE="$(av DMS_PRODUCTION_DEPLOY_BRANCH)"
BUILD_USER="$(av DMS_PRODUCTION_BUILD_USER)"
BUILD_HOME="$(av DMS_PRODUCTION_BUILD_HOME)"

echo "== runner tools"
DEBIAN_FRONTEND=noninteractive apt-get -qq update
DEBIAN_FRONTEND=noninteractive apt-get -qq install -y debootstrap systemd-container >/dev/null
systemd-nspawn --version | head -n 1

echo "== debootstrap noble (minbase) into ${ROOT}"
rm -rf "$ROOT"
mkdir -p "$(dirname "$ROOT")"
debootstrap --variant=minbase --components=main,universe noble "$ROOT" "$MIRROR" > /tmp/f1b-debootstrap.log 2>&1 \
  || { tail -n 50 /tmp/f1b-debootstrap.log; exit 1; }
cat > "$ROOT/etc/apt/sources.list" <<EOF
deb ${MIRROR} noble main universe
deb ${MIRROR} noble-updates main universe
deb ${MIRROR} noble-security main universe
EOF
printf '#!/bin/sh\nexit 101\n' > "$ROOT/usr/sbin/policy-rc.d"
chmod 0755 "$ROOT/usr/sbin/policy-rc.d"

in_root() { systemd-nspawn -q --register=no --resolv-conf=copy-host -D "$ROOT" --pipe -- "$@"; }

echo "== packages (build time only; the booted container has no network)"
PKGS="systemd systemd-sysv dbus ca-certificates curl git sudo acl iproute2 nftables procps psmisc inotify-tools
 openssh-client openssh-server python3 unzip xz-utils tzdata util-linux bsdutils findutils coreutils
 php8.3-cli php8.3-fpm php8.3-common php8.3-pgsql php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip
 php8.3-bcmath php8.3-gd php8.3-intl php8.3-gmp php8.3-readline php8.3-opcache
 nginx postgresql-16 postgresql-client-16"
# shellcheck disable=SC2086
in_root bash -c "export DEBIAN_FRONTEND=noninteractive LANG=C.UTF-8 LC_ALL=C.UTF-8; apt-get -qq update && apt-get -qq -o Dpkg::Use-Pty=0 install -y --no-install-recommends $(echo $PKGS) >/var/log/f1b-apt.log 2>&1 || { tail -n 60 /var/log/f1b-apt.log; exit 1; }"
in_root bash -c 'php --version | head -n 1; nginx -v 2>&1; /usr/lib/postgresql/16/bin/postgres --version; git --version; ssh -V 2>&1'

echo "== no system sshd: the package's generated host keys are removed and its units masked (D-12: nothing may pair a"
echo "   private key with the host key file the guard reads; the emulated GitHub endpoint runs its own sshd, own key)"
rm -f "$ROOT"/etc/ssh/ssh_host_*
for u in ssh.service ssh.socket sshd.service; do ln -sfn /dev/null "$ROOT/etc/systemd/system/${u}"; done
ls -l "$ROOT/etc/ssh/" | sed 's/^/  /'

echo "== Node 22 and Composer 2 from the runner (root-owned copies)"
rm -rf "$ROOT/usr/local/lib/nodejs22"
cp -a "$NODE_DIR" "$ROOT/usr/local/lib/nodejs22"
chown -R root:root "$ROOT/usr/local/lib/nodejs22"
chmod -R go-w "$ROOT/usr/local/lib/nodejs22"
for b in node npm npx; do ln -sfn "../lib/nodejs22/bin/${b}" "$ROOT/usr/local/bin/${b}"; done
install -o root -g root -m 0755 "$COMPOSER_BIN" "$ROOT/usr/local/bin/composer"
in_root bash -c 'cd / && echo "node $(node --version) npm $(npm --version)"; COMPOSER_ALLOW_SUPERUSER=1 composer --version --no-plugins --no-ansi --no-interaction | head -n 1'

echo "== the build identity (${BUILD_USER}) and its offline caches"
in_root useradd --system --user-group --home-dir "$BUILD_HOME" --no-create-home --shell /usr/sbin/nologin "$BUILD_USER"
install -d -o root -g root -m 0755 "$ROOT$BUILD_HOME"
mkdir -p "$ROOT$BUILD_HOME/cache/composer-files" "$ROOT$BUILD_HOME/cache/npm" "$ROOT$BUILD_HOME/cache/composer" \
  "$ROOT$BUILD_HOME/cache/xdg" "$ROOT$BUILD_HOME/cache/config"
cp -a "$CACHE/composer-files/." "$ROOT$BUILD_HOME/cache/composer-files/"
cp -a "$CACHE/npm/." "$ROOT$BUILD_HOME/cache/npm/"
in_root chown -R "${BUILD_USER}:${BUILD_USER}" "$BUILD_HOME/cache"
chmod 0700 "$ROOT$BUILD_HOME/cache"
du -sh "$ROOT$BUILD_HOME/cache"/* || true

echo "== the local bare origin (objects of ${TESTED} and its history; five synthetic commits with its exact tree)"
O="$ROOT/srv/f1b/origin.git"
rm -rf "$ROOT/srv/f1b"
mkdir -p "$ROOT/srv/f1b"
g init -q --bare "$O"
g -C "$WS" push -q "$O" "${TESTED}:refs/heads/${BASE}"
g -C "$O" cat-file -e "${EARLIER}^{commit}"
g -C "$O" merge-base --is-ancestor "$EARLIER" "$TESTED"
TREE="$(g -C "$O" rev-parse "${TESTED}^{tree}")"
R0_REF="$EARLIER"; R1_REF="$TESTED"
MODE="${F1B_MODE:-evidence}"
if [ "$MODE" = selftest ]; then
  # MACHINERY SELF-TEST — NON-EVIDENCE. Copies of the authority (R0's and R1's deploy/production-host.conf) re-pinned
  # to a throwaway public key, so the origin, contract-2 and runner path can be exercised before the owner supplies
  # production's public host key (D-12). These commits' trees DIFFER from the code under test by that one line;
  # nothing this mode produces is F1B-3 evidence. Only the PUBLIC half is kept; the private half is deleted at once.
  KD="$(mktemp -d)"; ssh-keygen -q -t ed25519 -N '' -C f1b-selftest-nonevidence -f "$KD/k"; rm -f "$KD/k"
  SELF_FP="$(ssh-keygen -l -E sha256 -f "$KD/k.pub" | awk '{print $2}')"
  install -d -m 0755 "$ROOT/srv/f1b"
  repin() { # repin <commit> -> prints a tree: the commit's tree with the pinned fingerprint replaced
    local c="$1" blob idx
    idx="$(mktemp)"; rm -f "$idx"
    blob="$(g -C "$O" show "${c}:deploy/production-host.conf" | sed -E "s|^DMS_PRODUCTION_HOST_KEY_SHA256=.*$|DMS_PRODUCTION_HOST_KEY_SHA256=${SELF_FP}|" | g -C "$O" hash-object -w --stdin)"
    GIT_INDEX_FILE="$idx" g -C "$O" read-tree "$c"
    GIT_INDEX_FILE="$idx" g -C "$O" update-index --cacheinfo "100644,${blob},deploy/production-host.conf"
    GIT_INDEX_FILE="$idx" g -C "$O" write-tree
    rm -f "$idx"
  }
  export GIT_AUTHOR_NAME=f1b-selftest GIT_AUTHOR_EMAIL=f1b-selftest@example.invalid GIT_COMMITTER_NAME=f1b-selftest GIT_COMMITTER_EMAIL=f1b-selftest@example.invalid
  export GIT_AUTHOR_DATE=2026-11-29T23:00:00Z GIT_COMMITTER_DATE=2026-11-29T23:00:00Z
  R0_REF="$(g -C "$O" commit-tree "$(repin "$EARLIER")" -p "$EARLIER" -m "f1b SELF-TEST (NON-EVIDENCE): ${EARLIER} with a re-pinned authority copy")"
  R1_REF="$(g -C "$O" commit-tree "$(repin "$TESTED")" -p "$TESTED" -p "$R0_REF" -m "f1b SELF-TEST (NON-EVIDENCE): ${TESTED} with a re-pinned authority copy")"
  TREE="$(g -C "$O" rev-parse "${R1_REF}^{tree}")"
  install -o root -g root -m 0644 "$KD/k.pub" "$ROOT/srv/f1b/selftest-hostkey.pub"
  rm -rf "$KD"
  echo "SELF-TEST (NON-EVIDENCE): R0x ${R0_REF} R1x ${R1_REF} tree ${TREE}; re-pinned to ${SELF_FP}"
  g -C "$O" diff-tree -r --name-only "$TESTED" "$R1_REF"
fi
export GIT_AUTHOR_NAME=f1b-harness GIT_AUTHOR_EMAIL=f1b-harness@example.invalid
export GIT_COMMITTER_NAME=f1b-harness GIT_COMMITTER_EMAIL=f1b-harness@example.invalid
parent="$R1_REF"
declare -a SYN=()
for i in 1 2 3 4 5; do
  export GIT_AUTHOR_DATE="2026-11-30T0${i}:00:00Z" GIT_COMMITTER_DATE="2026-11-30T0${i}:00:00Z"
  c="$(g -C "$O" commit-tree "$TREE" -p "$parent" -m "f1b-harness synthetic release S${i}: exactly the tree of ${R1_REF} (no file changed)")"
  SYN+=("$c")
  parent="$c"
done
g -C "$O" update-ref "refs/heads/${BASE}" "${SYN[4]}"
GOTAG="$(g -C "$O" show "${TESTED}:.sprint/current.yml" | sed -n 's/^go_tag:[[:space:]]*//p' | tail -n 1 | tr -d '[:space:]')"
echo "tree ${TESTED}: $(g -C "$O" rev-parse "${TESTED}^{tree}")"
for i in 0 1 2 3 4; do echo "tree S$((i + 1)) ${SYN[$i]}: $(g -C "$O" rev-parse "${SYN[$i]}^{tree}")"; done
for c in "${SYN[@]}"; do
  g -C "$O" diff-tree --quiet "$R1_REF" "$c" || { echo "TREE MISMATCH ${c}"; exit 1; }
done
echo "TREE EQUALITY: S1, S2, S3, S4, S5 == ${R1_REF} (${TREE})"
cat > "$ROOT/srv/f1b/refs.env" <<EOF
F1B_BASE=${BASE}
F1B_MODE=${MODE}
F1B_R0=${R0_REF}
F1B_R1=${R1_REF}
F1B_REAL_R0=${EARLIER}
F1B_REAL_R1=${TESTED}
F1B_S1=${SYN[0]}
F1B_S2=${SYN[1]}
F1B_S3=${SYN[2]}
F1B_S4=${SYN[3]}
F1B_S5=${SYN[4]}
F1B_TREE=${TREE}
F1B_GOTAG=${GOTAG}
EOF
chown -R root:root "$ROOT/srv/f1b"
chmod -R go-w "$ROOT/srv/f1b"
cat "$ROOT/srv/f1b/refs.env"

echo "== finalise: hostname, hosts, NO resolver, quiet timers, services"
printf '%s\n' "$PROD_HOST" > "$ROOT/etc/hostname"
printf '127.0.0.1\tlocalhost\n127.0.1.1\t%s\n::1\tlocalhost ip6-localhost ip6-loopback\n' "$PROD_HOST" > "$ROOT/etc/hosts"
for t in apt-daily.timer apt-daily-upgrade.timer man-db.timer e2scrub_all.timer fstrim.timer dpkg-db-backup.timer motd-news.timer; do
  ln -sfn /dev/null "$ROOT/etc/systemd/system/${t}"
done
rm -f "$ROOT/usr/sbin/policy-rc.d"
in_root bash -c 'systemctl enable php8.3-fpm.service nginx.service postgresql.service >/dev/null 2>&1; systemctl is-enabled php8.3-fpm.service nginx.service postgresql.service'
in_root bash -c 'ls /etc/postgresql/16/ && pg_lsclusters'
# Last, after every in_root call (each one copies the runner's resolver file in): the booted host has none.
rm -f "$ROOT/etc/resolv.conf"
printf '# f1b harness: this synthetic host has NO resolver and NO route (systemd-nspawn --private-network)\n' > "$ROOT/etc/resolv.conf"
echo "resolver file of the synthetic host: $(cat "$ROOT/etc/resolv.conf")"
rm -f "$AUTHF"
echo "ROOTFS READY"
