# UnitScope Web 4.1.0

A read-only Linux observability dashboard for Apache and PHP-FPM, with a separate systemd inventory collector. Native procfs host telemetry, the Gotham interface, unit resource history, restart alerts and compatible browser snapshots remain available.

## Why this release exists

Under restricted web-service execution contexts, a systemd query can return successfully while listing no units. A successful empty listing is not a complete inventory.

The unit collector now runs independently of the web server. PHP only reads its published JSON file. Browser requests do not execute systemctl, Python or any shell command.

```text
systemd timer (20 s after the previous run)
    -> oneshot Python collector
    -> read-only systemctl queries / cgroup v2 fallback
    -> atomic JSON replacement in /var/lib/unitscope-web/
    -> unprivileged PHP-FPM snapshot endpoint
    -> browser dashboard
```

The host endpoint still reads procfs directly and does not launch a subprocess. There is no database, long-running collector daemon, runtime Node dependency, pip dependency, CDN or API key.

## Fedora deployment

Requirements: Fedora with systemd, Apache, PHP-FPM, PHP 8.1+ and Python 3 (standard library only). The supplied installer targets the usual Fedora Apache group (`apache`) and document root. If you use a custom pool group or document root, review the installer and service settings first.

Back up a previous deployment and extract the release. On an SELinux-enabled system, ensure the standard context-management commands are installed:

```bash
sudo dnf install policycoreutils-python-utils
```

From inside the extracted version directory:

```bash
sudo ./scripts/install-fedora.sh
```

The installer installs the collector outside the web root, creates the snapshot directory, assigns the standard read-only Apache SELinux file context, installs the service/timer, takes the first snapshot and deploys the PHP, CSS and JavaScript files. It does not change firewall rules, virtual host configuration, PHP-FPM privileges or SELinux enforcement.

Use your existing authenticated or access-controlled HTTPS virtual host, e.g. `https://localhost/unitscope/`.

The installer replaces the application's runtime files in the standard Apache document root. The rest of the web application and Apache configuration are not modified.

### Verify the collector

```bash
systemctl status unitscope-web-collector.timer
sudo systemctl start unitscope-web-collector.service
sudo journalctl -u unitscope-web-collector.service -n 20 --no-pager
sudo ls -lZ /var/lib/unitscope-web/units.json
```

A successful collector journal entry reports its source, number of units, completeness, query count and duration. For example, `source=systemd units=180 complete=True queries=2 duration_ms=110` is an illustrative result, not a measured benchmark. A normally finished oneshot service becomes inactive between timer runs; the timer should remain active.

Verify the HTTPS API using the server name matching its certificate:

```bash
curl -fsS 'https://localhost/unitscope/?api=units' | python3 -m json.tool
```

For a local self-signed certificate only, use `curl -ksS` for this diagnostic. The expected response contains a nonempty `units` array, `source: "systemd"`, `complete: true`, `stale: false`, and the collector snapshot age.

If the endpoint reports a missing or unreadable snapshot, inspect the collector journal, file ownership and labels. Do not disable SELinux or give PHP-FPM service-management privileges:

```bash
sudo ls -ldZ /var/lib/unitscope-web
sudo ls -lZ /var/lib/unitscope-web/units.json
sudo journalctl -u unitscope-web-collector.service -n 50 --no-pager
sudo ausearch -m AVC,USER_AVC -ts recent
```

The expected file ownership is `root:apache` with mode 0640 and a directory owned by `root:apache` with mode 2750. The expected SELinux file type is `httpd_sys_content_t`. A read-only context is intentionally used, not `httpd_sys_rw_content_t`. For a custom PHP-FPM group, adjust the service's group and directory ownership together before deployment.

### Security boundary

The supplied collector runs as root in a separate oneshot systemd service because manager visibility from the web worker is unreliable. Its executable is root-owned and installed outside the document root. It receives no browser input, runs a fixed set of read-only manager commands with no shell, drops Linux capabilities, restricts socket families to local UNIX sockets, and uses a read-only filesystem view except for its snapshot directory.

PHP-FPM remains unprivileged. Its access to the snapshot is through the read-only group permissions and standard SELinux content label. No sudo access, service-control permissions, broad SELinux boolean or custom allow rule is added to Apache.

The dashboard has no built-in authentication. Unit inventories expose operational details, including PIDs, cgroup paths and dependencies. Restrict its page and APIs to trusted administrators via your existing access-controlled web server. The snapshot is outside the standard document root; do not make that directory a public alias.

### Adjust the timer

The default is a 20-second delay after each collection completes. To reduce idle collection overhead, configure a longer interval with a systemd timer drop-in:

```bash
sudo systemctl edit unitscope-web-collector.timer
```

For example:

```ini
[Timer]
OnUnitInactiveSec=
OnUnitInactiveSec=40s
```

Then reload and restart the timer:

```bash
sudo systemctl daemon-reload
sudo systemctl restart unitscope-web-collector.timer
```

Snapshots older than 70 seconds are marked stale. Keep the timer delay comfortably below this threshold, or change `SNAPSHOT_MAX_AGE` in the PHP reader to suit a deliberately slower deployment. The browser's snapshot refresh selector only controls how often a saved snapshot is read, not the systemd timer.

To stop background collection without uninstalling the dashboard:

```bash
sudo systemctl disable --now unitscope-web-collector.timer
```

An already-running oneshot may finish. The last snapshot becomes stale; the dashboard will show that state. Restart with `sudo systemctl start unitscope-web-collector.service` followed by `sudo systemctl enable --now unitscope-web-collector.timer`.

## Collection and resource behavior

- All open dashboards share one collector. Faster browser refreshes do not launch additional systemctl processes.
- The collector lists units, then collects their properties in batches of 256. It uses a common 8-second command budget, individual commands are limited to 3 seconds, and systemd applies a 12-second service start timeout.
- The publisher creates a temporary file in the protected destination directory and atomically renames it over the previous snapshot. Failed writes leave the previous snapshot intact. The browser deduplicates reads using the snapshot ID; repeated reads do not create false CPU samples or events.
- An empty successful manager query is flagged as incomplete and triggers a bounded cgroup v2 fallback. Failed or interrupted property batches are never treated as complete.
- Missing, unreadable, malformed, old-version and previous-boot snapshots are reported as unavailable. Snapshots older than 70 seconds remain visible as last-known data but cannot be exported or compared.
- Host telemetry defaults to 5-second reads and the snapshot endpoint to 20-second reads. Both have adjustable intervals. Hidden or paused tabs stop polling. Browser polling failures back off without affecting the collector timer.
- The timer runs whether or not a dashboard is open. With 320 listed units and fast successful queries, about 3 commands per collection at up to 3 collections per minute means up to roughly 9 manager commands per minute per machine, independent of browser count. This is a calculation, not a CPU or thermal benchmark. Disable the timer when no collection is needed.

## Dashboard interpretation

Host CPU usage uses the first eight procfs CPU counters; memory usage is total less available. Network and disk rates compare individual devices using monotonic timestamps. New, removed or reset device counters do not inflate totals. PSI shows the 10-second `some` average when readable. Missing metrics are displayed as a dash.

Select a unit to inspect its resource history, invocation, cgroup, properties and direct/reverse relationships. The inventory covers units visible in the manager listing, including loaded inactive units, not every installed file. CPU 100% represents one logical CPU; slices include descendants. Missing identities, counter resets and collection gaps are not reported as measured zero activity.

The browser retains 90 samples per unit and 200 recent events. Restart alerts require at least three observed automatic restart increments in 60 seconds. A high initial counter alone does not trigger an alert; polling can miss activity between samples.

### User snapshots

Save snapshot downloads a JSON inventory from a fresh, complete systemd collection. Filters do not affect its contents. Compare snapshot reads a local file in the browser; it is not uploaded to PHP. The compatible schema identifier remains `unitscope-web-3.0`, allowing Web 3 and Web 4 exports to be compared. Use files from the same machine.

## Tests

```bash
python3 -m unittest discover -s tests -p 'test_*.py' -v
php -l index.php
php -l lib/host.php
php -l lib/unit_snapshot.php
php tests/test.php
node --check assets/app.js
node --test tests/app.test.cjs
systemd-analyze verify "$PWD/systemd/unitscope-web-collector.service" \
    "$PWD/systemd/unitscope-web-collector.timer"
bash -n scripts/install-fedora.sh
```

The Python tests cover manager parsing, timeout/deadline handling, batches, fallback and atomic publishing. PHP tests cover snapshot validity, staleness and host counters. Node tests cover polling, reset handling, row reuse and snapshot deduplication. An optional Chromium fixture test, `tests/browser.cjs`, requires Playwright and a browser; neither is a runtime dependency.

The systemd units are intentionally tested on the target machine after installation. PHP and live Apache/SELinux behavior must be verified there too.

## Source layout

```text
index.php                       HTML and API routing
lib/host.php                    Native procfs host counters
lib/unit_snapshot.php           Read-only snapshot validation
assets/style.css                Gotham styling
assets/app.js                   Polling, table, history and snapshots
collector/collect.py            Isolated systemd inventory collector
systemd/                        Oneshot service and timer
scripts/install-fedora.sh       Fedora deployment
tests/                          Regression tests and browser fixture
```

Licensed under GPL-3.0-or-later. See LICENSE.
