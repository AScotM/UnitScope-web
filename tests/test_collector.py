# SPDX-License-Identifier: GPL-3.0-or-later
import importlib.util
import json
from pathlib import Path
import stat
import subprocess
import tempfile
import time
import unittest
from unittest.mock import patch

MODULE = Path(__file__).resolve().parents[1] / "collector" / "collect.py"
spec = importlib.util.spec_from_file_location("collect", MODULE)
collect = importlib.util.module_from_spec(spec)
spec.loader.exec_module(collect)


class CollectorTests(unittest.TestCase):
    def test_metrics_and_properties(self):
        for value in ("infinity", "-1", str(2**64 - 1), str(2**64), None):
            self.assertIsNone(collect.metric(value))
        self.assertEqual(collect.metric("0"), 0)
        data = collect.parse_properties([
            "Id=a.socket", "Listen=/one", "Listen=/two", "",
            "Id=b.service", "ControlGroup=/abc=def", "Unexpected=ignored",
        ])
        self.assertEqual(data["a.socket"]["Listen"], "/one\n/two")
        self.assertEqual(data["b.service"]["ControlGroup"], "/abc=def")
        self.assertNotIn("Unexpected", data["b.service"])

    def test_identity(self):
        self.assertEqual(collect.counter_identity("a" * 32, ""), "invocation:" + "a" * 32)
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            (root / "test.slice").mkdir()
            self.assertEqual(collect.cgroup_identity("/test.slice", root),
                             f"cgroup:{(root / 'test.slice').stat().st_ino}")
            self.assertEqual(collect.cgroup_identity("/../etc", root), "")

    def test_batches_share_deadline(self):
        names = [f"example{i}.service" for i in range(collect.BATCH_SIZE + 1)]
        calls = []

        def query(args, deadline):
            calls.append((args, deadline))
            if args[0] == "list-units":
                return [f"{name} loaded active running Example" for name in names], 0, ""
            output = []
            for name in args[args.index("--") + 1:]:
                output.extend([f"Id={name}", "ActiveState=active", "CPUUsageNSec=1000", ""])
            return output, 0, ""

        result = collect.collect_units(query)
        self.assertTrue(result["complete"])
        self.assertEqual(len(result["units"]), len(names))
        self.assertEqual(result["queryCount"], 3)
        self.assertEqual(len(set(deadline for _, deadline in calls)), 1)
        self.assertEqual(len(calls[1][0][calls[1][0].index("--") + 1:]), collect.BATCH_SIZE)

    def test_empty_manager_is_not_complete(self):
        result = collect.collect_units(lambda args, deadline: ([], 0, ""), fallback=lambda deadline: [])
        self.assertFalse(result["complete"])
        self.assertEqual(result["source"], "cgroup")
        self.assertIn("no visible units", result["error"])

    def test_manager_failure(self):
        result = collect.collect_units(lambda args, deadline: ([], 1, "Denied"), fallback=lambda deadline: [])
        self.assertFalse(result["complete"])
        self.assertIn("Denied", result["error"])

    def test_partial_batch_never_overrides_listing(self):
        def query(args, deadline):
            if args[0] == "list-units":
                return ["demo.service loaded active running Demo"], 0, ""
            return ["Id=demo.service", "ActiveState=failed"], 124, "Timeout"

        result = collect.collect_units(query)
        self.assertFalse(result["complete"])
        self.assertEqual(result["units"][0]["state"], "active")
        self.assertIsNone(result["units"][0]["sampled"])

    def test_expired_budget(self):
        def query(args, deadline):
            return ["demo.service loaded active running Demo"], 0, ""

        result = collect.collect_units(query, budget=0)
        self.assertFalse(result["complete"])
        self.assertEqual(result["queryCount"], 1)

    def test_command_no_shell_and_timeout(self):
        result = subprocess.CompletedProcess([], 0, "row\n", "")
        with patch.object(collect.subprocess, "run", return_value=result) as mocked:
            lines, code, _ = collect.manager_query(["list-units"], time.monotonic() + 1)
            self.assertEqual((lines, code), (["row"], 0))
            args, kwargs = mocked.call_args
            self.assertEqual(args[0][0], "/usr/bin/systemctl")
            self.assertFalse(kwargs.get("shell", False))
            self.assertGreater(kwargs["timeout"], 0)
            self.assertLessEqual(kwargs["timeout"], 1)
        with patch.object(collect.subprocess, "run", side_effect=subprocess.TimeoutExpired("systemctl", 1)):
            self.assertEqual(collect.manager_query(["list-units"], time.monotonic() + 1)[1], 124)

    def test_cgroup_fallback(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            (root / "cgroup.controllers").touch()
            group = root / "example.slice"
            group.mkdir()
            (group / "cpu.stat").write_text("usage_usec 100\n")
            (group / "memory.current").write_text("42\n")
            (group / "pids.current").write_text("1\n")
            data = collect.cgroup_inventory(time.monotonic() + 1, root)
            self.assertEqual(len(data), 1)
            self.assertEqual(data[0]["state"], "unknown")
            self.assertEqual(data[0]["cpuCounter"], 100000)

    def test_atomic_publish(self):
        with tempfile.TemporaryDirectory() as temp:
            destination = Path(temp) / "units.json"
            collect.publish({"snapshotId": "old"}, destination)
            old_inode = destination.stat().st_ino
            collect.publish({"snapshotId": "new"}, destination)
            self.assertEqual(json.loads(destination.read_text())["snapshotId"], "new")
            self.assertNotEqual(destination.stat().st_ino, old_inode)
            self.assertEqual(stat.S_IMODE(destination.stat().st_mode), 0o640)
            self.assertEqual(list(Path(temp).iterdir()), [destination])

    def test_failed_publish_preserves_previous_snapshot(self):
        with tempfile.TemporaryDirectory() as temp:
            destination = Path(temp) / "units.json"
            collect.publish({"old": True}, destination)
            with patch.object(collect.os, "replace", side_effect=OSError("test failure")):
                with self.assertRaises(OSError):
                    collect.publish({"new": True}, destination)
            self.assertEqual(json.loads(destination.read_text()), {"old": True})
            self.assertEqual(list(Path(temp).iterdir()), [destination])


if __name__ == "__main__":
    unittest.main()
