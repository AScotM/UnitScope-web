# UnitScope Web — Flat Gotham

Read-only Linux and systemd observatory. Deploy index.php under Apache/PHP-FPM or test locally with `php -S 127.0.0.1:8080`.

The unit matrix queries systemctl show in batches every ten seconds. CPU percentage is derived from consecutive CPUUsageNSec samples for the same invocation; 100% represents one logical CPU. Missing counters and initial samples appear as dashes. Slice accounting includes descendants, so do not sum rows. Memory, tasks, PID and restart counters depend on systemd support and permissions. Host telemetry refreshes every two seconds.

No external dependencies. Restrict access to trusted clients; no built-in authentication. Keep SELinux enforcing. No service control actions are implemented.

GPL-3.0-or-later.

Manager queries explicitly target the system bus and report command errors. If unavailable, readable cgroup v2 service/scope/slice directories provide real CPU, memory and task counters; manager state, PID and restart count are unknown. Fallback names are full cgroup paths and may include nested managers. Active/failed totals are unavailable in fallback mode. The scan is bounded to 4096 directories. No permissions are changed.
