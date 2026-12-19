"""Merge SmartIR profile 1128 with the verified MS16B 5N captures."""

import base64
import json
import sys
from pathlib import Path


SOURCE = "https://github.com/smartHomeHub/SmartIR/blob/3dca407e3c475b57c02c08b97ae521a4ef0bbf43/codes/climate/1128.json"
MODES = {"cool": ("Cool", 0x18), "heat": ("Heat", 0x08), "dry": ("Dry", 0x10), "fan_only": ("Fan only", 0x38)}
FANS = {"auto": "Auto", "level1": "Low", "level2": "Medium", "level3": "High", "level4": "Max"}


def decode_broadlink(encoded):
    """Keep the checksum-valid Mitsubishi state from either copy in the capture."""
    data = base64.b64decode(encoded, validate=True)
    if len(data) < 4:
        raise ValueError("Truncated Broadlink header")
    end = 4 + int.from_bytes(data[2:4], "little")
    if data[0] != 0x26 or end > len(data):
        raise ValueError("Invalid Broadlink IR packet")
    cursor = 4
    timings = []
    states = set()
    while cursor < end:
        duration = data[cursor]
        cursor += 1
        if not duration:
            if cursor + 2 > end:
                raise ValueError("Truncated Broadlink timing")
            duration = int.from_bytes(data[cursor:cursor + 2], "big")
            cursor += 2
        if duration < 170:
            timings.append(duration)
            continue
        if len(timings) == 291:
            bits = [space >= 25 for space in timings[3::2]]
            state = bytes(
                sum(bit << index for index, bit in enumerate(bits[start:start + 8]))
                for start in range(0, 144, 8)
            )
            if state[:5] == bytes.fromhex("23cb260100") and sum(state[:-1]) % 256 == state[-1]:
                states.add(state)
        timings.clear()
    if len(states) > 1:
        raise ValueError("Broadlink capture contains conflicting Mitsubishi states")
    return next(iter(states), None)


def with_checksum(state):
    return bytes(state[:-1]) + bytes([sum(state[:-1]) % 256])


def to_pronto(state):
    """Render two Mitsubishi A/C frames at 38 kHz, as emitted by the handset."""
    # https://crankyoldgit.github.io/IRremoteESP8266/doxygen/html/ir__Mitsubishi_8cpp.html
    frame = [3400, 1750]
    for byte in state:
        for bit in range(8):
            frame.extend((450, 1300 if byte & (1 << bit) else 420))
    frame.append(440)
    timings = [*frame, 15500, *frame, 15500]
    return " ".join(
        f"{word:04X}" for word in (0, 109, len(timings) // 2, 0, *(round(t / (109 * 0.241246)) for t in timings))
    )


def import_commands(profile, handset):
    if ("MSZ-HJ35VA" not in profile["supportedModels"] or profile["commandsEncoding"] != "Base64"
            or profile["supportedController"] != "Broadlink"):
        raise ValueError("Expected Broadlink profile 1128 for the MSZ-HJ35VA")
    originals = {command["name"]: command for command in handset["commands"]}
    source = profile["commands"]
    if (off := decode_broadlink(source["off"])) is None or off[5] & 0x20:
        raise ValueError("Invalid Off command")
    commands = [{**originals["Off"], "hvac": {"mode": "off"}}]
    for mode, (label, mode_byte) in MODES.items():
        has_setpoint = mode in ("cool", "heat")
        for speed, (fan, fan_label) in enumerate(FANS.items()):
            frames = {int(degrees): decode_broadlink(code) for degrees, code in source[mode][fan].items()}
            if (mode, fan) == ("cool", "level2") and frames[30] is None:
                lower, upper = frames[29], frames[31]
                if (lower is None or upper is None or
                        lower[:7] + lower[8:9] + lower[10:-1] != upper[:7] + upper[8:9] + upper[10:-1]):
                    raise ValueError("Cannot reconstruct the truncated Cool 30°C medium-fan capture")
                frames[30] = with_checksum(lower[:7] + bytes([14]) + lower[8:])
            if set(frames) != set(range(16, 32)):
                raise ValueError(f"Incomplete temperature range for {mode}, {fan}")
            if not has_setpoint and len(set(frames.values())) != 1:
                raise ValueError(f"Expected repeated fixed states for {mode}, {fan}")
            for degrees in range(16, 32) if has_setpoint else (24,):
                state = frames[degrees]
                if (state is None or state[5:8] != bytes([0x20, mode_byte, degrees - 16])
                        or state[9] & 7 != speed):
                    raise ValueError(f"Unexpected Mitsubishi state for {mode}, {fan}, {degrees}")
                # Preserve the fan flag and vane setting observed on the MS16B 5N.
                fan_byte = 0x80 if speed == 0 else 0x40 | speed
                state = with_checksum(state[:9] + bytes([fan_byte]) + state[10:])
                name = f"{label} {degrees}°C" if has_setpoint else label
                if (mode, degrees) == ("heat", 21):
                    # Preserve the prior preset name and its recorded Low fan setting.
                    show_fan = fan != "level1"
                else:
                    show_fan = fan != "auto"
                if show_fan:
                    name += f" ({fan_label} fan)"
                command = originals[name] if name in ("Cool 24°C", "Heat 21°C") else {
                    "name": name,
                    "protocol": "Mitsubishi 144 Bit",
                    "pronto": to_pronto(state),
                    "fan_speed": fan_label,
                }
                hvac = {"mode": mode, "fan_mode": fan_label.lower()}
                if has_setpoint:
                    hvac["temperature"] = degrees
                commands.append({**command, "hvac": hvac})
    return commands


if __name__ == "__main__":
    source_path, handset_path = map(Path, sys.argv[1:])
    handset = json.loads(handset_path.read_text())
    print(json.dumps({
        "remote_model": handset["remote_model"],
        "import_source": {"title": "SmartIR 1128", "url": SOURCE, "license": "MIT"},
        "commands": import_commands(json.loads(source_path.read_text()), handset),
    }, ensure_ascii=False, indent=2))
