"""Build the read-only SQLite catalog from normalized JSON sources."""

import argparse
import json
from pathlib import Path
import re
import sqlite3
import tempfile

from ir_timings import fingerprints, pronto_frames, samsung36_key

NON_IR = frozenset({"ATI 21 Bit", "HID 16 Bit", "Sonos IP", "Roku IP"})
ASCII_LOWER = str.maketrans("ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz")


def search_key(value: str) -> str:
    return " ".join(value.translate(ASCII_LOWER).split())


def command_set(db, source, commands, contributed=False):
    parsed = [(cmd, pronto_frames(cmd.get("pronto", ""))) for cmd in commands]
    playable = [cmd for cmd, frames in parsed if frames]
    if contributed and (not playable or len(playable) != len(commands)):
        raise ValueError(f"{source}: invalid Pronto command")
    if not commands:
        coverage = "missing"
    elif playable:
        coverage = "partial" if contributed or len(playable) < len(commands) else "playable"
    elif all(command.get("protocol") in NON_IR for command in commands):
        coverage = "non_ir"
    else:
        coverage = "unsupported"
    db.execute("INSERT INTO command_sets VALUES (?, ?, ?)", (source, json.dumps(playable), coverage))
    for command, frames in parsed:
        for index, frame in enumerate(frames):
            keys = fingerprints(frame)
            if not keys:
                continue
            if decoded := samsung36_key(frame):
                db.execute("INSERT OR IGNORE INTO decoded_signals VALUES ('samsung36', ?, ?, ?, ?)",
                           (*decoded, source, command["name"]))
            cursor = db.execute(
                "INSERT INTO signals (source_path, command, frame, timings) VALUES (?, ?, ?, ?)",
                (source, command["name"], index, json.dumps(frame, separators=(",", ":"))),
            )
            db.executemany("INSERT INTO fingerprints VALUES (?, ?)",
                           ((key, cursor.lastrowid) for key in keys))


def reviewed(source):
    ids = set()
    for path in sorted(source.glob("*/*.json")):
        if path.parent.name == "_harmony":
            continue
        record = json.loads(path.read_text(encoding="utf-8"))
        key = record["id"]
        if not re.fullmatch("[a-z0-9]+(-[a-z0-9]+)*", key) or key in ids:
            raise ValueError(f"{path}: invalid or duplicate remote {key}")
        ids.add(key)
        if set(record) - {"id", "models", "devices", "codeset", "commands", "remote_model", "import_source", "matcher", "evidence"}:
            raise ValueError(f"{key}: unknown field")
        for field in ("models", "evidence"):
            values = record[field]
            if not isinstance(values, list) or not values or not all(isinstance(v, str) and v.strip() for v in values):
                raise ValueError(f"{key}: missing {field}")
        if not all(url.startswith("https://") for url in record["evidence"]):
            raise ValueError(f"{key}: expected HTTPS evidence")
        if not record["devices"] or ("codeset" in record) == ("commands" in record):
            raise ValueError(f"{key}: supply devices and one command source")
        if "matcher" in record and (record["matcher"] != "mitsubishi_hj" or "commands" not in record):
            raise ValueError(f"{key}: unknown matcher")
        yield record


def rows(directory):
    for path in sorted(directory.glob("*.json")):
        yield from json.loads(path.read_text(encoding="utf-8"))


def populate(db, source):
    archive = source / "_harmony"
    manifest = json.loads((archive / "manifest.json").read_text())
    db.execute("INSERT INTO catalog VALUES (2, ?)", (manifest["revision"],))
    sources = set()
    for item in rows(archive / "codesets"):
        command_set(db, item["id"], item["commands"])
        sources.add(item["id"])
    if len(sources) != manifest["codesets"]:
        raise ValueError("Incomplete codesets")

    assignments = {}
    for remote in reviewed(source):
        key = remote["id"]
        if "commands" in remote:
            target = f"catalog/{key}"
            buttons = remote["commands"]
            names = [cmd["name"].strip() for cmd in buttons]
            if "" in names or len(set(names)) != len(names):
                raise ValueError(f"{key}: empty or duplicate command name")
            command_set(db, target, buttons, contributed=True)
        else:
            target = remote["codeset"]
            if target not in sources:
                raise ValueError(f"{key}: unknown command set")
        for device in remote["devices"]:
            if type(device["id"]) is not int or device["id"] in assignments:
                raise ValueError(f"{key}: invalid or duplicate assignment {device}")
            assignments[device["id"]] = (device, key, target)
        origin = remote.get("import_source")
        db.execute("INSERT INTO remotes VALUES (?, ?, ?, ?, ?, ?, ?)", (
            key, json.dumps(remote["models"]), target,
            json.dumps(remote["evidence"]), remote.get("remote_model"),
            json.dumps(origin) if origin else None, remote.get("matcher")))

    anonymous = set()
    count = 0
    for device in rows(archive / "devices"):
        count += 1
        device_id = device["id"]
        codeset = device["codeset"]
        assignment = assignments.pop(device_id, None)
        if assignment:
            expected, key, target = assignment
            identity = {field: device[field] for field in ("id", "brand", "model")}
            if expected != identity or (codeset and codeset != target):
                raise ValueError(f"{key}: conflicting identity or commands for {identity}")
        else:
            key = f"harmony:{Path(codeset).stem}" if codeset else None
            if codeset and codeset not in anonymous:
                anonymous.add(codeset)
                db.execute("INSERT INTO remotes (id, models, source_path, evidence) VALUES (?, '[]', ?, ?)",
                           (key, codeset, json.dumps([manifest["revision"]])))
        brand = device["brand"] or "Unknown brand"
        model = device["model"] or f"Unknown model ({device_id})"
        db.execute("INSERT INTO appliances VALUES (?, ?, ?, ?, ?, ?, ?)",
                   (device_id, brand, model, search_key(f"{brand} {model}"), search_key(model),
                    key, json.dumps(device["metadata"])))
    if assignments or count != manifest["devices"]:
        raise ValueError(f"Incomplete devices or unknown IDs: {list(assignments)[:10]}")


def build(source, output):
    output.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(dir=output.parent) as temp:
        staging = Path(temp) / output.name
        db = sqlite3.connect(staging)
        try:
            db.execute("PRAGMA cache_size = -262144")
            db.executescript(Path(__file__).with_name("catalog.sql").read_text())
            with db:
                populate(db, source)
            if db.execute("PRAGMA quick_check").fetchone() != ("ok",):
                raise ValueError("SQLite integrity check failed")
            print(dict(db.execute("SELECT coverage, count(*) FROM devices GROUP BY coverage")))
        finally:
            db.close()
        staging.replace(output)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("source", type=Path)
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    build(args.source, args.output)
