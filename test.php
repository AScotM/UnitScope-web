<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('UNITSCOPE_TEST', true);
require __DIR__ . '/index.php';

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

check(metric('0') === 0.0, 'Zero is a measured counter');
check(metric('18446744073709551615') === null, 'Unknown uint64 sentinel');
check(metric('infinity') === null, 'Unlimited value');
check(metric('-1') === null, 'Negative counter');

$properties = parseProperties([
    'Id=demo.socket',
    'Listen=/run/one',
    'Listen=/run/two',
    '',
    'Id=demo.service',
    'MainPID=42',
    'CPUUsageNSec=1000000000',
    'ActiveState=failed',
    'Result=exit-code',
    'ControlGroup=/system.slice/example=value',
    'Unexpected=ignored',
]);
check(count($properties) === 2, 'Last unit retained without blank terminator');
check($properties['demo.socket']['Listen'] === "/run/one\n/run/two", 'Repeated properties');
check(!isset($properties['demo.service']['Unexpected']), 'Property allowlist');

$base = ['name'=>'demo.service', 'state'=>'active', 'load'=>'loaded', 'sub'=>'running'];
$unit = enrichUnit($base, $properties['demo.service']);
check($unit['pid'] === 42.0, 'Main process ID');
check($unit['cpuCounter'] === 1e9, 'Nanosecond counter');
check($unit['state'] === 'failed', 'New state overrides older listing');
check($unit['memory'] === null, 'Missing memory is unknown');
check($unit['cgroup'] === '/system.slice/example=value', 'Embedded equals sign');

$host = snapshot();
check(isset($host['cpu']['cpu']), 'Live CPU ticks');
check(($host['mem']['MemTotal'] ?? 0) > 0, 'Live memory totals');
check(json_encode($host, JSON_INVALID_UTF8_SUBSTITUTE) !== false, 'JSON serialization');

echo "$checks checks passed\n";
