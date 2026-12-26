<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/lib/host.php';
require dirname(__DIR__) . '/lib/unit_snapshot.php';

$checks = 0;
function check(bool $passed, string $label): void
{
    global $checks;
    if (!$passed) {
        throw new RuntimeException($label);
    }
    $checks++;
    echo "PASS  $label\n";
}

$path = tempnam(sys_get_temp_dir(), 'unitscope-');
if ($path === false) {
    throw new RuntimeException('Unable to create fixture');
}
try {
    unlink($path);
    $missing = readUnitSnapshot($path, 'test-boot', 100.0);
    check(!$missing['complete'] && $missing['stale'], 'Missing snapshot is unavailable');

    $payload = [
        'schema' => SNAPSHOT_SCHEMA,
        'version' => VERSION,
        'boot' => 'test-boot',
        'snapshotId' => str_repeat('a', 32),
        'captured' => '2026-01-01T00:00:00+00:00',
        'collectedMonotonic' => 100.0,
        'source' => 'systemd',
        'complete' => true,
        'error' => null,
        'units' => [[
            'name' => 'demo.service', 'state' => 'active', 'load' => 'loaded',
            'sub' => 'running', 'description' => 'Demo',
        ]],
    ];
    file_put_contents($path, json_encode($payload));
    $valid = readUnitSnapshot($path, 'test-boot', 105.0);
    check($valid['complete'] && !$valid['stale'] && $valid['ageSeconds'] === 5.0,
        'Fresh complete snapshot');
    $stale = readUnitSnapshot($path, 'test-boot', 171.0);
    check(!$stale['complete'] && $stale['stale'] && count($stale['units']) === 1,
        'Stale data retained but cannot be exported');
    $reboot = readUnitSnapshot($path, 'other-boot', 105.0);
    check(!$reboot['complete'] && $reboot['units'] === [], 'Different boot rejected');

    file_put_contents($path, json_encode(array_replace($payload, ['units' => []])));
    check(!readUnitSnapshot($path, 'test-boot', 101.0)['complete'], 'Empty manager inventory rejected');
    file_put_contents($path, json_encode(array_replace($payload, ['source' => 'cgroup'])));
    check(!readUnitSnapshot($path, 'test-boot', 101.0)['complete'], 'Cgroup fallback never complete');

    file_put_contents($path, 'invalid');
    check(readUnitSnapshot($path, 'test-boot', 101.0)['source'] === 'unavailable', 'Invalid JSON rejected');
} finally {
    if (is_file($path)) {
        unlink($path);
    }
}

$host = snapshot();
check(isset($host['cpu']['cpu']), 'Live CPU ticks');
check(($host['mem']['MemTotal'] ?? 0) > 0, 'Live memory totals');
check(json_encode($host, JSON_INVALID_UTF8_SUBSTITUTE) !== false, 'JSON serialization');
echo "$checks checks passed\n";
