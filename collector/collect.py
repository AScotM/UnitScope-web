#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-3.0-or-later
"""Read systemd telemetry and atomically publish a local inventory snapshot."""

import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import time
from datetime import datetime, timezone
from uuid import uuid4

VERSION = "4.1.0"
SCHEMA = "unitscope-collector-1"
SNAPSHOT = Path("/var/lib/unitscope-web/units.json")
CGROUP_ROOT = Path("/sys/fs/cgroup")
COLLECTION_SECONDS = 8.0
COMMAND_SECONDS = 3.0
BATCH_SIZE = 256
CGROUP_LIMIT = 4096
MAX_BYTES = 16 * 1024 * 1024
PROPERTIES = (
    "Id", "InvocationID", "ControlGroup", "CPUUsageNSec", "MemoryCurrent",
    "TasksCurrent", "MainPID", "NRestarts", "UnitFileState", "Result",
    "Requires", "Wants", "After", "Before", "Triggers", "TriggeredBy",
    "Conflicts", "Listen", "ActiveState", "SubState", "LoadState",
)


def read_text(path):
    try:
        return path.read_text(encoding="utf-8", errors="replace")
    except OSError:
        return ""


def metric(value):
    """Distinguish a measured zero from an unavailable uint64 counter."""
    if not isinstance(value, str) or not re.fullmatch(r"[0-9]{1,20}", value):
        return None
    number = int(value)
    return number if number < 2**64 - 1 else None


def manager_query(arguments, deadline):
    remaining = min(COMMAND_SECONDS, deadline - time.monotonic())
    if remaining < 0.05:
        return [], 124, "Collection deadline reached"
    env = os.environ.copy()
    for name in ("DBUS_SESSION_BUS_ADDRESS", "DBUS_SYSTEM_BUS_ADDRESS", "SYSTEMD_BUS_ADDRESS"):
        env.pop(name, None)
    env.update(LC_ALL="C", SYSTEMD_COLORS="0", SYSTEMD_PAGER="cat")
    command = ["/usr/bin/systemctl", "--system", "--no-ask-password", *arguments]
    try:
        result = subprocess.run(
            command, env=env, stdin=subprocess.DEVNULL,
            capture_output=True, text=True, encoding="utf-8",
            errors="replace", timeout=remaining, check=False,
        )
    except subprocess.TimeoutExpired:
        return [], 124, "Manager query timed out"
    except OSError as exc:
        return [], 1, f"Manager query unavailable: {exc.strerror}"
    message = "" if result.returncode == 0 else f"Manager query failed (exit {result.returncode})"
    return result.stdout.splitlines(), result.returncode, message


def cgroup_identity(group, root=CGROUP_ROOT):
    if not group or not group.startswith("/") or any(part in (".", "..") for part in group.split("/")):
        return ""
    try:
        base = root.resolve(strict=True)
        path = (base / group.lstrip("/")).resolve(strict=True)
        if path != base and base not in path.parents:
            return ""
        return f"cgroup:{path.stat().st_ino}"
    except (OSError, ValueError, RuntimeError):
        return ""


def counter_identity(invocation, group):
    if re.fullmatch(r"[0-9a-fA-F]{32}", invocation) and invocation != "0" * 32:
        return "invocation:" + invocation.lower()
    return cgroup_identity(group)


def cgroup_inventory(deadline, root=CGROUP_ROOT):
    """Bounded fallback; a cgroup's existence does not establish unit state."""
    if not (root / "cgroup.controllers").is_file():
        return []
    pending = [root]
    visited = 0
    units = []
    while pending and visited < CGROUP_LIMIT and time.monotonic() < deadline:
        path = pending.pop()
        visited += 1
        try:
            with os.scandir(path) as entries:
                for entry in entries:
                    if len(pending) + visited >= CGROUP_LIMIT or time.monotonic() >= deadline:
                        break
                    if entry.is_dir(follow_symlinks=False):
                        pending.append(Path(entry.path))
        except OSError:
            pass
        if not path.name.endswith((".service", ".scope", ".slice")):
            continue
        group = "/" + path.relative_to(root).as_posix()
        cpu = re.search(r"^usage_usec ([0-9]+)$", read_text(path / "cpu.stat"), re.M)
        usage = metric(cpu.group(1)) if cpu else None
        units.append({
            "name": group, "load": "unknown", "state": "unknown", "sub": "cgroup",
            "description": "Observed cgroup: " + path.name,
            "cpuCounter": usage * 1000 if usage is not None else None,
            "memory": metric(read_text(path / "memory.current").strip()),
            "tasks": metric(read_text(path / "pids.current").strip()),
            "pid": None, "restarts": None, "identity": "",
            "counterIdentity": cgroup_identity(group, root),
            "cgroup": group, "sampled": time.monotonic(),
        })
    return units


def parse_properties(lines):
    """Retain repeated properties, embedded equals signs and the final record."""
    records = {}
    current = {}
    for line in [*lines, ""]:
        if not line.strip():
            if current.get("Id"):
                records[current["Id"]] = current
            current = {}
            continue
        key, sep, value = line.partition("=")
        if sep and key in PROPERTIES:
            current[key] = current[key] + "\n" + value if key in current else value
    return records


def enrich_unit(unit, properties, sampled=None):
    numbers = {
        "CPUUsageNSec": "cpuCounter", "MemoryCurrent": "memory",
        "TasksCurrent": "tasks", "MainPID": "pid", "NRestarts": "restarts",
    }
    unit = {**unit, **{field: metric(properties.get(key)) for key, field in numbers.items()}}
    unit.update(
        identity=properties.get("InvocationID", ""),
        cgroup=properties.get("ControlGroup", ""),
        sampled=sampled,
        state=properties.get("ActiveState", unit["state"]),
        sub=properties.get("SubState", unit["sub"]),
        load=properties.get("LoadState", unit["load"]),
        properties=properties,
    )
    unit["counterIdentity"] = (
        counter_identity(unit["identity"], unit["cgroup"]) if unit["cpuCounter"] is not None else ""
    )
    return unit


def collect_units(query=manager_query, budget=COLLECTION_SECONDS, fallback=cgroup_inventory):
    started = time.monotonic()
    deadline = started + budget
    count = 0
    errors = []

    def result(source, records, complete, error):
        return {
            "source": source, "units": records, "complete": complete, "error": error,
            "queryCount": count, "durationMs": round((time.monotonic() - started) * 1000),
        }

    def limited_inventory(reason):
        return result("cgroup", fallback(deadline), False,
                      reason + " Cgroup fallback has unknown manager states.")

    options = ["list-units", "--all", "--plain", "--no-legend", "--no-pager", "--full"]
    lines, status, message = query(options, deadline)
    count += 1
    if status != 0:
        return limited_inventory("Manager unavailable. " + message)

    inventory = {}
    for line in lines:
        fields = line.split(maxsplit=4)
        if len(fields) < 4 or not re.search(r"\.[a-z]+$", fields[0]):
            if line.strip():
                errors.append("Unexpected inventory row")
            continue
        name, load, state, sub = fields[:4]
        inventory[name] = {
            "name": name, "load": load, "state": state, "sub": sub,
            "description": fields[4] if len(fields) == 5 else "",
        }

    if not inventory:
        return limited_inventory("Manager returned no visible units; inventory is incomplete.")

    details = {}
    names = list(inventory)
    options = ["show", "--all", "--no-pager", "--property=" + ",".join(PROPERTIES), "--"]
    for first in range(0, len(names), BATCH_SIZE):
        if time.monotonic() >= deadline - 0.05:
            errors.append("Collection deadline reached")
            break
        output, status, error = query(options + names[first:first + BATCH_SIZE], deadline)
        count += 1
        if status != 0:
            errors.append("Incomplete properties. " + error)
            continue
        stamp = time.monotonic()
        for name, record in parse_properties(output).items():
            if name in inventory and "ActiveState" in record:
                details[name] = (record, stamp)
        if stamp >= deadline:
            errors.append("Collection deadline reached")
            break

    if len(details) != len(inventory):
        errors.append(f"Missing details for {len(inventory) - len(details)} units")
    records = [
        enrich_unit(unit, *details.get(name, ({}, None)))
        for name, unit in inventory.items()
    ]
    return result("systemd", records, not errors, " · ".join(dict.fromkeys(errors)) or None)


def make_snapshot(inventory):
    boot = read_text(Path("/proc/sys/kernel/random/boot_id")).strip()
    if not boot:
        raise RuntimeError("Cannot identify the current Linux boot")
    return {
        **inventory, "schema": SCHEMA, "version": VERSION, "boot": boot,
        "snapshotId": uuid4().hex,
        "captured": datetime.now(timezone.utc).isoformat(),
        "collectedMonotonic": time.monotonic(),
    }


def publish(payload, destination=SNAPSHOT):
    """Write beside the destination, then replace atomically. Never chmod the live file."""
    encoded = json.dumps(payload, ensure_ascii=False, allow_nan=False, separators=(",", ":")).encode()
    if len(encoded) > MAX_BYTES:
        raise RuntimeError("Inventory snapshot exceeds 16 MiB")
    temp = None
    try:
        with tempfile.NamedTemporaryFile(dir=destination.parent, prefix=".units-", delete=False) as handle:
            temp = Path(handle.name)
            handle.write(encoded)
            handle.flush()
            os.fchmod(handle.fileno(), 0o640)
        os.replace(temp, destination)
        temp = None
    finally:
        if temp is not None:
            temp.unlink(missing_ok=True)


def main():
    try:
        payload = make_snapshot(collect_units())
        publish(payload)
    except (OSError, RuntimeError, ValueError) as exc:
        print(f"UnitScope collector: {exc}", file=sys.stderr)
        return 1
    print(
        f"source={payload['source']} units={len(payload['units'])} "
        f"complete={payload['complete']} queries={payload['queryCount']} "
        f"duration_ms={payload['durationMs']}"
    )
    if payload["error"]:
        print(payload["error"], file=sys.stderr)
    return 0


if __name__ == "__main__":
    sys.exit(main())
