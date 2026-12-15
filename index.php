<?php
// SPDX-License-Identifier: GPL-3.0-or-later
// UnitScope Web — read-only Linux telemetry observatory.
function readText($path)
{
    return @file_get_contents($path) ?: '';
}

// Parse named counters from procfs.
function counters($path, $pattern)
{
    $result = [];
    foreach (explode("\n", readText($path)) as $line) {
        if (preg_match($pattern, $line, $m)) $result[$m[1]] = array_map('floatval', preg_split('/\s+/', trim($m[2])));
    }
    return $result;
}

// Collect host telemetry.
function snapshot()
{
    $mem = [];
    preg_match_all('/^(\w+):\s+(\d+)/m', readText('/proc/meminfo'), $matches, PREG_SET_ORDER);
    foreach ($matches as $m) $mem[$m[1]] = (int)$m[2] * 1024;
    $net = counters('/proc/net/dev', '/^\s*([^: ]+):\s*(.*)$/');
    $rx = $tx = 0;
    foreach ($net as $name => $v) {
        if ($name !== 'lo') {
            $rx += $v[0] ?? 0;
            $tx += $v[8] ?? 0;
        }
    }
    $r = $w = 0;
    foreach (explode("\n", readText('/proc/diskstats')) as $line) {
        $v = preg_split('/\s+/', trim($line));
        if (count($v) < 14 || !file_exists('/sys/block/'.$v[2]) || preg_match('/^(loop|ram|dm-)/', $v[2])) continue;
        $r += (float)$v[5]*512;
        $w += (float)$v[9]*512;
    }
    $psi = [];
    foreach (['cpu','memory','io'] as $name) {
        $psi[$name] = preg_match('/some avg10=([\d.]+)/', readText('/proc/pressure/'.$name), $m) ? (float)$m[1] : null;
    }
    return [
        'time' => microtime(true),
        'cpu' => counters('/proc/stat','/^(cpu\d*)\s+(.*)$/'),
        'mem' => $mem,
        'rx' => $rx,
        'tx' => $tx,
        'read' => $r,
        'write' => $w,
        'psi' => $psi,
        'load' => trim(readText('/proc/loadavg')),
        'uptime' => (float)readText('/proc/uptime'),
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
    exec($command . ' 2>&1', $lines, $status);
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
            'memory' => ctype_digit($memory) ? (float)$memory : null,
            'tasks' => ctype_digit($tasks) ? (float)$tasks : null,
            'pid' => null,
            'restarts' => null,
            'identity' => $inode ? 'cgroup:' . $inode : '',
            'cgroup' => $group,
            'sampled' => hrtime(true) / 1e9,
        ];
    }
    return $units;
}

function units()
{
    $options = ['list-units', '--all', '--plain', '--no-legend', '--no-pager', '--full'];
    [$lines, $status, $message] = managerQuery($options);
    if ($status !== 0) {
        return [
            'units' => cgroupInventory(),
            'source' => 'cgroup',
            'error' => 'Manager unavailable (' . $status . '): ' . $message . ' | cgroup v2 fallback; states unknown',
        ];
    }
    $units = [];
    foreach ($lines as $line) {
        $p = preg_split('/\s+/', trim($line), 5);
        if (count($p) >= 4 && preg_match('/\.[a-z]+$/D', $p[0])) {
            $units[] = [
                'name' => $p[0], 'load' => $p[1], 'state' => $p[2],
                'sub' => $p[3], 'description' => $p[4] ?? '',
            ];
        }
    }
    $errors = [];
    $details = [];
    $properties = 'Id,InvocationID,ControlGroup,CPUUsageNSec,MemoryCurrent,TasksCurrent,MainPID,NRestarts';
    foreach (array_chunk(array_column($units, 'name'), 64) as $batch) {
        [$output, $code, $error] = managerQuery(array_merge(
            ['show', '--all', '--no-pager', '--property=' . $properties, '--'], $batch
        ));
        if ($code !== 0) {
            $errors[] = 'Resource query incomplete: ' . $error;
        }
        foreach (preg_split('/\n\s*\n/', implode("\n", $output)) as $block) {
            $record = [];
            foreach (explode("\n", $block) as $line) {
                $pair = explode('=', $line, 2);
                if (count($pair) === 2) {
                    $record[$pair[0]] = $pair[1];
                }
            }
            if (isset($record['Id'])) {
                $record['sampled'] = hrtime(true) / 1e9;
                $details[$record['Id']] = $record;
            }
        }
    }
    foreach ($units as &$unit) {
        $record = $details[$unit['name']] ?? [];
        foreach (['CPUUsageNSec'=>'cpuCounter', 'MemoryCurrent'=>'memory', 'TasksCurrent'=>'tasks', 'MainPID'=>'pid', 'NRestarts'=>'restarts'] as $property => $key) {
            $value = $record[$property] ?? '';
            $unit[$key] = ctype_digit($value) && strlen($value) < 20 ? (float)$value : null;
        }
        $unit['identity'] = $record['InvocationID'] ?? '';
        $unit['cgroup'] = $record['ControlGroup'] ?? '';
        $unit['sampled'] = $record['sampled'] ?? null;
    }
    unset($unit);
    return ['units' => $units, 'source' => 'systemd', 'error' => $errors ? implode('; ', array_unique($errors)) : null];
}
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($_GET['api']==='units' ? units() : snapshot(), JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
 <head>
  <meta charset="utf-8"/>
  <meta content="width=device-width, initial-scale=1" name="viewport"/>
  <title>
   UnitScope // Gotham
  </title>
  <style>
   
:root {
    color-scheme: dark;
    --bg: #0b1016;
    --panel: #111a23;
    --line: #34434e;
    --amber: #f5bc65;
    --ice: #83d8ed;
    --muted: #9aaebc;
    --red: #ff6677;
    --green: #80d9ac
}
* {
    box-sizing: border-box
}
body {
    margin: 0;
    background: radial-gradient(ellipse at top,#202a35,transparent 55%),repeating-linear-gradient(90deg,transparent 0 39px,#ffffff05 40px),var(--bg);
    color: #e2eaf0;
    font: 14px ui-monospace,monospace
}
main {
    max-width: 1600px;
    margin: auto;
    padding: 22px
}
header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-bottom: 2px solid var(--amber);
    padding-bottom: 14px;
    margin-bottom: 18px
}
h1 {
    font-size: 25px;
    letter-spacing: 4px;
    margin: 0;
    color: var(--amber)
}
small,.muted {
    color: var(--muted)
}
.grid {
    display: grid;
    grid-template-columns: repeat(auto-fit,minmax(280px,1fr));
    gap: 14px
}
.panel {
    background: linear-gradient(145deg,#17232e,var(--panel));
    border: 1px solid var(--line);
    border-top: 2px solid #71808b;
    padding: 16px;
    min-width: 0;
    box-shadow: 0 8px 20px #0005
}
h2 {
    font-size: 12px;
    letter-spacing: 2px;
    color: var(--amber);
    margin: 0 0 14px
}
.big {
    font-size: 30px;
    color: var(--ice);
    font-weight: bold
}
.meter {
    height: 12px;
    background: #27343e;
    margin: 8px 0;
    overflow: hidden
}
.meter i {
    display: block;
    height: 100%;
    background: repeating-linear-gradient(90deg,var(--amber) 0 7px,transparent 7px 9px);
    transition: width .4s
}
.coregrid {
    display: grid;
    grid-template-columns: repeat(auto-fit,minmax(105px,1fr));
    gap: 8px
}
.core {
    padding: 8px;
    background: #0b121a;
    border: 1px solid var(--line)
}
canvas {
    width: 100%;
    height: 130px;
    display: block
}
.wide {
    margin-top: 14px
}
.stats {
    display: flex;
    gap: 20px;
    flex-wrap: wrap
}
.stats b {
    font-size: 24px;
    display: block
}
.red {
    color: var(--red)
}
.green {
    color: var(--green)
}
input,select {
    background: #0b121a;
    color: inherit;
    border: 1px solid var(--line);
    padding: 10px;
    font: inherit
}
table {
    width: 100%;
    border-collapse: collapse;
    text-align: left
}
th,td {
    padding: 9px;
    border-bottom: 1px solid #28343e;
    overflow-wrap: anywhere
}
th {
    color: var(--amber);
    position: sticky;
    top: 0;
    background: #17232e
}
.scroll {
    max-height: 520px;
    overflow: auto
}
tr:hover {
    background: #243441
}
.toolbar {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin-bottom: 12px
}
footer {
    margin-top: 18px;
    color: var(--muted)
}
@media(max-width:600px) {
    main {
        padding: 10px
    }
    h1 {
        font-size: 18px
    }
    td,th {
        padding: 5px
    }
}

  /* Flat operations console: compact telemetry above the unit matrix. */
body { background: #101419; }
main { max-width: none; padding: 14px 20px; }
header { margin-bottom: 8px; padding-bottom: 8px; }
.grid { grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 0; }
.panel { background: transparent; border: 0; border-bottom: 1px solid var(--line); box-shadow: none; padding: 10px 12px; }
.grid .panel { border-right: 1px solid var(--line); }
.wide { margin-top: 0; }
h2 { margin-bottom: 6px; }
.big { font-size: 22px; }
canvas { height: 58px; }
.core { background: transparent; border: 0; padding: 2px 6px; }
.meter { height: 7px; margin: 4px 0; }
.scroll { max-height: 65vh; }
th, td { padding: 5px 8px; }
th { background: #202831; }
td.metric { text-align: right; white-space: nowrap; }
tr:nth-child(even) { background: #ffffff04; }
.unit-meter { display: inline-block; width: 42px; height: 5px; background: #303941; margin-right: 7px; vertical-align: middle; }
.unit-meter i { display: block; height: 100%; background: var(--amber); }
</style>
 </head>
 <body>
  <main>
   <header>
    <div>
     <h1>
      ◈ UNITSCOPE
     </h1>
     <small>
      GOTHAM // LINUX RUNTIME OBSERVATORY
     </small>
    </div>
    <div class="muted" id="status">
     CONNECTING
    </div>
   </header>
   <div class="grid">
    <section class="panel">
     <h2>
      01 / PROCESSOR SIGNAL
     </h2>
     <div class="big" id="cpu">
      —
     </div>
     <canvas id="cpuGraph">
     </canvas>
     <small id="load">
     </small>
    </section>
    <section class="panel">
     <h2>
      02 / MEMORY RESERVOIR
     </h2>
     <div class="big" id="ram">
      —
     </div>
     <div class="meter">
      <i id="ramBar">
      </i>
     </div>
     <div id="ramText">
     </div>
     <p id="swap">
     </p>
     <div class="meter">
      <i id="swapBar">
      </i>
     </div>
    </section>
    <section class="panel">
     <h2>
      03 / SYSTEMD COMMAND
     </h2>
     <div class="stats" id="counts">
     </div>
     <p id="unitStatus">
     </p>
     <small id="uptime">
     </small>
    </section>
   </div>
   <section class="panel wide">
    <h2>
     04 / LOGICAL PROCESSOR ARRAY
    </h2>
    <div class="coregrid" id="cores">
    </div>
   </section>
   <div class="grid wide">
    <section class="panel">
     <h2>
      05 / NETWORK SIGNAL BUS
     </h2>
     <div id="net">
      —
     </div>
     <canvas id="netGraph">
     </canvas>
    </section>
    <section class="panel">
     <h2>
      06 / STORAGE SIGNAL BUS
     </h2>
     <div id="disk">
      —
     </div>
     <canvas id="diskGraph">
     </canvas>
    </section>
    <section class="panel">
     <h2>
      07 / PRESSURE STALL // AVG10
     </h2>
     <div id="psi">
     </div>
    </section>
   </div>
   <section class="panel wide">
    <h2>
     08 / SYSTEMD UNIT MATRIX
    </h2>
    <div class="toolbar">
     <input id="search" placeholder="Filter units…"/>
     <select id="filter">
      <option value="">
       All states
      </option>
      <option>
       active
      </option>
      <option>
       inactive
      </option>
      <option>
       failed
      </option>
      <option>
       activating
      </option>
     </select>
     <select id="sort">
      <option value="cpu">CPU activity</option>
      <option value="memory">Memory</option>
      <option value="tasks">Tasks</option>
      <option value="restarts">Restarts</option>
      <option value="name">Unit name</option>
     </select>
     <span id="shown">
     </span>
    </div>
    <div class="scroll">
     <table>
      <thead>
       <tr>
        <th>
         UNIT
        </th>
        <th>
         STATE
        </th>
        <th>
         SUBSTATE
        </th>
        <th>
         CPU %
        </th><th>MEMORY</th><th>TASKS</th><th>PID</th><th>RST</th><th>DESCRIPTION
        </th>
       </tr>
      </thead>
      <tbody id="rows">
      </tbody>
     </table>
    </div>
   </section>
   <footer>
    CPU % = one logical CPU; slices include descendants; — = unavailable or awaiting sample. // READ ONLY // LOCAL LINUX TELEMETRY // GPL-3.0-or-later
   </footer>
  </main>
  <script>
   
'use strict';
const $=id=>document.getElementById(id), histories= {
    cpuGraph:[[]],netGraph:[[],[]],diskGraph:[[],[]]
};
let previous=null, units=[];

// DOM and formatting helpers.
function text(id,v) {
    $(id).textContent=v
}
function bytes(v) {
    if(v==null||!Number.isFinite(v))return '—';
    let i=0;
    while(v>=1024&&i<4) {
        v/=1024;
        i++
    }
    return v.toFixed(1)+' '+['B','KiB','MiB','GiB','TiB'][i]
}

// CPU utilization from successive counter snapshots.
function percent(a,b) {
    if(!a||!b)return null;
    let d=b.slice(0,8).map((v,i)=>v-a[i]),s=d.reduce((x,y)=>x+y,0);
    return s>0&&d.every(v=>v>=0)?100*(s-d[3]-d[4])/s:null
}
function fmt(v) {
    return v==null?'—':v.toFixed(1)+'%'
}
function bar(id,v) {
    $(id).style.width=Math.max(0,Math.min(100,v||0))+'%'
}

// Canvas rendering and bounded history.
function graph(id,values,max) {
    let series=histories[id];
    values.forEach((v,i)=> {
        series[i].push(v);
        if(series[i].length>90)series[i].shift()
    });
    let c=$(id),r=c.getBoundingClientRect(),d=devicePixelRatio||1;
    c.width=r.width*d;
    c.height=r.height*d;
    let x=c.getContext('2d');
    x.scale(d,d);
    let w=r.width,h=r.height;
    max=max||Math.max(1,...series.flat().filter(Number.isFinite));
    x.strokeStyle='#34434e';
    for(let i=0;
    i<5;
    i++) {
        x.beginPath();
        x.moveTo(0,i*h/4);
        x.lineTo(w,i*h/4);
        x.stroke()
    }
    series.forEach((s,j)=> {
        x.strokeStyle=['#f5bc65','#83d8ed'][j];
        x.lineWidth=2;
        x.beginPath();
        let started=false;
        s.forEach((v,i)=> {
            if(v==null) {
                started=false;
                return
            }
            let a=i*w/89,b=h-3-v/max*(h-6);
            if(started)x.lineTo(a,b);
            else {
                x.moveTo(a,b);
                started=true
            }
        });
        x.stroke()
    })
}

// Individual processor and pressure meters.
function meterRow(parent,label,v) {
    let box=document.createElement('div');
    box.className='core';
    let t=document.createElement('div');
    t.textContent=label+'  '+fmt(v);
    let m=document.createElement('div');
    m.className='meter';
    let i=document.createElement('i');
    i.style.width=Math.max(0,Math.min(100,v||0))+'%';
    m.append(i);
    box.append(t,m);
    parent.append(box)
}

// Host polling and telemetry updates.
async function telemetry() {
    try {
        let res=await fetch('?api=host', {
            cache:'no-store'
        });
        if(!res.ok)throw Error(res.status);
        let s=await res.json(),p=previous, cpu=percent(p?.cpu.cpu,s.cpu.cpu);
        text('cpu',fmt(cpu));
        graph('cpuGraph',[cpu],100);
        text('load','LOAD '+s.load.split(' ').slice(0,3).join(' / '));
        let m=s.mem,total=m.MemTotal,used=total-m.MemAvailable,mp=total?100*used/total:null;
        text('ram',fmt(mp));
        bar('ramBar',mp);
        text('ramText',bytes(used)+' / '+bytes(total));
        let sw=m.SwapTotal-m.SwapFree;
        text('swap','SWAP '+bytes(sw)+' / '+bytes(m.SwapTotal));
        bar('swapBar',m.SwapTotal?100*sw/m.SwapTotal:0);
        $('cores').replaceChildren();
        Object.keys(s.cpu).filter(k=>k!=='cpu').forEach(k=>meterRow($('cores'),k.toUpperCase(),percent(p?.cpu[k],s.cpu[k])));
        $('psi').replaceChildren();
        Object.entries(s.psi).forEach(([k,v])=>meterRow($('psi'),k.toUpperCase(),v));
        let rate=k=>p&&s.time>p.time&&s[k]>=p[k]?(s[k]-p[k])/(s.time-p.time):null;
        let n=[rate('rx'),rate('tx')],b=[rate('read'),rate('write')];
        text('net','RX '+bytes(n[0])+'/s · TX '+bytes(n[1])+'/s');
        text('disk','READ '+bytes(b[0])+'/s · WRITE '+bytes(b[1])+'/s');
        graph('netGraph',n);
        graph('diskGraph',b);
        text('uptime','UPTIME '+(s.uptime/3600).toFixed(1)+' h');
        text('status','LIVE // '+new Date().toLocaleTimeString());
        previous=s
    }
    catch(e) {
        text('status','TELEMETRY OFFLINE')
    }
    finally {
        setTimeout(telemetry,2000)
    }
}

// Filter and render the unit matrix.
function render() {
    let q=$('search').value.toLowerCase(),f=$('filter').value, list=units.filter(u=>(!f||u.state===f||u.state==='unknown')&&(u.name+' '+u.description).toLowerCase().includes(q));
    const sort = $('sort').value;
    list.sort((a, b) => {
        if (sort === 'name') return a.name.localeCompare(b.name);
        return (b[sort] ?? -1) - (a[sort] ?? -1) || a.name.localeCompare(b.name);
    });
    $('rows').replaceChildren();
    let frag=document.createDocumentFragment();
    for(let u of list) {
        let tr=document.createElement('tr');
        for(let k of ['name','state','sub','cpu','memory','tasks','pid','restarts','description']) {
            let td=document.createElement('td');
            td.textContent = u[k] ?? '—';
            if (k === 'memory') td.textContent = bytes(u[k]);
            if (['cpu','memory','tasks','pid','restarts'].includes(k)) td.className = 'metric';
            if (k === 'cpu' && u.cpu != null) {
                td.textContent = fmt(u.cpu);
                const meter = document.createElement('span');
                meter.className = 'unit-meter';
                const fill = document.createElement('i');
                fill.style.width = Math.min(100, u.cpu) + '%';
                meter.append(fill);
                td.prepend(meter);
            }
            if(k==='state')td.className=u.state==='failed'?'red':u.state==='active'?'green':'muted';
            tr.append(td)
        }
        frag.append(tr)
    }
    $('rows').append(frag);
    text('shown',list.length+' / '+units.length)
}

// Systemd inventory polling.
async function refreshUnits() {
    try {
        let r=await fetch('?api=units', {
            cache:'no-store'
        });
        if(!r.ok)throw Error(r.status);
        let s=await r.json();
        const old = new Map(units.map(unit => [unit.name, unit]));
        units = s.units.map(unit => {
            const prior = old.get(unit.name);
            unit.cpu = null;
            if (prior && unit.identity && unit.identity === prior.identity &&
                unit.cgroup === prior.cgroup && unit.cpuCounter != null &&
                prior.cpuCounter != null && unit.sampled > prior.sampled &&
                unit.cpuCounter >= prior.cpuCounter) {
                unit.cpu = (unit.cpuCounter - prior.cpuCounter) / 1e9 /
                    (unit.sampled - prior.sampled) * 100;
            }
            return unit;
        });
        $('counts').replaceChildren();
        for(let [label,value] of [['TOTAL',units.length],['ACTIVE',units.filter(u=>u.state==='active').length],['FAILED',units.filter(u=>u.state==='failed').length]]) {
            let div=document.createElement('div'),b=document.createElement('b');
            b.textContent = s.source === 'cgroup' && label !== 'TOTAL' ? '—' : value;
            if(label==='FAILED'&&value)b.className='red';
            div.append(b,label);
            $('counts').append(div)
        }
        text('unitStatus',s.error||'Manager query successful');
        render()
    }
    catch(e) {
        text('unitStatus','Unit query offline')
    }
    finally {
        setTimeout(refreshUnits,10000)
    }
}
$('search').addEventListener('input',render);
$('filter').addEventListener('change',render);
$('sort').addEventListener('change',render);
telemetry();
refreshUnits();

  </script>
 </body>
</html>
