"""Build the read-only SQLite catalog from normalized JSON sources."""

import argparse
import json
import os
from pathlib import Path
import re
import sqlite3
import tempfile

from ir_timings import fingerprints, pronto_frames, samsung36_key

NON_IR = frozenset({"ATI 21 Bit", "HID 16 Bit", "Sonos IP", "Roku IP"})
ASCII_LOWER = str.maketrans("ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz")


def search_key(value: str) -> str:
    return " ".join(value.translate(ASCII_LOWER).split())


def command_set(db, source, commands):
    parsed = [(cmd, pronto_frames(cmd.get("pronto", ""))) for cmd in commands]
    playable = [cmd for cmd, frames in parsed if frames]
    learned = [cmd["name"].strip() for cmd, frames in parsed if "keycode" not in cmd]
    if learned:
        if "" in learned or len(set(learned)) != len(learned):
            raise ValueError(f"{source}: empty or duplicate learned command")
        if any(not frames and "keycode" not in cmd for cmd, frames in parsed):
            raise ValueError(f"{source}: invalid Pronto command")
    if playable:
        coverage = "partial" if learned or len(playable) < len(commands) else "playable"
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


def profile_paths(source):
    """Validate profile locations and preserve the original signal order."""
    paths = []
    for folder, _, files in os.walk(source):
        for name in files:
            path = Path(folder) / name
            if path.suffix != ".json" or path == source / "manifest.json":
                continue
            parts = path.relative_to(source).parts
            if len(parts) not in (3, 5):
                raise ValueError(f"{path}: expected a brand profile or an unknown remote")
            initial, brand = parts[:2]
            expected = brand[0] if brand[0].isalpha() else "0-9"
            match = re.fullmatch(r"unknown-([0-9a-f])[0-9a-f]{15}\.json", name)
            bucket = ("unknown", match[1]) if match else ()
            if initial != expected or parts[2:-1] != bucket:
                raise ValueError(f"{path}: expected {source.joinpath(expected, brand, *bucket, name)}")
            paths.append((brand, name, path))
    # Preserve signal IDs independently of the directory grouping.
    return [path for _, _, path in sorted(paths)]


def profiles(source):
    """Load owners first so shared references work in any filename order."""
    references = []
    for path in profile_paths(source):
        remote = json.loads(path.read_text(encoding="utf-8"))
        if "alias_of" not in remote:
            yield path, remote
        else:
            references.append((path, remote))
    yield from references


def populate(db, source):
    manifest = json.loads((source / "manifest.json").read_text())
    db.execute("INSERT INTO catalog VALUES (2, ?)", (manifest["archive_revision"],))
    owners = {}
    for path, remote in profiles(source):
        key = remote["id"]
        if not re.fullmatch("[a-z0-9]+(-[a-z0-9]+)*", key):
            raise ValueError(f"{path}: invalid remote ID")
        if set(remote) - {"id", "models", "devices", "codeset", "commands", "remote_model",
                          "source", "import_source", "matcher", "evidence", "alias_of"}:
            raise ValueError(f"{path}: unknown field")
        if "source" in remote and remote["source"] not in manifest["sources"]:
            raise ValueError(f"{path}: unknown source")
        models = remote["models"]
        evidence = remote.get("evidence", [])
        if not isinstance(models, list) or not all(isinstance(m, str) and m.strip() for m in models):
            raise ValueError(f"{path}: invalid handset labels")
        if not isinstance(evidence, list) or (models and not evidence) or not all(
                url.startswith("https://") for url in evidence):
            raise ValueError(f"{path}: expected HTTPS evidence for handset labels")
        if not isinstance(remote["devices"], list) or not remote["devices"]:
            raise ValueError(f"{path}: missing devices")
        if "matcher" in remote and (remote["matcher"] != "mitsubishi_hj" or not remote.get("commands")):
            raise ValueError(f"{path}: unknown matcher or missing commands")

        target = None
        if "alias_of" in remote:
            if {"commands", "codeset"} & remote.keys():
                raise ValueError(f"{path}: an alias cannot define commands or a codeset")
            target = owners.get(remote["alias_of"])
            if not target:
                raise ValueError(f"{path}: link directly to a profile with commands: {remote['alias_of']}")
        elif not isinstance(remote.get("commands"), list):
            raise ValueError(f"{path}: supply commands or alias_of")
        elif remote["commands"]:
            target = remote.get("codeset", f"catalog/{key}")
            if not isinstance(target, str) or not target.strip():
                raise ValueError(f"{path}: invalid codeset")
            command_set(db, target, remote["commands"])
            owners[path.relative_to(source).as_posix()] = target
        elif models or "codeset" in remote:
            raise ValueError(f"{path}: empty commands are reserved for unassigned devices")
        if target:
            origin = remote.get("import_source")
            db.execute("INSERT INTO remotes VALUES (?, ?, ?, ?, ?, ?, ?)", (
                key, json.dumps(models), target, json.dumps(evidence), remote.get("remote_model"),
                json.dumps(origin) if origin else None, remote.get("matcher")))

        for device in remote["devices"]:
            device_id = device["id"]
            if type(device_id) is not int or device_id <= 0:
                raise ValueError(f"{path}: invalid device ID {device_id}")
            confidence = device.get("confidence")
            if "confidence" in device and (not models or confidence not in ("high", "medium", "low")):
                raise ValueError(f"{path}: device {device_id} requires a named remote and high, medium or low confidence")
            brand = device["brand"] or "Unknown brand"
            model = device["model"] or f"Unknown model ({device_id})"
            db.execute("INSERT INTO appliances VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                       (device_id, brand, model, search_key(f"{brand} {model}"), search_key(model),
                        key if target else None, json.dumps(device.get("metadata", {})), confidence))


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
