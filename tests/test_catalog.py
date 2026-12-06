import json
from pathlib import Path
import sqlite3
import tempfile
import unittest

from tools.build_catalog import build


def make_archive(root: Path, expected: int = 3) -> Path:
    archive = root / "archive"
    model_dir = archive / "devices/Fixture"
    model_dir.mkdir(parents=True)
    codes = archive / "codesets/ff"
    codes.mkdir(parents=True)
    (archive / "manifest.json").write_text(json.dumps({"counts": {"devices": expected}}))
    (codes / "sample.json").write_text(json.dumps({"commands": [
        {"name": "VolumeDown", "pronto": "0000 006D 0001 0000 0010 0100"},
        {"name": "Malformed", "pronto": "0000 006D 0002 0000 0000 0000"}
    ]}))
    for device_id, model in enumerate(("Speaker A", "Speaker B", "Missing"), 1):
        (model_dir / f"{device_id}.json").write_text(json.dumps({
            "globalDeviceId": device_id,
            "manufacturer": "Fixture",
            "model": model,
            "codeset": "codesets/ff/sample.json" if device_id != 3 else None
        }))
    return archive


class TestCatalog(unittest.TestCase):
    def test_build_reuses_commands_and_keeps_unplayable_device_searchable(self):
        with tempfile.TemporaryDirectory() as temp_dir:
            root = Path(temp_dir)
            output = root / "catalog.sqlite3"
            self.assertEqual(build(make_archive(root), output, "test-revision"), {"partial": 2, "missing": 1})
            with sqlite3.connect(output) as db:
                self.assertEqual(db.execute("SELECT COUNT(*) FROM command_sets").fetchone(), (1,))
                commands = json.loads(db.execute("SELECT commands FROM command_sets").fetchone()[0])
                self.assertEqual([command["name"] for command in commands], ["VolumeDown"])
                self.assertEqual(db.execute(
                    "SELECT model, coverage FROM devices ORDER BY id"
                ).fetchall(), [("Speaker A", "partial"), ("Speaker B", "partial"), ("Missing", "missing")])

    def test_unnamed_archive_model_is_retained_and_searchable(self):
        with tempfile.TemporaryDirectory() as temp_dir:
            root = Path(temp_dir)
            archive = make_archive(root)
            record = archive / "devices/Fixture/1.json"
            info = json.loads(record.read_text())
            info["model"] = None
            record.write_text(json.dumps(info))
            output = root / "catalog.sqlite3"
            self.assertEqual(build(archive, output, "test-revision"), {"partial": 2, "missing": 1})
            with sqlite3.connect(output) as db:
                self.assertEqual(db.execute(
                    "SELECT brand, model, model_key, coverage FROM devices WHERE id = 1"
                ).fetchone(), ("Fixture", "Unknown model (1)", "unknown model (1)", "partial"))

    def test_failed_build_preserves_existing_database(self):
        with tempfile.TemporaryDirectory() as temp_dir:
            root = Path(temp_dir)
            output = root / "catalog.sqlite3"
            output.write_bytes(b"previous")
            with self.assertRaisesRegex(ValueError, "Expected 4 archive devices"):
                build(make_archive(root, expected=4), output, "test-revision")
            self.assertEqual(output.read_bytes(), b"previous")
