# Changelog

## 4.1.0

- Move systemd queries out of PHP-FPM into a separate Python standard-library collector.
- Add a hardened systemd oneshot service and an adjustable 20-second timer.
- Publish a root-owned, read-only JSON snapshot atomically outside the web document root.
- Treat empty, incomplete, corrupt, previous-boot and stale snapshots explicitly.
- Deduplicate browser reads of the same snapshot; preserve actual capture time.
- Preserve the Gotham dashboard, procfs host endpoint and existing browser snapshot schema.
- Add a Fedora installer using a read-only SELinux content context.
- Add collector, reader and snapshot-deduplication regression tests.

## 4.0.0

- Separate API/HTML, Linux collectors, CSS and JavaScript.
- Reduce default polling frequency; pause polling when hidden.
- Expand manager batches, bound collection time and report query counts.
- Reuse table rows and host meter elements.
- Improve CPU counter identity and reset handling.
- Preserve existing snapshot compatibility.
