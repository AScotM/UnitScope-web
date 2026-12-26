<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

require __DIR__ . '/lib/host.php';
require __DIR__ . '/lib/unit_snapshot.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");

if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    switch ($_GET['api']) {
        case 'host':
            $payload = snapshot();
            break;
        case 'units':
            $payload = readUnitSnapshot();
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
        <link rel="stylesheet" href="assets/style.css?v=4.1.0" />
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
                        <small>GOTHAM / WEB 4.1.0</small>
                    </div>
                </div>
                <div class="actions">
                    <span id="status">Connecting…</span>
                    <label class="interval">Host
                        <select id="hostInterval" aria-label="Host refresh interval">
                            <option value="2000">2 s</option>
                            <option value="5000" selected>5 s</option>
                            <option value="10000">10 s</option>
                            <option value="30000">30 s</option>
                        </select>
                    </label>
                    <label class="interval">Snapshot
                        <select id="unitInterval" aria-label="Snapshot read interval">
                            <option value="10000">10 s</option>
                            <option value="20000" selected>20 s</option>
                            <option value="30000">30 s</option>
                            <option value="60000">60 s</option>
                        </select>
                    </label>
                    <button id="pause">Pause</button>
                    <button id="events">Events (0)</button>
                </div>
            </header>
            <div class="grid">
                <section class="panel">
                    <h2>CPU UTILIZATION</h2>
                    <div class="big" id="cpu">—</div>
                    <canvas id="cpuGraph"> </canvas>
                    <small id="load"> </small>
                </section>
                <section class="panel">
                    <h2>MEMORY</h2>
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
                    <h2>SYSTEMD UNITS</h2>
                    <div class="stats" id="counts"></div>
                    <p id="unitStatus"></p>
                    <small id="uptime"> </small>
                </section>
            </div>
            <section class="panel wide">
                <h2>LOGICAL PROCESSORS</h2>
                <div class="coregrid" id="cores"></div>
            </section>
            <div class="grid wide">
                <section class="panel">
                    <h2>NETWORK</h2>
                    <div id="net">—</div>
                    <canvas id="netGraph"> </canvas>
                </section>
                <section class="panel">
                    <h2>DISK I/O</h2>
                    <div id="disk">—</div>
                    <canvas id="diskGraph"> </canvas>
                </section>
                <section class="panel">
                    <h2>PRESSURE STALL · 10 S</h2>
                    <div id="psi"></div>
                </section>
            </div>
            <section class="panel wide">
                <div class="heading">
                    <h2>UNIT INVENTORY</h2>

                    <div class="actions">
                        <button id="alerts">Restart alerts (0)</button>
                        <button id="compare" disabled>Compare snapshot</button>
                        <input hidden id="file" type="file" accept=".json,application/json" />
                        <button id="export" disabled>Save snapshot</button>
                    </div>
                </div>
                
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
        <script src="assets/app.js?v=4.1.0" defer></script>
    </body>
</html>
