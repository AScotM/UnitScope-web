// SPDX-License-Identifier: GPL-3.0-or-later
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
    const element = $(id);
    const value = String(v);
    if (element.textContent !== value) element.textContent = value;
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
    if (!Array.isArray(a) || !Array.isArray(b) || a.length < 8 || b.length < 8) return null;
    let d = b.slice(0, 8).map((v, i) => v - a[i]),
        s = d.reduce((x, y) => x + y, 0);
    return s > 0 && d.every((v) => v >= 0) ? (100 * (s - d[3] - d[4])) / s : null;
}
function fmt(v) {
    return v == null ? "—" : v.toFixed(1) + "%";
}
function bar(id, v) {
    const width = Math.max(0, Math.min(100, v || 0)) + "%";
    if ($(id).style.width !== width) $(id).style.width = width;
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
        d = Math.min(2, devicePixelRatio || 1);
    const width = Math.round(r.width * d);
    const height = Math.round(r.height * d);
    if (!width || !height) return;
    if (c.width !== width) c.width = width;
    if (c.height !== height) c.height = height;
    let x = c.getContext("2d");
    x.setTransform(d, 0, 0, d, 0, 0);
    x.clearRect(0, 0, r.width, r.height);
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

// Keep existing meter nodes when the set of counters has not changed.
function renderMeters(id, entries) {
    const parent = $(id);
    const names = entries.map(([name]) => name);
    if (parent.children.length !== names.length ||
        names.some((name, index) => parent.children[index].dataset.name !== name)) {
        const fragment = document.createDocumentFragment();
        for (const name of names) {
            const box = document.createElement("div");
            box.className = "core";
            box.dataset.name = name;
            const label = document.createElement("div");
            const meter = document.createElement("div");
            meter.className = "meter";
            meter.append(document.createElement("i"));
            box.append(label, meter);
            fragment.append(box);
        }
        parent.replaceChildren(fragment);
    }
    entries.forEach(([name, value], index) => {
        const box = parent.children[index];
        const description = name + "  " + fmt(value);
        if (box.firstChild.textContent !== description) box.firstChild.textContent = description;
        const fill = box.lastChild.firstChild;
        const width = Math.max(0, Math.min(100, value || 0)) + "%";
        if (fill.style.width !== width) fill.style.width = width;
    });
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
let resetUnitBaseline = false;
const timers = new Map();
const inFlight = new Set();
const failures = new Map();

async function request(api) {
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 12000);
    try {
        const response = await fetch("?api=" + api, {
            cache: "no-store",
            signal: controller.signal,
        });
        if (!response.ok) throw Error("HTTP " + response.status);
        return await response.json();
    } finally {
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
    const cpu = percent(p?.cpu?.cpu, s.cpu?.cpu);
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
    renderMeters("cores", Object.entries(s.cpu)
        .filter(([name]) => name !== "cpu")
        .map(([name, ticks]) => [name.toUpperCase(), percent(p?.cpu?.[name], ticks)]));
    renderMeters("psi", Object.entries(s.psi).map(([key, value]) => [key.toUpperCase(), value]));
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

// Measure only a known, continuous counter identity.
function unitCpu(unit, old) {
    if (!old || !unit.counterIdentity || unit.counterIdentity !== old.counterIdentity ||
        unit.cgroup !== old.cgroup || unit.cpuCounter == null || old.cpuCounter == null ||
        unit.sampled == null || old.sampled == null || unit.sampled <= old.sampled ||
        unit.cpuCounter < old.cpuCounter) return null;
    return ((unit.cpuCounter - old.cpuCounter) / 1e9 / (unit.sampled - old.sampled)) * 100;
}

function trackUnit(unit, old, now) {
    unit.cpu = null;
    const sameRun = Boolean(old && unit.counterIdentity &&
        unit.counterIdentity === old.counterIdentity && unit.cgroup === old.cgroup);
    if (old && old.state !== unit.state)
        recordEvent(unit.name, old.state + " → " + unit.state);
    if (old && old.identity && unit.identity && old.identity !== unit.identity)
        recordEvent(unit.name, "Invocation changed");
    if (old && (old.counterIdentity !== unit.counterIdentity ||
        old.cgroup !== unit.cgroup || (sameRun && unit.cpuCounter != null && old.cpuCounter != null && unit.cpuCounter < old.cpuCounter))) {
        samples.delete(unit.name);
    }

    unit.cpu = resetUnitBaseline ? null : unitCpu(unit, old);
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
            if (!resetUnitBaseline && unit.sampled - old.sampled <= 60 && unit.sampled > old.sampled)
                recent.push({ at: now, count: delta });
        }
    }
    restartWindows.set(unit.name, recent);
    const count = recent.reduce((total, entry) => total + entry.count, 0);
    if (count >= 3) alerts.set(unit.name, count);
}

// A browser may read the same collector snapshot several times.
// Duplicate reads must not create samples, restart events or zero-rate points.
function sameSnapshot(data, prior) {
    return Boolean(data.snapshotId && prior?.snapshotId === data.snapshotId &&
        prior.boot === data.boot);
}

function showUnitStatus(data) {
    stale = Boolean(data.stale);
    $("export").disabled = stale || !data.complete || !active();
    $("compare").disabled = stale || !data.complete || !active();
    const parts = [data.error || "Collector snapshot"];
    if (Number.isFinite(data.ageSeconds)) parts.push(Math.round(data.ageSeconds) + " s old");
    if (data.snapshotId) {
        parts.push(data.queryCount + (data.queryCount === 1 ? " query" : " queries"));
        parts.push(data.durationMs + " ms");
    }
    text("unitStatus", parts.join(" · "));
    $("unitStatus").className = stale ? "red" : data.complete ? "" : "muted";
}

function updateUnits(data) {
    if (data.stale) {
        resetUnitBaseline = true;
        restartWindows.clear();
        alerts.clear();
        text("alerts", "Restart alerts (0)");
        $("alerts").className = "";
    }
    if (sameSnapshot(data, inventory)) {
        const wasStale = inventory.stale;
        inventory = data;
        showUnitStatus(data);
        if (data.stale && !wasStale) render();
        return;
    }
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
            !old && !data.stale &&
            inventory?.complete &&
            data.complete &&
            inventory.boot === data.boot
        )
            recordEvent(unit.name, "Added");
        if (data.stale) {
            unit.cpu = null;
        } else if (!unit.sampled) {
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
        if (inventory?.complete && data.complete) recordEvent(name, "No longer listed");
        samples.delete(name);
        restartWindows.delete(name);
    }
    inventory = data;
    units = data.units;
    resetUnitBaseline = Boolean(data.stale);
    showUnitStatus(data);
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
        value.textContent = data.source !== "systemd" && state !== "total" ? "—" : count;
        if (state === "failed" && count) value.className = "red";
        box.append(value, state.toUpperCase());
        $("counts").append(box);
    }
    const type = $("type");
    const last = type.value;
    const kinds = [...new Set(units.map(kind))].sort();
    if (Array.from(type.options).slice(1).map((option) => option.value).join(",") !== kinds.join(",")) {
        type.replaceChildren(new Option("All types", ""));
        for (const name of kinds) type.add(new Option(name, name));
        if (kinds.includes(last)) type.value = last;
    }
    render();
    if (selected && $("panel").open) inspect(selected);
}

function kind(unit) {
    return unit.name.split(".").pop();
}

// Reuse rows and update only changed cells. Move nodes only when order changes.
const rowCache = new Map();
const rowKeys = ["name", "state", "sub", "cpu", "memory", "tasks", "pid", "restarts", "description"];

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

    const body = $("rows");
    const present = new Set(list.map((unit) => unit.name));
    const active = document.activeElement?.dataset.unit;
    for (const [name, entry] of rowCache) {
        if (!present.has(name)) {
            entry.row.remove();
            rowCache.delete(name);
        }
    }

    let cursor = body.firstElementChild;
    for (const unit of list) {
        let entry = rowCache.get(unit.name);
        if (!entry) {
            entry = createUnitRow(unit.name);
            rowCache.set(unit.name, entry);
        }
        updateUnitRow(entry, unit);
        if (entry.row === cursor) {
            cursor = cursor.nextElementSibling;
        } else {
            body.insertBefore(entry.row, cursor);
        }
    }
    // A changed sort order can move the focused node; restore focus if necessary.
    if (active && document.activeElement?.dataset.unit !== active)
        rowCache.get(active)?.button.focus({ preventScroll: true });

    text("shown", list.length + " / " + units.length);
    $("empty").hidden = list.length > 0;
    text("empty", units.length ? "No units match these filters." : "No visible units in this inventory.");
}

function createUnitRow(name) {
    const row = document.createElement("tr");
    const cells = new Map();
    const button = document.createElement("button");
    button.className = "unit-link";
    button.dataset.unit = name;
    button.textContent = name;
    button.onclick = () => inspect(name);

    for (const key of rowKeys) {
        const cell = document.createElement("td");
        if (["cpu", "memory", "pid", "tasks", "restarts"].includes(key))
            cell.className = "metric";
        if (key === "name") cell.append(button);
        cells.set(key, cell);
        row.append(cell);
    }
    return { row, cells, button, values: new Map(), alerted: null };
}

function updateUnitRow(entry, unit) {
    for (const key of rowKeys) {
        if (key === "name") continue;
        const value = unit[key] ?? null;
        if (entry.values.has(key) && entry.values.get(key) === value) continue;
        entry.values.set(key, value);
        const cell = entry.cells.get(key);
        cell.textContent = value ?? "—";
        if (key === "memory") cell.textContent = bytes(value);
        if (key === "state")
            cell.className = value === "failed" ? "red" : value === "active" ? "green" : "muted";
        if (key === "cpu" && value != null) {
            cell.textContent = fmt(value);
            const meter = document.createElement("span");
            meter.className = "unit-meter";
            const fill = document.createElement("i");
            fill.style.width = Math.min(value, 100) + "%";
            meter.append(fill);
            cell.prepend(meter);
        }
    }
    const alerted = alerts.has(unit.name);
    if (entry.alerted !== alerted) {
        entry.cells.get("restarts").classList.toggle("red", alerted);
        entry.alerted = alerted;
    }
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
    if (stale || !inventory?.complete || !active()) return;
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
    if (stale || !inventory?.complete || !active())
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

// Schedule the next poll only after its predecessor finishes plus an interval.
// Hidden tabs and manual pause stop scheduling, without piling up PHP workers.
// In-flight responses from a prior generation are ignored.
const streams = {
    host: { interval: "hostInterval", update: updateHost },
    units: { interval: "unitInterval", update: updateUnits },
};

function active() {
    return !paused && !document.hidden;
}

function interval(api) {
    return Number($(streams[api].interval).value);
}

function schedule(api, delay) {
    clearTimeout(timers.get(api));
    if (!active()) return;
    const token = generation;
    timers.set(api, setTimeout(() => {
        timers.delete(api);
        if (token === generation) poll(api);
    }, delay));
}

async function poll(api) {
    if (!active() || inFlight.has(api)) return;
    const token = generation;
    inFlight.add(api);
    try {
        const data = await request(api);
        if (token !== generation) return;
        streams[api].update(data);
        failures.set(api, 0);
    } catch (error) {
        if (token !== generation) return;
        failures.set(api, Math.min(3, (failures.get(api) || 0) + 1));
        if (api === "units") {
            stale = true;
            resetUnitBaseline = true;
            $("export").disabled = true;
            $("compare").disabled = true;
            text("unitStatus", "Snapshot endpoint offline · previous results may be stale");
        } else {
            previous = null;
            text("status", "Host telemetry offline");
            $("status").className = "red";
        }
    } finally {
        inFlight.delete(api);
        if (active()) {
            const delay = token === generation
                ? Math.min(120000, interval(api) * 2 ** (failures.get(api) || 0))
                : 0;
            schedule(api, delay);
        }
    }
}

function syncPolling() {
    generation++;
    for (const timer of timers.values()) clearTimeout(timer);
    timers.clear();
    failures.clear();
    if (!active()) {
        const status = paused ? "Paused" : "Tab hidden";
        text("status", status);
        text("unitStatus", status + " · last inventory retained");
        $("export").disabled = true;
        $("compare").disabled = true;
        $("status").className = "muted";
        return;
    }
    previous = null;
    resetUnitBaseline = true;
    restartWindows.clear();
    stale = true;
    $("export").disabled = true;
    $("compare").disabled = true;
    text("status", "Connecting…");
    text("unitStatus", "Refreshing inventory…");
    $("status").className = "muted";
    for (const api of Object.keys(streams)) {
        if (!inFlight.has(api)) schedule(api, 0);
    }
}

$("pause").onclick = () => {
    paused = !paused;
    text("pause", paused ? "Resume" : "Pause");
    syncPolling();
};
for (const [api, stream] of Object.entries(streams)) {
    $(stream.interval).onchange = () => {
        failures.delete(api);
        if (!inFlight.has(api)) schedule(api, interval(api));
    };
}
document.addEventListener("visibilitychange", syncPolling);
syncPolling();
