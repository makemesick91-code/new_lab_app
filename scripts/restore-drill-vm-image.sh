#!/usr/bin/env bash
#
# R6-B6 isolated restore drill — builds the disposable drill VM image (owner directive D1). OWNER-RUN, on the isolated
# drill host only, never on the production host. Needs qemu-img and virt-customize (libguestfs-tools); the package
# installation inside the image is the only step that uses a network, and it happens here, never at drill time.
#
# Usage: restore-drill-vm-image.sh <ubuntu-24.04 cloud image> <its sha256 from Ubuntu's signed SHA256SUMS> <output.qcow2> [extension allowlist, comma-separated, default none]
# Prints the output image's sha256: the owner pins it as DMS_DRILL_IMAGE_SHA256 in the drill configuration.
# Hardening baked in: every PostgreSQL extension control file outside plpgsql and the allowlist is deleted (PR-8, so
# CREATE EXTENSION of anything else cannot even be attempted in the VM). Review VR-6: apport purged and
# kernel.core_pattern neutralised (no root crash handler fed by the
# sandbox). The input payload is encrypted per run, so udev/blkid probing the drill disks only ever sees the host's
# header and random-looking bytes; a probe-suppression udev rule is to be validated on the real image (phase 3).
set -euo pipefail
SRC="${1:?ubuntu cloud image}"; SRC_SHA="${2:?its sha256}"; OUT="${3:?output qcow2}"; EXT_ALLOW="${4:-none}"; PKG_MODE="${5:-guest-apt}"
# PKG_MODE guest-apt  the image's own apt installs postgresql-16 (needs DNS inside the libguestfs appliance);
#          host-apt   offline: a no-network simulation inside a scratch copy lists the missing packages, this host's apt
#                     downloads them (verified against the signed Ubuntu archive), and dpkg installs them with no
#                     network at all in the appliance.
# host-apt downloads from the official Ubuntu snapshot service pinned at DMS_PKG_SNAPSHOT, never from this host's live
# sources: the live pockets drop a version once it is superseded (AC-43: 16.15-0ubuntu0.24.04.1 left noble-updates), and
# the host may carry other repositories. A private apt state (own lists, cache, sources; no host sources, pins or trusted
# keys) reads only the signed snapshot InRelease, verified with the Ubuntu archive keyring as for any archive.
DMS_PKG_SNAPSHOT=20261125T100000Z
DMS_PKG_KEYRING=/usr/share/keyrings/ubuntu-archive-keyring.gpg
case "$PKG_MODE" in guest-apt | host-apt) : ;; *) echo "FATAL: package mode must be guest-apt or host-apt"; exit 2 ;; esac
[[ "$EXT_ALLOW" =~ ^(none|[a-z_][a-z0-9_]{0,62}(,[a-z_][a-z0-9_]{0,62}){0,15})$ ]] || { echo "FATAL: bad extension allowlist"; exit 2; }
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
[[ "$SRC_SHA" =~ ^[0-9a-f]{64}$ ]] || { echo "FATAL: the source sha256 must be 64 hex digits"; exit 2; }
[ "$(sha256sum -- "$SRC" | cut -d' ' -f1)" = "$SRC_SHA" ] || { echo "FATAL: ${SRC} does not match the given sha256"; exit 2; }
PROD_HOSTNAME="$(sed -n 's/^DMS_PRODUCTION_HOSTNAME=//p' "$REPO/deploy/production-host.conf" | head -n 1)"
[ "$(hostname)" != "$PROD_HOSTNAME" ] || { echo "FATAL: never build or run the drill VM on the production host (D1)"; exit 2; }
command -v virt-customize > /dev/null && command -v qemu-img > /dev/null || { echo "FATAL: needs qemu-img and virt-customize"; exit 2; }
[ ! -e "$OUT" ] || { echo "FATAL: ${OUT} exists"; exit 2; }
STAGE="$(mktemp -d)"
trap 'rm -rf -- "$STAGE"' EXIT
mkdir -p "$STAGE/dms/lib"
install -m 0755 "$REPO/scripts/restore-drill-vm-guest.sh" "$REPO/scripts/restore-drill-sandbox-inner.sh" "$STAGE/dms/"
install -m 0644 "$REPO/scripts/lib/restore-integrity.sh" "$REPO/scripts/lib/restore-sandbox.sh" "$REPO/scripts/lib/restore-vm.sh" "$STAGE/dms/lib/"
qemu-img convert -O qcow2 "$SRC" "$OUT"
qemu-img resize -q "$OUT" 10G
PKG_ARGS=(--install postgresql-16)
if [ "$PKG_MODE" = host-apt ]; then
  qemu-img convert -O qcow2 "$SRC" "$STAGE/sim.qcow2"
  # R6C-10: the image's OWN package index also gives the SHA-256 of every package version it resolved.
  virt-customize -a "$STAGE/sim.qcow2" --no-network --run-command 'apt-get install -s -y postgresql-16 > /var/tmp/dms-sim.txt 2>&1 || true; awk '"'"'/^Inst / { v = $3; sub(/^\(/, "", v); print $2 "=" v }'"'"' /var/tmp/dms-sim.txt | while read -r pv; do apt-cache show "$pv" | awk -v p="$pv" '"'"'/^SHA256: / { print p, $2; exit }'"'"'; done > /var/tmp/dms-sha.txt'
  virt-cat -a "$STAGE/sim.qcow2" /var/tmp/dms-sim.txt > "$STAGE/sim.txt"
  virt-cat -a "$STAGE/sim.qcow2" /var/tmp/dms-sha.txt > "$STAGE/sha.txt"
  # Exactly the versions the IMAGE's own apt resolved ("Inst <pkg> (<version> <origin> [arch])"): pkg=version, so the
  # host never substitutes a version from another repository it may have configured.
  mapfile -t PKGS < <(awk '/^Inst / { v = $3; sub(/^\(/, "", v); print $2 "=" v }' "$STAGE/sim.txt")
  [ "${#PKGS[@]}" -ge 1 ] && printf '%s\n' "${PKGS[@]}" | grep -q '^postgresql-16=16\.' || { echo "FATAL: the package simulation did not resolve postgresql-16"; cat "$STAGE/sim.txt"; exit 2; }
  [ -r "$DMS_PKG_KEYRING" ] || { echo "FATAL: needs the Ubuntu archive keyring ${DMS_PKG_KEYRING}"; exit 2; }
  APTD="$STAGE/apt"
  mkdir -p "$STAGE/debs" "$APTD/lists/partial" "$APTD/cache/archives/partial" "$APTD/sources.list.d" "$APTD/preferences.d" "$APTD/trusted.gpg.d"
  for suite in noble noble-updates noble-security; do
    echo "deb [arch=amd64 signed-by=${DMS_PKG_KEYRING}] https://snapshot.ubuntu.com/ubuntu/${DMS_PKG_SNAPSHOT} ${suite} main universe"
  done > "$APTD/sources.list"
  APT_SNAP=(-o "Dir::Etc::SourceList=$APTD/sources.list" -o "Dir::Etc::SourceParts=$APTD/sources.list.d"
    -o "Dir::Etc::Preferences=$APTD/preferences" -o "Dir::Etc::PreferencesParts=$APTD/preferences.d"
    -o "Dir::Etc::Trusted=$APTD/trusted.gpg" -o "Dir::Etc::TrustedParts=$APTD/trusted.gpg.d"
    -o "Dir::State::Lists=$APTD/lists" -o "Dir::Cache=$APTD/cache" -o "APT::Architectures::=amd64")
  apt-get "${APT_SNAP[@]}" -q update
  echo "package source: https://snapshot.ubuntu.com/ubuntu/${DMS_PKG_SNAPSHOT} (signed InRelease, ${DMS_PKG_KEYRING})"
  (cd "$STAGE/debs" && apt-get "${APT_SNAP[@]}" download "${PKGS[@]}")
  # Every downloaded package must be exactly the one the image's own index names (no other repository's build).
  for deb in "$STAGE"/debs/*.deb; do
    pv="$(dpkg-deb -f "$deb" Package)=$(dpkg-deb -f "$deb" Version)"
    want="$(awk -v p="$pv" '$1 == p { print $2 }' "$STAGE/sha.txt")"
    [ -n "$want" ] && [ "$(sha256sum -- "$deb" | cut -d' ' -f1)" = "$want" ] || { echo "FATAL: ${pv} does not match the image's own package index"; exit 2; }
  done
  [ "$(find "$STAGE/debs" -name '*.deb' | wc -l)" = "${#PKGS[@]}" ] || { echo "FATAL: the downloaded package set differs from the image's resolution"; exit 2; }
  echo "offline packages, each verified against the image's own index: ${PKGS[*]}"
  PKG_ARGS=(--no-network --copy-in "$STAGE/debs:/var/tmp" --run-command 'dpkg -i /var/tmp/debs/*.deb && rm -rf /var/tmp/debs')
fi
virt-customize -a "$OUT" \
  "${PKG_ARGS[@]}" \
  --run-command 'pg_dropcluster --stop 16 main || true; systemctl disable postgresql.service' \
  --run-command 'mkdir -p /usr/local/lib/dms-restore-drill' \
  --copy-in "$STAGE/dms/.:/usr/local/lib/dms-restore-drill" \
  --copy-in "$REPO/deploy/restore-drill-vm/dms-restore-drill-guest.service:/etc/systemd/system" \
  --run-command 'chown -R root:root /usr/local/lib/dms-restore-drill && chmod -R go-w /usr/local/lib/dms-restore-drill' \
  --run-command 'systemctl enable dms-restore-drill-guest.service' \
  --run-command 'for p in apport apport-symptoms apport-core-dump-handler python3-apport whoopsie; do dpkg-query -W "$p" > /dev/null 2>&1 && apt-get purge -y "$p"; done; true' \
  --copy-in "$REPO/deploy/restore-drill-vm/prune-extensions.sh:/usr/local/lib/dms-restore-drill" \
  --run-command "bash /usr/local/lib/dms-restore-drill/prune-extensions.sh /usr/share/postgresql/16/extension ${EXT_ALLOW}" \
  --write '/etc/sysctl.d/90-dms-drill-no-core.conf:kernel.core_pattern=|/bin/false' \
  --run-command '! dpkg-query -W -f="\${Status}" apport 2> /dev/null | grep -q "ok installed" && grep -qx "kernel.core_pattern=|/bin/false" /etc/sysctl.d/90-dms-drill-no-core.conf' \
  --run-command 'systemctl mask ssh.service ssh.socket systemd-networkd.service systemd-resolved.service cloud-init.service cloud-init-local.service cloud-config.service cloud-final.service snapd.service unattended-upgrades.service apt-daily.timer apt-daily-upgrade.timer' \
  --run-command '/usr/lib/postgresql/16/bin/psql --version | grep -Eq "^psql \(PostgreSQL\) 16\.(1[5-9]|[2-9][0-9])"' \
  --copy-in "$REPO/deploy/restore-drill-vm/image-facts.sh:/usr/local/lib/dms-restore-drill" \
  --run-command 'bash /usr/local/lib/dms-restore-drill/image-facts.sh > /usr/local/lib/dms-restore-drill/image.facts' \
  --root-password disabled
# F3: the image's own restore environment, read back from the finished image (never asserted by a guest at run
# time) and bound to its sha256: "<image>.properties", installed root-owned on the drill host.
command -v virt-cat > /dev/null || { echo "FATAL: needs virt-cat"; exit 2; }
virt-cat -a "$OUT" /usr/local/lib/dms-restore-drill/image.facts > "$STAGE/image.facts"
grep -qvE '^DMS_IMAGE_[A-Z_]+=[A-Za-z0-9_.@:, -]*$' "$STAGE/image.facts" && { echo "FATAL: unexpected image facts"; exit 2; }
IMG_SHA="$(sha256sum -- "$OUT" | cut -d' ' -f1)"
{ echo "DMS_IMAGE_SHA256=${IMG_SHA}"; cat -- "$STAGE/image.facts"; } > "${OUT}.properties"
echo "image properties: ${OUT}.properties"
sha256sum -- "$OUT" | cut -d' ' -f1
