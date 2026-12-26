// SPDX-License-Identifier: GPL-3.0-or-later
// Dependency-free JavaScript regression tests with a small DOM/timer fixture.
const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const source = fs.readFileSync(path.join(__dirname, "../assets/app.js"), "utf8");

function fixture() {
    const nodes = new Map();
    const pending = new Map();
    const events = new Map();
    let nextTimer = 0;
    function element(id) {
        if (!nodes.has(id)) nodes.set(id, {
            textContent: "", className: "", disabled: false,
            value: id === "hostInterval" ? "5000" : id === "unitInterval" ? "20000" : "",
        });
        return nodes.get(id);
    }
    const document = {
        hidden: false,
        getElementById: element,
        addEventListener(name, callback) { events.set(name, callback); },
    };
    const context = vm.createContext({
        document, console, performance, AbortController,
        setTimeout(callback, delay) {
            const id = ++nextTimer;
            pending.set(id, { callback, delay });
            return id;
        },
        clearTimeout(id) { pending.delete(id); },
        fetch: () => { throw Error("Unexpected request"); },
    });
    vm.runInContext(source, context);
    const run = (expression) => vm.runInContext(expression, context);
    return { run, context, pending, document, element, events };
}

test("CPU rates ignore reset, missing, and unknown counter identities", () => {
    const { run } = fixture();
    assert.equal(run(`unitCpu(
        {counterIdentity: "cgroup:1", cgroup: "/x.slice", cpuCounter: 5e9, sampled: 4},
        {counterIdentity: "cgroup:1", cgroup: "/x.slice", cpuCounter: 1e9, sampled: 2}
    )`), 200);
    assert.equal(run(`unitCpu(
        {counterIdentity: "cgroup:2", cgroup: "/x.slice", cpuCounter: 5e9, sampled: 4},
        {counterIdentity: "cgroup:1", cgroup: "/x.slice", cpuCounter: 1e9, sampled: 2}
    )`), null);
    assert.equal(run(`unitCpu(
        {counterIdentity: "x", cgroup: "/a", cpuCounter: 1, sampled: 4},
        {counterIdentity: "x", cgroup: "/a", cpuCounter: 5, sampled: 2}
    )`), null);
    assert.equal(run(`unitCpu(
        {counterIdentity: "x", cgroup: "/a", cpuCounter: null, sampled: 4},
        {counterIdentity: "x", cgroup: "/a", cpuCounter: 5, sampled: 2}
    )`), null);
    assert.equal(run(`unitCpu({counterIdentity: ""}, {counterIdentity: ""})`), null);
});

test("host rate calculations reject counter resets and new devices", () => {
    const { run } = fixture();
    assert.equal(run("percent([0,0,0,0,0,0,0,0], [10,0,0,30,0,0,0,0])"), 25);
    assert.equal(run("percent([10,0,0,0,0,0,0,0], [5,0,0,30,0,0,0,0])"), null);
    assert.equal(run("percent([], [])"), null);
    assert.equal(run('JSON.stringify(rates({a:[10,20],b:[30,40]}, {a:[20,40],b:[1,1],c:[999,999]}, 2))'), "[5,10]");
});

test("pause and visibility clear pending poll timers", () => {
    const { run, document, element, events, pending } = fixture();
    assert.equal(run('interval("host")'), 5000);
    assert.equal(run('interval("units")'), 20000);
    assert.equal(pending.size, 2);
    element("pause").onclick();
    assert.equal(pending.size, 0);
    assert.equal(element("status").textContent, "Paused");
    element("pause").onclick();
    assert.equal(pending.size, 2);
    document.hidden = true;
    events.get("visibilitychange")();
    assert.equal(pending.size, 0);
    assert.equal(element("status").textContent, "Tab hidden");
    document.hidden = false;
    events.get("visibilitychange")();
    assert.equal(pending.size, 2);
    assert.equal(run("resetUnitBaseline"), true);
});

test("one request per stream; stale generations are ignored", async () => {
    const { run, context, element, pending } = fixture();
    let calls = 0;
    let resolve;
    context.fetch = () => {
        calls++;
        return new Promise((done) => { resolve = done; });
    };
    const result = run('poll("units")');
    await run('poll("units")');
    assert.equal(calls, 1);
    element("pause").onclick();
    element("pause").onclick();
    await run('poll("units")');
    assert.equal(calls, 1);
    resolve({ ok: true, json: async () => ({}) });
    await result;
    assert.equal(run('inFlight.size'), 0);
    assert.equal(run('inventory'), null);
    assert.equal(pending.size, 2);
});

test("transport failure backs off and marks inventory stale", async () => {
    const { run, element, pending } = fixture();
    await run('poll("units")');
    assert.equal(run('failures.get("units")'), 1);
    assert.equal(element("export").disabled, true);
    assert.equal(element("compare").disabled, true);
    assert.match(element("unitStatus").textContent, /offline/);
    assert.ok([...pending.values()].some((timer) => timer.delay === 40000));
});

test("snapshot comparison accepts compatible v3 data and rejects incomplete inventory", () => {
    const { run } = fixture();
    run(`inventory = {complete:true}; stale = false;
        units = [{name:"demo.service", state:"active", sub:"running", load:"loaded",
          identity:"", restarts:0, properties:{}}];`);
    assert.equal(run(`JSON.stringify(compareSnapshot({
        schema:"unitscope-web-3.0", complete:true, units:snapshotRows()
    }))`), "[]");
    assert.match(run(`JSON.stringify(compareSnapshot({
        schema:"unitscope-web-3.0", complete:true, units:[]
    }))`), /demo.service/);
    run("inventory.complete = false");
    assert.throws(() => run("compareSnapshot({})"), /complete systemd inventory/);
});

test("inventory reorders rows without replacing them and removes filtered rows", () => {
    const { run, document, element } = fixture();
    function node(tag) {
        const n = {
            tag, children: [], parent: null, dataset: {}, style: {}, textContent: "",
            classList: { toggle() {} },
            append(...items) { for (const item of items) this.insertBefore(item, null); },
            prepend(item) { this.insertBefore(item, this.firstElementChild); },
            insertBefore(item, cursor) {
                if (item === cursor) return;
                item.remove();
                const index = cursor ? this.children.indexOf(cursor) : this.children.length;
                assert.ok(index >= 0);
                this.children.splice(index, 0, item);
                item.parent = this;
            },
            remove() {
                if (!this.parent) return;
                this.parent.children.splice(this.parent.children.indexOf(this), 1);
                this.parent = null;
            },
            focus() { document.activeElement = this; },
            get firstElementChild() { return this.children[0] || null; },
            get nextElementSibling() {
                return this.parent?.children[this.parent.children.indexOf(this) + 1] || null;
            },
        };
        return n;
    }
    const original = document.getElementById;
    const body = node("tbody");
    document.getElementById = (id) => id === "rows" ? body : original(id);
    document.createElement = node;
    element("sort").value = "name";
    run(`units = [
        {name:"a.service", description:"A", state:"active", memory:10, cpu:null},
        {name:"b.service", description:"B", state:"active", memory:20, cpu:null}
    ]; render();`);
    const first = body.children[0];
    const second = body.children[1];
    assert.equal(body.children.length, 2);
    element("sort").value = "memory";
    run("render()");
    assert.equal(body.children[0], second);
    assert.equal(body.children[1], first);
    run('units[0].memory = 30; render();');
    assert.equal(body.children[0], first);
    assert.equal(body.children[1], second);
    element("search").value = "a.service";
    run("render()");
    assert.equal(body.children.length, 1);
    assert.equal(body.children[0], first);
});

test("repeated collector snapshots do not append duplicate history or events", () => {
    const { run, element } = fixture();
    run(`inventory = {snapshotId:"abc", boot:"boot", source:"systemd", complete:true, stale:false};
        units = [{name:"demo.service", cpu:20}];
        samples.set("demo.service", [{cpu:20}]);
        events.push("previous event");`);
    run(`updateUnits({snapshotId:"abc", boot:"boot", source:"systemd", complete:true,
        stale:false, ageSeconds:4, queryCount:2, durationMs:10, units:[]})`);
    assert.equal(run('samples.get("demo.service").length'), 1);
    assert.equal(run("events.length"), 1);
    assert.equal(run("units.length"), 1);
    assert.equal(run("units[0].cpu"), 20);
    assert.equal(element("export").disabled, false);
    assert.match(element("unitStatus").textContent, /4 s old/);
    run("render = () => {}");
    run(`updateUnits({snapshotId:"abc", boot:"boot", source:"systemd", complete:false,
        stale:true, ageSeconds:71, error:"Collector snapshot is stale", queryCount:2, durationMs:10, units:[]})`);
    assert.equal(element("export").disabled, true);
    assert.equal(element("compare").disabled, true);
    assert.equal(run("resetUnitBaseline"), true);
    assert.equal(run('samples.get("demo.service").length'), 1);
});
