<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

const VERSION = '4.1.0';
const SNAPSHOT_SCHEMA = 'unitscope-collector-1';
const SNAPSHOT_PATH = '/var/lib/unitscope-web/units.json';
const SNAPSHOT_MAX_BYTES = 16 * 1024 * 1024;
const SNAPSHOT_MAX_AGE = 70.0;

// All failures are explicit data states, not successful empty inventories.
function unavailableSnapshot(string $message, string $boot): array
{
    return [
        'source' => 'unavailable',
        'complete' => false,
        'stale' => true,
        'units' => [],
        'error' => $message,
        'boot' => $boot,
        'snapshotId' => null,
        'captured' => null,
        'ageSeconds' => null,
        'queryCount' => 0,
        'durationMs' => 0,
    ];
}

// Only the fixed, collector-owned path is used by the API.
// Optional arguments allow isolated tests; no request parameters supply paths.
function readUnitSnapshot(
    string $path = SNAPSHOT_PATH,
    ?string $boot = null,
    ?float $now = null
): array {
    $boot ??= trim(readText('/proc/sys/kernel/random/boot_id'));
    $now ??= hrtime(true) / 1e9;

    $raw = @file_get_contents($path, false, null, 0, SNAPSHOT_MAX_BYTES + 1);
    if ($raw === false) {
        return unavailableSnapshot('Collector snapshot missing or unreadable. Check the collector timer and file permissions.', $boot);
    }
    if (strlen($raw) > SNAPSHOT_MAX_BYTES) {
        return unavailableSnapshot('Collector snapshot exceeds 16 MiB.', $boot);
    }

    $data = json_decode($raw, true);
    if (!is_array($data)
        || ($data['schema'] ?? null) !== SNAPSHOT_SCHEMA
        || ($data['version'] ?? null) !== VERSION
        || !is_array($data['units'] ?? null)
        || !array_is_list($data['units'])
        || !is_bool($data['complete'] ?? null)
        || !in_array($data['source'] ?? null, ['systemd', 'cgroup'], true)
        || !is_string($data['snapshotId'] ?? null)
        || !preg_match('/^[0-9a-f]{32}$/D', $data['snapshotId'])
        || !is_string($data['captured'] ?? null)
        || !is_numeric($data['collectedMonotonic'] ?? null)) {
        return unavailableSnapshot('Invalid collector snapshot. Check the collector version and journal.', $boot);
    }

    // A persisted snapshot from a previous boot cannot supply current telemetry.
    if (!$boot || ($data['boot'] ?? null) !== $boot) {
        return unavailableSnapshot('Waiting for a collector snapshot from the current boot.', $boot);
    }

    $age = $now - (float) $data['collectedMonotonic'];
    if (!is_finite($age) || $age < -1.0) {
        return unavailableSnapshot('Invalid collector timestamp.', $boot);
    }
    foreach ($data['units'] as $unit) {
        if (!is_array($unit)) {
            return unavailableSnapshot('Invalid unit record in collector snapshot.', $boot);
        }
        foreach (['name', 'load', 'state', 'sub', 'description'] as $key) {
            if (!is_string($unit[$key] ?? null)) {
                return unavailableSnapshot('Invalid unit record in collector snapshot.', $boot);
            }
        }
    }

    $age = max(0.0, $age);
    $stale = $age > SNAPSHOT_MAX_AGE;
    $error = is_string($data['error'] ?? null) ? $data['error'] : '';
    if ($stale) {
        $error = 'Collector snapshot is stale. Last known data only. ' . $error;
    }
    if ($data['source'] === 'systemd' && !$data['units']) {
        $error = 'Manager returned no visible units. ' . $error;
    }
    $data['complete'] = !$stale && $data['source'] === 'systemd'
        && $data['complete'] && count($data['units']) > 0;
    $data['stale'] = $stale;
    $data['ageSeconds'] = round($age, 1);
    $data['error'] = trim($error) ?: null;
    return $data;
}
