<?php
// SPDX-License-Identifier: GPL-3.0-or-later
// UnitScope Web — read-only Linux telemetry observatory.

declare(strict_types=1);

const VERSION = '3.0.0';
const SYSTEMD_PROPERTIES = [
    'Id', 'InvocationID', 'ControlGroup', 'CPUUsageNSec', 'MemoryCurrent',
    'TasksCurrent', 'MainPID', 'NRestarts', 'UnitFileState', 'Result',
    'Requires', 'Wants', 'After', 'Before', 'Triggers', 'TriggeredBy',
    'Conflicts', 'Listen', 'ActiveState', 'SubState', 'LoadState',
];

function metric($value)
{
    if (!is_string($value) || !preg_match('/^[0-9]+$/D', $value)) {
        return null;
    }
    if ($value === '18446744073709551615' || strlen($value) > 20) {
        return null;
    }
    return (float) $value;
}

function readText($path)
{
    return @file_get_contents($path) ?: '';
}

// Parse named counters from procfs.
function counters($path, $pattern)
{
    $result = [];
    foreach (explode("\n", readText($path)) as $line) {
        if (preg_match($pattern, $line, $m)) {
            $result[$m[1]] = array_map('floatval', preg_split('/\s+/', trim($m[2])));
        }
    }
    return $result;
}

// Collect host telemetry.
function snapshot()
{
    $mem = [];
    preg_match_all('/^(\w+):\s+(\d+)/m', readText('/proc/meminfo'), $matches, PREG_SET_ORDER);
    foreach ($matches as $m) {
        $mem[$m[1]] = (int) $m[2] * 1024;
    }

    $interfaces = [];
    foreach (counters('/proc/net/dev', '/^\s*([^: ]+):\s*(.*)$/') as $name => $values) {
        if ($name !== 'lo' && count($values) >= 16) {
            $interfaces[$name] = [$values[0], $values[8]];
        }
    }

    $disks = [];
    foreach (explode("\n", readText('/proc/diskstats')) as $line) {
        $fields = preg_split('/\s+/', trim($line));
        if (count($fields) < 14) {
            continue;
        }
        $name = $fields[2];
        if (!is_dir('/sys/block/' . $name) || preg_match('/^(loop|ram|dm-|md|zram)/', $name)) {
            continue;
        }
        $device = $fields[0] . ':' . $fields[1] . '/' . $name;
        $disks[$device] = [(float) $fields[5] * 512, (float) $fields[9] * 512];
    }

    $psi = [];
    foreach (['cpu', 'memory', 'io'] as $name) {
        $pressure = readText('/proc/pressure/' . $name);
        $psi[$name] = preg_match('/some avg10=([\d.]+)/', $pressure, $match)
            ? (float) $match[1] : null;
    }
    return [
        'time' => microtime(true),
        'sampled' => hrtime(true) / 1e9,
        'boot' => trim(readText('/proc/sys/kernel/random/boot_id')),
        'cpu' => counters('/proc/stat', '/^(cpu\d*)\s+(.*)$/'),
        'mem' => $mem,
        'interfaces' => (object) $interfaces,
        'disks' => (object) $disks,
        'rx' => array_sum(array_column($interfaces, 0)),
        'tx' => array_sum(array_column($interfaces, 1)),
        'read' => array_sum(array_column($disks, 0)),
        'write' => array_sum(array_column($disks, 1)),
        'psi' => $psi,
        'load' => trim(readText('/proc/loadavg')),
        'uptime' => (float) readText('/proc/uptime'),
    ];
}

// Run read-only manager queries with explicit system scope and visible errors.
function managerQuery($arguments)
{
    $lines = [];
    $status = 1;
    if (!function_exists('exec')) {
        return [[], 1, 'PHP exec unavailable'];
    }
    $command = 'env -u DBUS_SESSION_BUS_ADDRESS -u DBUS_SYSTEM_BUS_ADDRESS -u SYSTEMD_BUS_ADDRESS LC_ALL=C SYSTEMD_COLORS=0 SYSTEMD_PAGER=cat '
        . '/usr/bin/timeout 5s /usr/bin/systemctl --system '
        . implode(' ', array_map('escapeshellarg', $arguments));
    try {
        exec($command . ' 2>&1', $lines, $status);
    } catch (Throwable $exception) {
        return [[], 1, 'Manager query unavailable'];
    }
    return [$lines, $status, $status ? implode(' ', array_slice($lines, 0, 3)) : ''];
}

// Read actual cgroup v2 counters; do not infer manager state from existence.
function cgroupInventory()
{
    $root = '/sys/fs/cgroup';
    $units = [];
    if (!is_file($root . '/cgroup.controllers')) {
        return [];
    }
    $pending = [$root];
    $visited = 0;
    while ($pending && $visited++ < 4096) {
        $path = array_pop($pending);
        foreach (glob($path . '/*', GLOB_ONLYDIR) ?: [] as $child) {
            if (!is_link($child)) {
                $pending[] = $child;
            }
        }
        $name = basename($path);
        if (!preg_match('/\.(service|scope|slice)$/D', $name)) {
            continue;
        }
        $cpu = readText($path . '/cpu.stat');
        $memory = trim(readText($path . '/memory.current'));
        $tasks = trim(readText($path . '/pids.current'));
        $group = substr($path, strlen($root));
        $inode = @fileinode($path);
        $units[] = [
            'name' => $group,
            'load' => 'unknown',
            'state' => 'unknown',
            'sub' => 'cgroup',
            'description' => 'Observed cgroup: ' . $name,
            'cpuCounter' => preg_match('/^usage_usec (\d+)$/m', $cpu, $m) ? (float)$m[1] * 1000 : null,
            'memory' => metric($memory),
            'tasks' => metric($tasks),
            'pid' => null,
            'restarts' => null,
            'identity' => $inode ? 'cgroup:' . $inode : '',
            'cgroup' => $group,
            'sampled' => hrtime(true) / 1e9,
        ];
    }
    return $units;
}


// Preserve repeated properties such as multiple socket listeners.
function parseProperties(array $lines): array
{
    $records = [];
    $current = [];
    $lines[] = '';
    foreach ($lines as $line) {
        if (trim($line) === '') {
            if (!empty($current['Id'])) {
                $records[$current['Id']] = $current;
            }
            $current = [];
            continue;
        }
        $pair = explode('=', $line, 2);
        if (count($pair) !== 2) {
            continue;
        }
        [$key, $value] = $pair;
        if (in_array($key, SYSTEMD_PROPERTIES, true)) {
            $current[$key] = isset($current[$key]) ? $current[$key] . "\n" . $value : $value;
        }
    }
    return $records;
}

function enrichUnit(array $unit, array $properties): array
{
    $numbers = [
        'CPUUsageNSec' => 'cpuCounter',
        'MemoryCurrent' => 'memory',
        'TasksCurrent' => 'tasks',
        'MainPID' => 'pid',
        'NRestarts' => 'restarts',
    ];
    foreach ($numbers as $property => $field) {
        $unit[$field] = metric($properties[$property] ?? null);
    }
    $unit['identity'] = $properties['InvocationID'] ?? '';
    $unit['cgroup'] = $properties['ControlGroup'] ?? '';
    $unit['sampled'] = $properties['sampled'] ?? null;
    $unit['state'] = $properties['ActiveState'] ?? $unit['state'];
    $unit['sub'] = $properties['SubState'] ?? $unit['sub'];
    $unit['load'] = $properties['LoadState'] ?? $unit['load'];
    $unit['properties'] = $properties;
    return $unit;
}

function units(): array
{
    $options = ['list-units', '--all', '--plain', '--no-legend', '--no-pager', '--full'];
    [$lines, $status, $message] = managerQuery($options);
    if ($status !== 0) {
        return [
            'units' => cgroupInventory(),
            'source' => 'cgroup',
            'complete' => false,
            'error' => 'Manager unavailable. Cgroup v2 fallback with unknown states. ' . $message,
        ];
    }

    $inventory = [];
    $errors = [];
    foreach ($lines as $line) {
        $fields = preg_split('/\s+/', trim($line), 5);
        if (count($fields) < 4 || !preg_match('/\.[a-z]+$/D', $fields[0])) {
            if (trim($line) !== '') {
                $errors[] = 'Unexpected inventory row';
            }
            continue;
        }
        $inventory[$fields[0]] = [
            'name' => $fields[0],
            'load' => $fields[1],
            'state' => $fields[2],
            'sub' => $fields[3],
            'description' => $fields[4] ?? '',
        ];
    }

    $details = [];
    $options = ['show', '--all', '--no-pager', '--property=' . implode(',', SYSTEMD_PROPERTIES), '--'];
    $start = hrtime(true);
    foreach (array_chunk(array_keys($inventory), 64) as $batch) {
        if (hrtime(true) - $start > 8e9) {
            $errors[] = 'Collection time limit reached';
            break;
        }
        [$output, $code, $error] = managerQuery(array_merge($options, $batch));
        if ($code !== 0) {
            $errors[] = 'Incomplete properties. ' . $error;
        }
        $stamp = hrtime(true) / 1e9;
        foreach (parseProperties($output) as $name => $record) {
            if (isset($inventory[$name], $record['ActiveState'])) {
                $record['sampled'] = $stamp;
                $details[$name] = $record;
            }
        }
    }
    $missing = count($inventory) - count($details);
    if ($missing > 0) {
        $errors[] = "Missing details for $missing units";
    }
    $result = [];
    foreach ($inventory as $name => $unit) {
        $result[] = enrichUnit($unit, $details[$name] ?? []);
    }
    return [
        'source' => 'systemd',
        'complete' => !$errors,
        'units' => $result,
        'error' => $errors ? implode(' · ', array_unique($errors)) : null,
    ];
}

if (defined('UNITSCOPE_TEST')) {
    return;
}

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    switch ($_GET['api']) {
        case 'host':
            $payload = snapshot();
            break;
        case 'units':
            $payload = units();
            $payload['boot'] = trim(readText('/proc/sys/kernel/random/boot_id'));
            break;
        default:
            http_response_code(400);
            $payload = ['error' => 'Unknown API endpoint'];
    }
    $payload['version'] = VERSION;
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
?>
<!doctype html>
<html lang="en">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1" />
        <title>UnitScope Web · Gotham</title>
        <style>
            :root {
                color-scheme: dark;
                --bg: #0b1016;
                --panel: #121b24;
                --line: #2a3846;
                --amber: #f6bf68;
                --ice: #83d8ed;
                --muted: #9bafbf;
                --red: #ff858c;
                --green: #77dbb2;
            }
            * {
                box-sizing: border-box;
            }
            body {
                margin: 0;
                background: var(--bg);
                color: #e6edf3;
                font:
                    13px/1.5 ui-monospace,
                    "DejaVu Sans Mono",
                    monospace;
            }
            main {
                max-width: 1800px;
                margin: auto;
                padding: 0 3vw 24px;
            }
            header,
            .toolbar,
            .stats,
            .heading,
            .actions {
                display: flex;
                align-items: center;
                gap: 12px;
                flex-wrap: wrap;
            }
            header,
            .heading {
                justify-content: space-between;
            }
            header {
                padding: 19px 0;
                border-bottom: 1px solid var(--line);
                margin-bottom: 16px;
            }
            .brand {
                display: flex;
                align-items: center;
                gap: 12px;
            }
            .brand svg {
                color: var(--amber);
                width: 38px;
                height: 40px;
            }
            h1,
            h2,
            p {
                margin: 0;
            }
            h1 {
                font: bold 20px/1.3 system-ui;
                letter-spacing: 3px;
            }
            h2,
            small,
            footer,
            #shown {
                font-size: 11px;
                letter-spacing: 0.7px;
                color: var(--muted);
            }
            h2 {
                font-weight: 600;
                letter-spacing: 1.3px;
                color: var(--amber);
                margin: 0 0 10px;
            }
            h2 span {
                color: #90a4b7;
                margin-right: 8px;
                font-weight: 400;
            }
            .grid {
                display: grid;
                grid-template-columns: repeat(3, minmax(0, 1fr));
                gap: 12px;
            }
            .panel,
            dialog {
                background: var(--panel);
                border: 1px solid var(--line);
                border-radius: 8px;
                min-width: 0;
                padding: 16px;
            }
            .wide {
                margin-top: 12px;
            }
            .big,
            .stats b {
                font-weight: 600;
                font-size: 26px;
                line-height: 1.3;
                letter-spacing: -1px;
                font-variant-numeric: tabular-nums;
            }
            .big {
                color: var(--ice);
            }
            .stats {
                gap: 0;
                justify-content: space-between;
                color: var(--muted);
                font-size: 11px;
            }
            .stats b {
                display: block;
                color: white;
            }
            .stats .red,
            .red {
                color: var(--red);
            }
            .green {
                color: var(--green);
            }
            .muted,
            footer,
            #unitStatus,
            #swap {
                color: var(--muted);
            }
            #unitStatus {
                margin: 9px 0;
                font-size: 12px;
                overflow-wrap: anywhere;
                max-height: 68px;
                overflow: auto;
            }
            #status {
                font-size: 12px;
            }
            #status:before {
                content: "●";
                margin-right: 7px;
            }
            canvas {
                width: 100%;
                height: 62px;
                display: block;
                margin: 7px 0;
            }
            .meter {
                height: 7px;
                background: #263543;
                margin: 8px 0;
                overflow: hidden;
            }
            .meter i,
            .unit-meter i {
                display: block;
                height: 100%;
                width: 0;
                background: var(--ice);
                transition: width 0.25s;
            }
            #ramBar {
                background: var(--amber);
            }
            #swap {
                margin-top: 14px;
            }
            .coregrid {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(118px, 1fr));
                gap: 8px 20px;
                max-height: 170px;
                overflow: auto;
            }
            .core {
                font-size: 12px;
            }
            .core .meter {
                margin: 5px 0;
                height: 5px;
            }
            .core .meter i {
                background: repeating-linear-gradient(
                    90deg,
                    var(--amber) 0 6px,
                    transparent 6px 8px
                );
            }
            #psi .core {
                display: grid;
                grid-template-columns: 110px auto;
                align-items: center;
                margin: 6px 0;
            }
            input,
            button,
            select,
            .button {
                font: inherit;
                font-size: 12px;
                border: 1px solid #394b5a;
                background: #0d151e;
                color: inherit;
                padding: 8px 11px;
                border-radius: 5px;
                max-width: 100%;
            }
            button,
            select,
            .button {
                cursor: pointer;
            }
            button:hover,
            .button:hover,
            select:hover {
                border-color: var(--amber);
            }
            button:disabled {
                opacity: 0.55;
                cursor: default;
            }
            button:focus-visible,
            input:focus-visible,
            select:focus-visible {
                outline: 2px solid var(--ice);
            }
            #export {
                background: var(--amber);
                color: #151c21;
                border-color: transparent;
                font-weight: bold;
            }
            .heading h2 {
                margin: 0;
            }
            .toolbar {
                margin: 16px 0 12px;
                gap: 8px;
            }
            #search {
                flex: 1;
                min-width: 160px;
            }
            #shown {
                margin-left: auto;
            }
            .scroll {
                max-height: 62vh;
                overflow: auto;
            }
            table {
                border-collapse: collapse;
                width: 100%;
                text-align: left;
                font-size: 12px;
            }
            th,
            td {
                padding: 8px;
                border-bottom: 1px solid var(--line);
                white-space: nowrap;
            }
            th {
                background: #1d2934;
                position: sticky;
                top: 0;
                z-index: 1;
                color: #adc2d1;
                letter-spacing: 1px;
                font-size: 11px;
            }
            td:last-child {
                white-space: normal;
                min-width: 215px;
                color: var(--muted);
            }
            td.metric,
            th:nth-child(n + 4):nth-child(-n + 8) {
                text-align: right;
            }
            tr:hover {
                background: #1c2935;
            }
            .unit-link {
                color: var(--ice);
                padding: 0;
                background: transparent;
                border: none;
                text-align: left;
                overflow-wrap: anywhere;
                white-space: normal;
                min-width: 150px;
                max-width: 340px;
            }
            .unit-link:hover {
                text-decoration: underline;
            }
            .unit-meter {
                display: inline-block;
                width: 34px;
                height: 4px;
                background: var(--line);
                margin-right: 6px;
                vertical-align: middle;
            }
            .unit-meter i {
                background: var(--amber);
            }
            #empty {
                padding: 20px;
                text-align: center;
                color: var(--muted);
            }
            footer {
                margin: 18px 0;
            }
            dialog {
                width: min(760px, 94vw);
                color: inherit;
                max-height: 85vh;
                padding: 22px;
            }
            dialog::backdrop {
                background: #03080dbd;
            }
            dialog h2 {
                overflow-wrap: anywhere;
                max-width: 85%;
            }
            pre {
                white-space: pre-wrap;
                overflow-wrap: anywhere;
                line-height: 1.75;
                color: #c5d6e1;
            }
            #notice {
                color: var(--amber);
                margin: 8px 0;
                overflow-wrap: anywhere;
            }
            @media (max-width: 900px) {
                .grid {
                    grid-template-columns: 1fr 1fr;
                }
                .grid .panel:last-child {
                    grid-column: 1/-1;
                }
            }
            @media (max-width: 600px) {
                .grid {
                    grid-template-columns: 1fr;
                }
                main {
                    padding: 0 10px 12px;
                }
                .panel {
                    padding: 12px;
                }
                .actions {
                    gap: 7px;
                }
                .toolbar > * {
                    flex: 1;
                }
                #search {
                    flex-basis: 100%;
                }
                #shown {
                    flex-basis: 100%;
                }
                header {
                    padding: 12px 0;
                }
                .brand svg {
                    width: 30px;
                }
            }
        </style>
    </head>
    <body>
        <main>
            <header>
                <div class="brand">
                    <svg
                        viewBox="0 0 40 40"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2.4"
                        aria-hidden="true"
                    >
                        <path d="M3 16V4h12M25 4h12v12M37 24v12H25M15 36H3V24" />
                        <path d="M1 21h10l4-8 6 15 5-11 3 4h10" />
                    </svg>
                    <div>
                        <h1>UNITSCOPE</h1>
                        <small>GOTHAM / WEB 3.0.0</small>
                    </div>
                </div>
                <div class="actions">
                    <span id="status">Connecting…</span>
                    <button id="pause">Pause</button>
                    <button id="events">Events (0)</button>
                </div>
            </header>
            <div class="grid">
                <section class="panel">
                    <h2><span>01</span>CPU UTILIZATION</h2>
                    <div class="big" id="cpu">—</div>
                    <canvas id="cpuGraph"> </canvas>
                    <small id="load"> </small>
                </section>
                <section class="panel">
                    <h2><span>02</span>MEMORY</h2>
                    <div class="big" id="ram">—</div>
                    <div class="meter">
                        <i id="ramBar"> </i>
                    </div>
                    <div id="ramText"></div>
                    <p id="swap"></p>
                    <div class="meter">
                        <i id="swapBar"> </i>
                    </div>
                </section>
                <section class="panel">
                    <h2><span>03</span>SYSTEMD UNITS</h2>
                    <div class="stats" id="counts"></div>
                    <p id="unitStatus"></p>
                    <small id="uptime"> </small>
                </section>
            </div>
            <section class="panel wide">
                <h2><span>04</span>LOGICAL PROCESSORS</h2>
                <div class="coregrid" id="cores"></div>
            </section>
            <div class="grid wide">
                <section class="panel">
                    <h2><span>05</span>NETWORK</h2>
                    <div id="net">—</div>
                    <canvas id="netGraph"> </canvas>
                </section>
                <section class="panel">
                    <h2><span>06</span>DISK I/O</h2>
                    <div id="disk">—</div>
                    <canvas id="diskGraph"> </canvas>
                </section>
                <section class="panel">
                    <h2><span>07</span>PRESSURE STALL · 10 S</h2>
                    <div id="psi"></div>
                </section>
            </div>
            <section class="panel wide">
                <div class="heading">
                    <h2><span>08</span>UNIT INVENTORY</h2>

                    <div class="actions">
                        <button id="alerts">Restart alerts (0)</button>
                        <button id="compare">Compare snapshot</button>
                        <input hidden id="file" type="file" accept=".json,application/json" />
                        <button id="export" disabled>Save snapshot</button>
                    </div>
                </div>
                <p role="status" id="notice"></p>
                <div class="toolbar">
                    <input id="search" aria-label="Search units" placeholder="Filter units…" />
                    <select id="filter" aria-label="Unit state">
                        <option value="">All states</option>
                        <option>active</option>
                        <option>inactive</option>
                        <option>failed</option>
                        <option>activating</option>

                        <option>deactivating</option>
                        <option>reloading</option>
                        <option>unknown</option>
                    </select>
                    <select id="type" aria-label="Unit type">
                        <option value="">All types</option>
                    </select>
                    <select id="sort" aria-label="Sort by">
                        <option value="cpu">CPU activity</option>
                        <option value="memory">Memory</option>
                        <option value="tasks">Tasks</option>
                        <option value="restarts">Restarts</option>
                        <option value="name">Unit name</option>
                    </select>
                    <span id="shown"> </span>
                </div>
                <div class="scroll">
                    <table>
                        <thead>
                            <tr>
                                <th>UNIT</th>
                                <th>STATE</th>
                                <th>SUBSTATE</th>
                                <th>CPU %</th>
                                <th>MEMORY</th>
                                <th>TASKS</th>
                                <th>PID</th>
                                <th>RST</th>
                                <th>DESCRIPTION</th>
                            </tr>
                        </thead>
                        <tbody id="rows"></tbody>
                    </table>
                </div>

                <div id="empty">Reading the unit inventory…</div>
            </section>
            <footer>
                Read only · CPU 100% = one logical processor · Slices include descendants · —
                unavailable or awaiting a sample · GPL-3.0-or-later
            </footer>
        </main>
        <dialog id="panel" aria-labelledby="title">
            <div class="heading">
                <h2 id="title"></h2>
                <button id="close">Close</button>
            </div>
            <pre id="details"></pre>
        </dialog>
        <script>
            "use strict";
            const $ = (id) => document.getElementById(id),
                histories = {
                    cpuGraph: [[]],
                    netGraph: [[], []],
                    diskGraph: [[], []],
                };
            let previous = null,
                units = [];

            // DOM and formatting helpers.
            function text(id, v) {
                $(id).textContent = v;
            }
            function bytes(v) {
                if (v == null || !Number.isFinite(v)) return "—";
                let i = 0;
                while (v >= 1024 && i < 4) {
                    v /= 1024;
                    i++;
                }
                return v.toFixed(1) + " " + ["B", "KiB", "MiB", "GiB", "TiB"][i];
            }

            // CPU utilization from successive counter snapshots.
            function percent(a, b) {
                if (!a || !b) return null;
                let d = b.slice(0, 8).map((v, i) => v - a[i]),
                    s = d.reduce((x, y) => x + y, 0);
                return s > 0 && d.every((v) => v >= 0) ? (100 * (s - d[3] - d[4])) / s : null;
            }
            function fmt(v) {
                return v == null ? "—" : v.toFixed(1) + "%";
            }
            function bar(id, v) {
                $(id).style.width = Math.max(0, Math.min(100, v || 0)) + "%";
            }

            // Canvas rendering and bounded history.
            function graph(id, values, max) {
                let series = histories[id];
                values.forEach((v, i) => {
                    series[i].push(v);
                    if (series[i].length > 90) series[i].shift();
                });
                let c = $(id),
                    r = c.getBoundingClientRect(),
                    d = devicePixelRatio || 1;
                c.width = r.width * d;
                c.height = r.height * d;
                let x = c.getContext("2d");
                x.scale(d, d);
                let w = r.width,
                    h = r.height;
                max = max || Math.max(1, ...series.flat().filter(Number.isFinite));
                x.strokeStyle = "#34434e";
                for (let i = 0; i < 5; i++) {
                    x.beginPath();
                    x.moveTo(0, (i * h) / 4);
                    x.lineTo(w, (i * h) / 4);
                    x.stroke();
                }
                series.forEach((s, j) => {
                    x.strokeStyle = ["#f5bc65", "#83d8ed"][j];
                    x.lineWidth = 2;
                    x.beginPath();
                    let started = false;
                    s.forEach((v, i) => {
                        if (v == null) {
                            started = false;
                            return;
                        }
                        let a = (i * w) / Math.max(1, s.length - 1),
                            b = h - 3 - (v / max) * (h - 6);
                        if (started) x.lineTo(a, b);
                        else {
                            x.moveTo(a, b);
                            started = true;
                        }
                    });
                    x.stroke();
                });
            }

            // Individual processor and pressure meters.
            function meterRow(parent, label, v) {
                let box = document.createElement("div");
                box.className = "core";
                let t = document.createElement("div");
                t.textContent = label + "  " + fmt(v);
                let m = document.createElement("div");
                m.className = "meter";
                let i = document.createElement("i");
                i.style.width = Math.max(0, Math.min(100, v || 0)) + "%";
                m.append(i);
                box.append(t, m);
                parent.append(box);
            }

            // Host polling and telemetry updates.
            const samples = new Map();
            const restartWindows = new Map();
            const events = [];
            const alerts = new Map();
            let inventory = null;
            let paused = false;
            let stale = true;
            let selected = null;
            let generation = 0;
            const controllers = new Set();

            async function request(api) {
                const controller = new AbortController();
                controllers.add(controller);
                const timeout = setTimeout(() => controller.abort(), 21000);
                try {
                    const response = await fetch("?api=" + api, {
                        cache: "no-store",
                        signal: controller.signal,
                    });
                    if (!response.ok) throw Error("HTTP " + response.status);
                    return await response.json();
                } finally {
                    controllers.delete(controller);
                    clearTimeout(timeout);
                }
            }

            // A new device has no baseline. A reset on one device leaves the others usable.
            function rates(before, after, elapsed) {
                let first = 0,
                    second = 0,
                    count = 0;
                if (!before || !(elapsed > 0)) return [null, null];
                for (const [name, pair] of Object.entries(after)) {
                    const old = before[name];
                    if (!Array.isArray(old) || pair[0] < old[0] || pair[1] < old[1]) continue;
                    first += pair[0] - old[0];
                    second += pair[1] - old[1];
                    count++;
                }
                return count ? [first / elapsed, second / elapsed] : [null, null];
            }

            function updateHost(s) {
                const p = previous?.boot === s.boot ? previous : null;
                const elapsed = s.sampled - p?.sampled;
                const cpu = percent(p?.cpu.cpu, s.cpu.cpu);
                text("cpu", fmt(cpu));
                graph("cpuGraph", [cpu], 100);
                text("load", "LOAD " + s.load.split(/\s+/).slice(0, 3).join(" / "));
                const m = s.mem;
                const used = m.MemTotal - m.MemAvailable;
                const usage =
                    m.MemTotal && Number.isFinite(used) ? (100 * used) / m.MemTotal : null;
                text("ram", fmt(usage));
                bar("ramBar", usage);
                text("ramText", bytes(used) + " / " + bytes(m.MemTotal));
                const swap = m.SwapTotal - m.SwapFree;
                text("swap", "SWAP " + bytes(swap) + " / " + bytes(m.SwapTotal));
                bar("swapBar", m.SwapTotal ? (100 * swap) / m.SwapTotal : 0);
                $("cores").replaceChildren();
                for (const [name, ticks] of Object.entries(s.cpu)) {
                    if (name !== "cpu")
                        meterRow($("cores"), name.toUpperCase(), percent(p?.cpu[name], ticks));
                }
                $("psi").replaceChildren();
                for (const [key, value] of Object.entries(s.psi))
                    meterRow($("psi"), key.toUpperCase(), value);
                const net = rates(p?.interfaces, s.interfaces, elapsed);
                const disk = rates(p?.disks, s.disks, elapsed);
                text("net", "RX " + bytes(net[0]) + "/s · TX " + bytes(net[1]) + "/s");
                text("disk", "READ " + bytes(disk[0]) + "/s · WRITE " + bytes(disk[1]) + "/s");
                graph("netGraph", net);
                graph("diskGraph", disk);
                text("uptime", "UPTIME " + (s.uptime / 3600).toFixed(1) + " h");
                text("status", "Host live · " + new Date().toLocaleTimeString());
                $("status").className = "green";
                previous = s;
            }

            function recordEvent(name, message) {
                events.unshift(new Date().toLocaleTimeString() + "  " + name + "  " + message);
                if (events.length > 200) events.pop();
            }

            function trackUnit(unit, old, now) {
                unit.cpu = null;
                const sameRun =
                    old &&
                    unit.identity &&
                    unit.identity !== "[not set]" &&
                    !/^0+$/.test(unit.identity) &&
                    unit.identity === old.identity &&
                    unit.cgroup === old.cgroup;
                if (old && old.state !== unit.state)
                    recordEvent(unit.name, old.state + " → " + unit.state);
                if (old && old.identity && unit.identity && old.identity !== unit.identity) {
                    recordEvent(unit.name, "Invocation changed");
                }
                if (
                    !sameRun &&
                    old &&
                    (unit.identity !== old.identity || unit.cgroup !== old.cgroup)
                )
                    samples.delete(unit.name);
                if (
                    sameRun &&
                    old.cpuCounter != null &&
                    unit.cpuCounter != null &&
                    old.sampled != null &&
                    unit.sampled > old.sampled &&
                    unit.cpuCounter >= old.cpuCounter
                ) {
                    unit.cpu =
                        ((unit.cpuCounter - old.cpuCounter) / 1e9 / (unit.sampled - old.sampled)) *
                        100;
                }
                const points = samples.get(unit.name) || [];
                points.push({ cpu: unit.cpu, memory: unit.memory, tasks: unit.tasks });
                if (points.length > 90) points.shift();
                samples.set(unit.name, points);

                // Only observed increases of the automatic restart counter count toward an alert.
                let recent = (restartWindows.get(unit.name) || []).filter(
                    (entry) => entry.at > now - 60,
                );
                if (old?.restarts != null && unit.restarts != null) {
                    const delta = unit.restarts - old.restarts;
                    if (delta < 0) recent = [];
                    if (delta > 0) {
                        recordEvent(unit.name, "Automatic restarts +" + delta);
                        if (unit.sampled - old.sampled <= 60 && unit.sampled > old.sampled)
                            recent.push({ at: now, count: delta });
                    }
                }
                restartWindows.set(unit.name, recent);
                const count = recent.reduce((total, entry) => total + entry.count, 0);
                if (count >= 3) alerts.set(unit.name, count);
            }

            function updateUnits(data) {
                if (
                    inventory &&
                    (inventory.source !== data.source || inventory.boot !== data.boot)
                ) {
                    units = [];
                    samples.clear();
                    restartWindows.clear();
                    recordEvent("Inventory", "Source or boot changed");
                }
                const prior = new Map(units.map((unit) => [unit.name, unit]));
                const now = performance.now() / 1000;
                alerts.clear();
                for (const unit of data.units) {
                    const old = prior.get(unit.name);
                    if (
                        !old &&
                        inventory?.complete &&
                        data.complete &&
                        inventory.boot === data.boot
                    )
                        recordEvent(unit.name, "Added");
                    if (!unit.sampled) {
                        unit.cpu = null;
                        samples.delete(unit.name);
                        if (old && unit.state !== old.state)
                            recordEvent(unit.name, old.state + " → " + unit.state);
                    } else {
                        trackUnit(unit, old, now);
                    }
                    prior.delete(unit.name);
                }
                for (const name of prior.keys()) {
                    if (data.complete) recordEvent(name, "No longer listed");
                    samples.delete(name);
                    restartWindows.delete(name);
                }
                inventory = data;
                units = data.units;
                stale = false;
                $("export").disabled = !data.complete;
                text("events", "Events (" + events.length + ")");
                text("alerts", "Restart alerts (" + alerts.size + ")");
                $("alerts").className = alerts.size ? "red" : "";
                $("counts").replaceChildren();
                for (const state of ["total", "active", "failed"]) {
                    const box = document.createElement("div");
                    const value = document.createElement("b");
                    const count =
                        state === "total"
                            ? units.length
                            : units.filter((u) => u.state === state).length;
                    value.textContent = data.source === "cgroup" && state !== "total" ? "—" : count;
                    if (state === "failed" && count) value.className = "red";
                    box.append(value, state.toUpperCase());
                    $("counts").append(box);
                }
                text(
                    "unitStatus",
                    data.error || "System manager · " + new Date().toLocaleTimeString(),
                );
                const type = $("type");
                const last = type.value;
                const kinds = [...new Set(units.map(kind))].sort();
                type.replaceChildren(new Option("All types", ""));
                for (const name of kinds) type.add(new Option(name, name));
                if (kinds.includes(last)) type.value = last;
                render();
                if (selected && $("panel").open) inspect(selected);
            }

            function kind(unit) {
                return unit.name.split(".").pop();
            }

            function render() {
                const query = $("search").value.toLowerCase();
                const state = $("filter").value;
                const type = $("type").value;
                const sort = $("sort").value;
                const list = units.filter((unit) => {
                    if (state && unit.state !== state) return false;
                    if (type && kind(unit) !== type) return false;
                    return (unit.name + " " + unit.description).toLowerCase().includes(query);
                });
                list.sort((a, b) => {
                    const byName = a.name.localeCompare(b.name);
                    return sort === "name" ? byName : (b[sort] ?? -1) - (a[sort] ?? -1) || byName;
                });
                const fragment = document.createDocumentFragment();
                for (const unit of list) fragment.append(unitRow(unit));
                const active = document.activeElement?.dataset.unit;
                $("rows").replaceChildren(fragment);
                if (active)
                    Array.from($("rows").querySelectorAll("button"))
                        .find((b) => b.dataset.unit === active)
                        ?.focus({ preventScroll: true });
                text("shown", list.length + " / " + units.length);
                $("empty").hidden = list.length > 0;
                text(
                    "empty",
                    units.length
                        ? "No units match these filters."
                        : "No visible units in this inventory.",
                );
            }

            function unitRow(unit) {
                const row = document.createElement("tr");
                for (const key of [
                    "name",
                    "state",
                    "sub",
                    "cpu",
                    "memory",
                    "tasks",
                    "pid",
                    "restarts",
                    "description",
                ]) {
                    const cell = document.createElement("td");
                    cell.textContent = unit[key] ?? "—";
                    if (key === "name") {
                        const button = document.createElement("button");
                        button.className = "unit-link";
                        button.dataset.unit = unit.name;
                        button.textContent = unit.name;
                        button.onclick = () => inspect(unit.name);
                        cell.replaceChildren(button);
                    }
                    if (["cpu", "memory", "pid", "tasks", "restarts"].includes(key))
                        cell.className = "metric";
                    if (key === "memory") cell.textContent = bytes(unit.memory);
                    if (key === "state")
                        cell.className =
                            unit.state === "failed"
                                ? "red"
                                : unit.state === "active"
                                  ? "green"
                                  : "muted";
                    if (key === "restarts" && alerts.has(unit.name)) cell.classList.add("red");
                    if (key === "cpu" && unit.cpu != null) {
                        cell.textContent = fmt(unit.cpu);
                        const meter = document.createElement("span");
                        meter.className = "unit-meter";
                        const fill = document.createElement("i");
                        fill.style.width = Math.min(unit.cpu, 100) + "%";
                        meter.append(fill);
                        cell.prepend(meter);
                    }
                    row.append(cell);
                }
                return row;
            }

            function panel(title, lines, name = null) {
                selected = name;
                text("title", title);
                text("details", lines.join("\n"));
                if (!$("panel").open) $("panel").showModal();
            }

            function trend(points, key) {
                const values = points.map((point) => point[key]);
                const peak = Math.max(1, ...values.filter(Number.isFinite));
                return values
                    .map((value) =>
                        value == null ? "·" : "▁▂▃▄▅▆▇█"[Math.round((value / peak) * 7)],
                    )
                    .join("");
            }

            function inspect(name) {
                const unit = units.find((item) => item.name === name);
                if (!unit) return panel(name, ["No longer in the current inventory."]);
                const points = samples.get(name) || [];
                const lines = [
                    unit.description,
                    "",
                    unit.state + " / " + unit.sub + "   PID " + (unit.pid ?? "—"),
                    "Cgroup  " + (unit.cgroup || "—"),
                    "Invocation  " + (unit.identity || "—"),
                    "",
                    "RESOURCE HISTORY · " + points.length + " samples · independently scaled",
                    "CPU     " + fmt(unit.cpu) + "  " + trend(points, "cpu"),
                    "Memory  " + bytes(unit.memory) + "  " + trend(points, "memory"),
                    "Tasks   " + (unit.tasks ?? "—") + "  " + trend(points, "tasks"),
                ];
                if (!unit.sampled || inventory.source !== "systemd") {
                    lines.push("", "Manager properties and dependencies unavailable.");
                    return panel(name, lines, name);
                }
                const relations = [
                    "Requires",
                    "Wants",
                    "After",
                    "Before",
                    "Conflicts",
                    "Triggers",
                    "TriggeredBy",
                ];
                lines.push("", "DIRECT RELATIONSHIPS");
                for (const key of relations)
                    if (unit.properties?.[key]) lines.push(key + "  " + unit.properties[key]);
                lines.push("", "REVERSE RELATIONSHIPS");
                for (const other of units) {
                    for (const key of relations) {
                        if (other.properties?.[key]?.split(/\s+/).includes(name))
                            lines.push(other.name + "  " + key);
                    }
                }
                lines.push("", "PROPERTIES");
                for (const [key, value] of Object.entries(unit.properties || {})) {
                    if (value && !relations.includes(key)) lines.push(key + "  " + value);
                }
                panel(name, lines, name);
            }

            // Only local browser files are used. No snapshot is sent to PHP.
            const schema = "unitscope-web-3.0";
            function snapshotRows() {
                return units.map((unit) => ({
                    name: unit.name,
                    state: unit.state,
                    sub: unit.sub,
                    load: unit.load,
                    identity: unit.identity,
                    restarts: unit.restarts,
                    result: unit.properties?.Result ?? "",
                    fileState: unit.properties?.UnitFileState ?? "",
                }));
            }

            function saveSnapshot() {
                if (stale || !inventory?.complete) return;
                const payload = {
                    schema,
                    complete: true,
                    created: inventory.captured,
                    units: snapshotRows(),
                };
                const file = new Blob([JSON.stringify(payload, null, 2)], {
                    type: "application/json",
                });
                const link = document.createElement("a");
                link.href = URL.createObjectURL(file);
                link.download = "unitscope-" + Date.now() + ".json";
                link.click();
                setTimeout(() => URL.revokeObjectURL(link.href), 30000);
            }

            function compareSnapshot(data) {
                if (stale || !inventory?.complete)
                    throw Error("Comparison requires a complete systemd inventory.");
                if (data?.schema !== schema || data.complete !== true || !Array.isArray(data.units))
                    throw Error("Choose a UnitScope Web 3 snapshot.");
                const before = new Map();
                for (const row of data.units) {
                    if (
                        !row ||
                        typeof row.name !== "string" ||
                        !row.name ||
                        before.has(row.name) ||
                        !["state", "sub", "load", "identity", "result", "fileState"].every(
                            (key) => typeof row[key] === "string",
                        ) ||
                        !(row.restarts === null || Number.isFinite(row.restarts))
                    )
                        throw Error("Invalid snapshot record.");
                    before.set(row.name, row);
                }
                const changes = [];
                for (const current of snapshotRows()) {
                    const old = before.get(current.name);
                    if (!old) changes.push("+ " + current.name);
                    else
                        for (const key of Object.keys(current)) {
                            if (current[key] !== old[key])
                                changes.push(
                                    current.name +
                                        " · " +
                                        key +
                                        "  " +
                                        old[key] +
                                        " → " +
                                        current[key],
                                );
                        }
                    before.delete(current.name);
                }
                for (const name of before.keys()) changes.push("− " + name);
                return changes;
            }

            $("file").onchange = async (event) => {
                const file = event.target.files[0];
                if (!file) return;
                try {
                    if (file.size > 16777216) throw Error("Snapshot exceeds 16 MiB.");
                    const changes = compareSnapshot(JSON.parse(await file.text()));
                    panel(
                        "Snapshot comparison",
                        changes.length ? changes : ["No changes in the compared fields."],
                    );
                } catch (error) {
                    panel("Comparison unavailable", [error.message]);
                } finally {
                    event.target.value = "";
                }
            };

            $("export").onclick = saveSnapshot;
            $("compare").onclick = () => $("file").click();
            $("events").onclick = () =>
                panel("Session events", events.length ? events : ["No changes observed yet."]);
            $("alerts").onclick = () =>
                panel(
                    "Automatic restarts · 60 seconds",
                    alerts.size
                        ? [...alerts].map(([name, n]) => name + "  +" + n)
                        : ["No units with three observed restarts in 60 seconds."],
                );
            $("close").onclick = () => $("panel").close();
            $("panel").onclose = () => {
                selected = null;
            };
            $("search").oninput = render;
            $("filter").onchange = render;
            $("sort").onchange = render;
            $("type").onchange = render;

            // Keep one request per endpoint in flight. Drop outdated responses after a pause.
            async function poll(api, period, update, token) {
                const start = performance.now();
                try {
                    const data = await request(api);
                    if (token !== generation) return;
                    data.captured = new Date().toISOString();
                    update(data);
                } catch (error) {
                    if (token !== generation) return;
                    if (api === "units") {
                        stale = true;
                        $("export").disabled = true;
                        text("unitStatus", "Unit query offline · previous results may be stale");
                    } else {
                        text("status", "Host telemetry offline");
                        $("status").className = "red";
                    }
                } finally {
                    if (token === generation) {
                        const delay = period - ((performance.now() - start) % period);
                        setTimeout(() => {
                            if (token === generation) poll(api, period, update, token);
                        }, delay);
                    }
                }
            }
            function startPolling() {
                poll("host", 2000, updateHost, generation);
                poll("units", 10000, updateUnits, generation);
            }
            $("pause").onclick = () => {
                paused = !paused;
                generation++;
                for (const controller of controllers) controller.abort();
                text("pause", paused ? "Resume" : "Pause");
                text("status", paused ? "Paused" : "Connecting…");
                $("status").className = "muted";
                if (!paused) {
                    previous = null;
                    startPolling();
                }
            };
            startPolling();
        </script>
    </body>
</html>
