<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

function readText($path)
{
    $contents = @file_get_contents($path);
    return $contents === false ? '' : $contents;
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
    preg_match_all('/^(\w+):[ \t]+(\d+)[ \t]+kB$/m', readText('/proc/meminfo'), $matches, PREG_SET_ORDER);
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

