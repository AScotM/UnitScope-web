#!/usr/bin/env bash
# SPDX-License-Identifier: GPL-3.0-or-later
set -euo pipefail

if [[ $(id -u) -ne 0 ]]; then
    echo "Run this installer with sudo." >&2
    exit 1
fi

project=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
web=/var/www/html/unitscope
collector=/usr/local/lib/unitscope-web/collector
state=/var/lib/unitscope-web
unitdir=/etc/systemd/system
context_pattern='/var/lib/unitscope-web(/.*)?'

command -v python3 >/dev/null
command -v systemctl >/dev/null
getent group apache >/dev/null || {
    echo "The Apache group is missing. Install/configure Apache first." >&2
    exit 1
}

selinux=0
if command -v getenforce >/dev/null && [[ $(getenforce) != Disabled ]]; then
    selinux=1
    if ! command -v semanage >/dev/null || ! command -v restorecon >/dev/null; then
        echo "Install policycoreutils-python-utils and policycoreutils, then rerun." >&2
        exit 1
    fi
fi

# Collector code is not in the document root. PHP cannot modify it or its data.
install -d -m 0755 -o root -g root "$collector"
install -m 0644 -o root -g root "$project/collector/collect.py" "$collector/collect.py"
install -d -m 2750 -o root -g apache "$state"

# Standard read-only Apache content label, not a custom policy or writable web label.
if (( selinux )); then
    if semanage fcontext -l -C | awk -v pattern="$context_pattern" '$1 == pattern {found=1} END {exit !found}'; then
        semanage fcontext -m -t httpd_sys_content_t "$context_pattern"
    else
        semanage fcontext -a -t httpd_sys_content_t "$context_pattern"
    fi
    restorecon -Rv "$state" "$collector"
fi

install -m 0644 -o root -g root "$project/systemd/unitscope-web-collector.service" "$unitdir/"
install -m 0644 -o root -g root "$project/systemd/unitscope-web-collector.timer" "$unitdir/"
if (( selinux )); then
    restorecon -v "$unitdir/unitscope-web-collector.service" "$unitdir/unitscope-web-collector.timer"
fi

# Produce the first snapshot before replacing the dashboard.
systemctl daemon-reload
systemctl start unitscope-web-collector.service
systemctl enable --now unitscope-web-collector.timer

install -d -m 0755 -o root -g root "$web" "$web/assets" "$web/lib"
install -m 0644 -o root -g root "$project/index.php" "$web/index.php"
install -m 0644 -o root -g root "$project/assets/style.css" "$project/assets/app.js" "$web/assets/"
install -m 0644 -o root -g root "$project/lib/host.php" "$project/lib/unit_snapshot.php" "$web/lib/"
if (( selinux )); then
    restorecon -Rv "$web"
fi

echo "UnitScope Web installed. Check the existing HTTPS virtual host."
echo "Collector status: systemctl status unitscope-web-collector.timer"
echo "Collector log: journalctl -u unitscope-web-collector.service -n 20 --no-pager"
