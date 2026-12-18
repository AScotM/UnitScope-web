# UnitScope Web 3.0.0

A read-only Linux dashboard for Apache with PHP-FPM. The Gotham interface, PHP collectors, CSS and JavaScript live in index.php. The browser loads no external libraries, fonts or CDN assets. No database or background daemon is required.

## Run locally

Use Linux with PHP 8.1 or later and a current browser. From the extracted directory, run the checks and start a local preview.

```bash
php -l index.php
php test.php
php -S 127.0.0.1:8080
```

Open [the dashboard](http://127.0.0.1:8080/). The PHP test runner requires readable Linux procfs counters. It checks property parsing, counter conversion, host sampling and JSON serialization.

## Apache and PHP-FPM

Deploy only index.php to an access-controlled directory served by an existing PHP-enabled virtual host. For a standard Fedora or Rocky Linux document root, use a new directory or back up an older edition before replacing it.

```bash
sudo install -d -m 0755 /var/www/html/unitscope
sudo install -m 0644 index.php /var/www/html/unitscope/index.php
sudo restorecon -Rv /var/www/html/unitscope
```

Open [the local Apache route](http://localhost/unitscope/). Check both endpoints from the same authorized host.

```bash
curl -fsS 'http://localhost/unitscope/?api=host'
curl -fsS 'http://localhost/unitscope/?api=units'
```

This application has no built-in authentication. Restrict access to trusted administrators through the web server. The endpoints expose operational details, including unit descriptions, PIDs and dependencies. Keep PHP-FPM unprivileged. No sudo access, service-control privileges or SELinux changes are required by the application. Access restrictions can limit the results.

## What the dashboard shows

- The host endpoint reads procfs every two seconds while the dashboard is open. CPU usage is derived from the first eight counters. Network and disk rates compare individual devices across monotonic timestamps. New, removed and reset counters do not inflate totals. A dash indicates missing data or a pending baseline.
- Memory usage is total less available. Host pressure shows the 10-second average of the PSI some metric. Disk totals use whole devices visible under /sys/block and exclude loop, RAM, zram, MD and device mapper names. Complex virtual storage can still have overlapping layers.
- The system unit inventory refreshes every ten seconds. PHP uses fixed read-only systemctl list-units and show queries through /usr/bin/timeout. Unit names originate in the manager listing. Browser input never becomes a shell command.
- If PHP exec is unavailable or the system manager cannot be queried, the page attempts a cgroup v2 inventory. It examines up to 4,096 directories. Service states remain unknown. An empty inventory can mean the web worker lacks visibility. Unknown entries have their own filter.
- Select a unit name to inspect its resource history, invocation, cgroup, properties and direct and reverse dependencies. Reverse relationships cover collected units only. One fully occupied logical CPU is 100%. A multithreaded service can exceed 100%. Slices include descendants.
- The browser retains 90 resource samples per unit and 200 recent events in memory. A changed invocation resets its resource history. Restart alerts use observed positive NRestarts changes totaling at least three within 60 seconds. A large first counter alone does not trigger an alert. Polling can miss activity between samples.
- Pause freezes both streams. Resume reestablishes host baselines. Reloading clears history. No server-side event archive is maintained.

## Browser snapshots

Save snapshot downloads a JSON inventory from a complete manager sample. Filters do not affect its contents. Compare snapshot reads a local file in the browser and compares its unit names, load state, active state, substate, invocation, result, file state and restart counts with the current inventory. There is no file upload endpoint.

Use snapshots from the same machine. The web format is unitscope-web-3.0 and is separate from the Python CLI format. The comparison accepts files up to 16 MiB. Both operations require a complete systemd inventory. Fallback data cannot establish that a service failed or disappeared.

## Editing the application

The PHP section contains snapshot, managerQuery, parseProperties, enrichUnit and units. The HTML and CSS follow the API dispatcher. In the JavaScript section, rates and updateHost handle host counters. trackUnit and updateUnits manage the session history. The render and inspect functions populate the table and detail dialog. Polling, comparison and export are separate functions.

Licensed under GPL-3.0-or-later. See LICENSE.
