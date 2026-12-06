"""Populate protocol keys in a private copy of a built catalog."""

import argparse
from functools import lru_cache
import json
from pathlib import Path
import sqlite3

from infrared_protocols.commands.samsung36 import Samsung36Command


@lru_cache(maxsize=16384)
def samsung36_key(raw: str) -> tuple[int, int] | None:
    timings = [duration if index % 2 == 0 else -duration
               for index, duration in enumerate(json.loads(raw))]
    if decoded := Samsung36Command.from_raw_timings(timings):
        return decoded.address, decoded.command
    return None


def build_index(database: Path) -> int:
    with sqlite3.connect(database.resolve().as_uri() + "?mode=rw", uri=True) as db:
        db.execute("PRAGMA foreign_keys = ON")
        db.execute("BEGIN IMMEDIATE")
        db.execute("DROP TABLE IF EXISTS decoded_signals")
        db.execute("""
            CREATE TABLE decoded_signals (
                protocol TEXT NOT NULL,
                address INTEGER NOT NULL,
                code INTEGER NOT NULL,
                source_path TEXT NOT NULL REFERENCES command_sets (source_path),
                command TEXT NOT NULL,
                PRIMARY KEY (protocol, address, code, source_path, command)
            ) WITHOUT ROWID
        """)
        frames = db.execute("""
            SELECT source_path, command, timings FROM signals
            WHERE json_array_length(timings) = 77
        """)
        db.executemany(
            "INSERT OR IGNORE INTO decoded_signals VALUES ('samsung36', ?, ?, ?, ?)",
            ((*key, source, command) for source, command, raw in frames
             if (key := samsung36_key(raw)) is not None),
        )
        db.execute("ANALYZE decoded_signals")
        return db.execute("SELECT COUNT(*) FROM decoded_signals").fetchone()[0]


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("database", type=Path)
    args = parser.parse_args()
    print(f"Indexed {build_index(args.database)} distinct decoded signal records")
