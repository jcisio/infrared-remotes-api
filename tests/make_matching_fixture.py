"""Generate a small catalog and configuration for fixture-only HTTP tests."""

import json
from pathlib import Path
import sys
import tempfile

from tools.build_catalog import build

COMMON = "0000 006D 0005 0000 00A0 0050 0014 0028 0014 0014 0014 0028 0014 0100"
MUTE = "0000 006D 0005 0000 00A0 0050 0014 0014 0014 0014 0014 0014 0014 0100"
OTHER_MUTE = "0000 006D 0005 0000 00A0 0050 0014 0070 0014 0070 0014 0070 0014 0100"
CROWDED = "0000 006D 0006 0000 00A0 0050 0014 0028 0014 0014 0014 0028 0014 0014 0014 0100"

ADAPTIVE = "0000 006D 0007 0000 00A0 0050 0014 0028 0014 0014 0014 0028 0014 0014 0014 0028 0014 0100"


def make_database(output: Path) -> None:
    with tempfile.TemporaryDirectory() as temp_dir:
        archive = Path(temp_dir)
        models = archive / "devices/Fixture"
        models.mkdir(parents=True)
        codes = archive / "codesets/ff"
        codes.mkdir(parents=True)
        (archive / "manifest.json").write_text(json.dumps({"counts": {"devices": 14}}))
        for filename, mute in (("primary", MUTE), ("other", OTHER_MUTE)):
            commands = [
                {"name": "VolumeDown", "pronto": COMMON},
                {"name": "Mute", "pronto": mute},
            ]
            if filename == "primary":
                commands.extend((
                    {"name": "PowerToggle", "pronto": CROWDED},
                    {"name": "0", "pronto": COMMON.replace("0014 0100", "0016 0100")},
                ))
            else:
                # The different leading pulse leaves six shared fingerprint buckets.
                similar = CROWDED.replace("00A0", "00C0", 1)
                commands.extend(
                    {"name": f"Other{index}", "pronto": similar}
                    for index in range(257)
                )
            (codes / f"{filename}.json").write_text(json.dumps({"commands": commands}))
        for index, (model, source) in enumerate((
            ("Speaker", "primary"), ("Speaker alias", "primary"),
            ("Receiver", "other"), ("Missing", None),
        ), start=1):
            (models / f"{index}.json").write_text(json.dumps({
                "manufacturer": "Fixture", "model": model, "globalDeviceId": index,
                "codeset": f"codesets/ff/{source}.json" if source else None,
            }))
        for index in range(10):
            source = f"codesets/ff/adaptive-{index}.json"
            (archive / source).write_text(json.dumps({"commands": [
                {"name": "Start", "pronto": ADAPTIVE},
                {"name": "Tune", "pronto": ADAPTIVE.replace("00A0", f"{0xD0 + index // 4 * 0x20:04X}")},
                {"name": "ZDetail", "pronto": ADAPTIVE.replace("00A0", "01A0" if index == 9 else "0180")},
                {"name": "Alternate", "pronto": ADAPTIVE.replace("00A0", "0240" if index == 0 else "0220")},
            ]}))
            (models / f"adaptive-{index}.json").write_text(json.dumps({
                "manufacturer": "Fixture", "model": f"Adaptive {index}",
                "globalDeviceId": 10 + index, "codeset": source,
            }))
        build(archive, output, "fixture-revision")


if __name__ == "__main__":
    make_database(Path(sys.argv[1]))
