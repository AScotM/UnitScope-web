// SPDX-License-Identifier: GPL-3.0-or-later
// Optional browser regression test using synthetic telemetry, not a live system manager.
const assert = require("node:assert/strict");
const fs = require("node:fs");
const http = require("node:http");
const path = require("node:path");
const { chromium } = require("playwright");

const root = path.join(__dirname, "..");
const html = fs.readFileSync(path.join(root, "index.php"), "utf8").split("?>")[1];
const assets = {
    "/assets/style.css": ["text/css", fs.readFileSync(path.join(root, "assets/style.css"))],
    "/assets/app.js": ["text/javascript", fs.readFileSync(path.join(root, "assets/app.js"))],
};
let hostRequests = 0;
let unitRequests = 0;
let fallback = false;

function host() {
    const n = ++hostRequests;
    return {
        version: "4.1.0", boot: "fixture-boot", sampled: n * 5, time: Date.now() / 1000,
        cpu: { cpu: [n * 100, 0, n * 50, n * 350, 0, 0, 0, 0],
            cpu0: [n * 100, 0, n * 50, n * 350, 0, 0, 0, 0] },
        mem: { MemTotal: 1024 ** 3, MemAvailable: 512 * 1024 ** 2, SwapTotal: 0, SwapFree: 0 },
        interfaces: { eth0: [n * 1000, n * 500] },
        disks: { "8:0/sda": [n * 512, n * 1024] },
        psi: { cpu: 1.0, memory: 0.1, io: null },
        load: "0.12 0.10 0.08 1/100 1", uptime: 3600,
    };
}
function unit(name, n, memory, restarts) {
    return {
        name, load: "loaded", state: "active", sub: "running", description: name,
        cpuCounter: n * 1e9, memory, tasks: 2, pid: 123, restarts,
        identity: "", counterIdentity: "cgroup:" + name, cgroup: "/" + name,
        sampled: n * 20, properties: { Wants: "network.target", Result: "success" },
    };
}
function units() {
    const n = ++unitRequests;
    const records = fallback
        ? [{ ...unit("/demo.slice", n, 2048, null), state: "unknown", load: "unknown", sub: "cgroup" }]
        : [unit("demo.service", n, 4096 + n, n === 1 ? 0 : 3),
            unit("demo.slice", n, 8192, null)];
    return {
        units: records, version: "4.1.0", boot: "fixture-boot",
        source: fallback ? "cgroup" : "systemd", complete: !fallback,
        stale: false, snapshotId: "fixture-" + n, ageSeconds: 1, captured: new Date().toISOString(),
        error: fallback ? "Manager unavailable" : null, queryCount: 2, durationMs: 42,
    };
}
const server = http.createServer((req, res) => {
    const url = new URL(req.url, "http://localhost");
    if (url.searchParams.get("api") === "host" || url.searchParams.get("api") === "units") {
        res.setHeader("Content-Type", "application/json");
        res.end(JSON.stringify(url.searchParams.get("api") === "host" ? host() : units()));
    } else if (assets[url.pathname]) {
        const [type, body] = assets[url.pathname];
        res.setHeader("Content-Type", type);
        res.end(body);
    } else if (url.pathname === "/") {
        res.setHeader("Content-Type", "text/html");
        res.setHeader("Content-Security-Policy", "default-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
        res.end(html);
    } else {
        res.writeHead(404);
        res.end();
    }
});

async function main() {
    await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
    let browser;
    try {
        browser = await chromium.launch({
            executablePath: process.env.CHROMIUM || undefined,
            args: ["--no-sandbox"],
        });
        const page = await browser.newPage({ viewport: { width: 1400, height: 900 } });
        const errors = [];
        page.on("pageerror", (error) => errors.push(error.message));
        await page.goto("http://127.0.0.1:" + server.address().port);
        await page.waitForFunction(() => document.querySelectorAll("#rows tr").length === 2);
        await page.waitForFunction(() => document.getElementById("status").textContent.startsWith("Host live"));

        assert.equal(await page.locator("#hostInterval").inputValue(), "5000");
        assert.equal(await page.locator("#unitInterval").inputValue(), "20000");
        assert.match(await page.locator("#unitStatus").innerText(), /2 queries · 42 ms/);
        assert.equal(await page.locator("#export").isEnabled(), true);

        // A refresh should preserve nodes and calculate activity from a stable cgroup identity.
        await page.evaluate(() => { window.savedButton = document.querySelector('[data-unit="demo.service"]'); });
        await page.evaluate(() => poll("units"));
        assert.equal(await page.evaluate(() => window.savedButton === document.querySelector('[data-unit="demo.service"]')), true);
        assert.match(await page.locator("#rows tr").filter({ hasText: "demo.service" }).innerText(), /5\.0%/);
        assert.match(await page.locator("#alerts").innerText(), /\(1\)/);
        await page.evaluate(() => poll("host"));
        assert.notEqual(await page.locator("#cpu").innerText(), "—");

        await page.locator("#sort").selectOption("memory");
        assert.match(await page.locator("#rows tr").first().innerText(), /demo.slice/);
        await page.locator("#search").fill("demo.service");
        assert.equal(await page.locator("#rows tr").count(), 1);
        await page.locator("#rows button").click();
        assert.match(await page.locator("#details").innerText(), /DIRECT RELATIONSHIPS/);
        await page.locator("#close").click();
        await page.locator("#search").fill("");

        const unchanged = await page.evaluate(() => compareSnapshot({
            schema: "unitscope-web-3.0", complete: true, units: snapshotRows(),
        }));
        assert.deepEqual(unchanged, []);

        await page.locator("#pause").click();
        assert.equal(await page.evaluate(() => timers.size), 0);
        const requests = unitRequests;
        await page.evaluate(() => poll("units"));
        assert.equal(unitRequests, requests);
        await page.locator("#pause").click();
        await page.waitForFunction(() => document.getElementById("export").disabled === false);

        // A hidden-tab event stops scheduling while retaining the last inventory.
        await page.evaluate(() => {
            Object.defineProperty(document, "hidden", { configurable: true, value: true });
            document.dispatchEvent(new Event("visibilitychange"));
        });
        assert.equal(await page.evaluate(() => timers.size), 0);
        assert.match(await page.locator("#status").innerText(), /Tab hidden/);
        await page.evaluate(() => {
            delete document.hidden;
            document.dispatchEvent(new Event("visibilitychange"));
        });
        await page.waitForFunction(() => document.getElementById("export").disabled === false);

        fallback = true;
        await page.evaluate(() => poll("units"));
        assert.equal(await page.locator("#export").isEnabled(), false);
        assert.equal(await page.locator("#compare").isEnabled(), false);
        assert.match(await page.locator("#unitStatus").innerText(), /Manager unavailable/);
        assert.equal(await page.locator("#rows tr").count(), 1);
        assert.deepEqual(errors, []);
        console.log("PASS  Browser fixture: telemetry, intervals, row reuse, sorting, filters, details, restart alerts, snapshots, pause, visibility and fallback");
    } finally {
        if (browser) await browser.close();
        await new Promise((resolve) => server.close(resolve));
    }
}
main().catch((error) => { console.error(error); process.exitCode = 1; });
