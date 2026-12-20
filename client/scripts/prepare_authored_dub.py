"""Audit one trusted author declaration in a frozen, merged Data snapshot."""

import argparse
import json
from pathlib import Path
import re
import struct


def require(condition, reason):
    if not condition:
        raise ValueError(reason)


def read_exact(stream, size):
    data = stream.read(size)
    require(len(data) == size, "truncated input")
    return data


def fields(data):
    offset = 0
    while offset < len(data):
        tag, size = struct.unpack_from("<4sH", data, offset)
        offset += 6
        require(tag != b"XXXX" and offset + size <= len(data), "unsupported subrecord")
        yield tag, data[offset:offset + size]
        offset += size


def plugin_header(stream):
    tag, size, flags, form = struct.unpack("<4sIII8x", read_exact(stream, 24))
    require(tag == b"TES4" and not form and 0 < size <= 1048576, "bad plugin header")
    parts = list(fields(read_exact(stream, size)))
    require(parts and parts[0][0] == b"HEDR" and len(parts[0][1]) == 12, "missing HEDR")
    masters = []
    for key, value in parts:
        if key == b"MAST":
            require(value.endswith(b"\0") and b"\0" not in value[:-1], "bad master")
            masters.append(value[:-1].decode("ascii").lower())
    require(len(set(masters)) == len(masters) < 254, "ambiguous masters")
    return flags, masters


def selected_info(stream, end, form, groups=()):
    # A topic child group must immediately follow its own DIAL in this scope.
    preceding_topic = None
    while stream.tell() < end:
        tag, size, flags, record = struct.unpack("<4sIII8x", read_exact(stream, 24))
        if tag == b"GRUP":
            stop = stream.tell() + size - 24
            require(size >= 24 and stop <= end and len(groups) < 16, "bad group")
            yield from selected_info(stream, stop, form, groups + ((flags, record, preceding_topic),))
            preceding_topic = None
            continue
        require(stream.tell() + size <= end, "bad record size")
        preceding_topic = record if tag == b"DIAL" else None
        if record != form:
            stream.seek(size, 1)
            continue
        require(tag == b"INFO" and not flags and 0 < size <= 1048576, "unsupported INFO")
        require(len(groups) == 2 and groups[0][:2] == (int.from_bytes(b"DIAL", "little"), 0)
                and groups[1][1] == 7, "not a direct dialogue child")
        label, _, topic = groups[1]
        require(label == topic and label & 0xFFFFFF and label >> 24 <= form >> 24,
                "missing or mismatched DIAL parent")
        yield list(fields(read_exact(stream, size)))
    require(stream.tell() == end, "bad group boundary")


def check_response(parts, response, text):
    # Restrict the record shape instead of interpreting alternate sound routing.
    tags = [key for key, _ in parts]
    allowed = b"ENAM TRDA NAM1 NAM2 NAM3".split()
    require(all(key in allowed for key in tags) and len(tags) == len(set(tags))
            and tags == sorted(tags, key=allowed.index)
            and {b"ENAM", b"TRDA", b"NAM1"} <= set(tags), "unsupported or shared response")
    values = dict(parts)
    require(values[b"ENAM"] == bytes(4) and
            all(values.get(key, b"\0") == b"\0" for key in (b"NAM2", b"NAM3")),
            "unsupported response fields")
    require(1 <= response <= 255, "response number or metadata mismatch")
    expected = bytes.fromhex("ffffffff") + bytes([response]) + bytes.fromhex("00000000010000ffffffffffffffff")
    require(values[b"TRDA"] == expected, "response number or metadata mismatch")
    require(values[b"NAM1"] == text.encode() + b"\0", "response text mismatch")


def check_archive(path, plugin):
    # Read names only. Any asset in the plugin voice directory vetoes the whole pack.
    with path.open("rb") as stream:
        magic, version, kind, count, offset = struct.unpack("<4sI4sIQ", read_exact(stream, 24))
        require(magic == b"BTDX" and version in (1, 7, 8) and kind in (b"GNRL", b"DX10")
                and 0 < count <= 2000000 and 24 + 36 * count <= offset < path.stat().st_size,
                "unsupported archive index")
        extensions = []
        if kind == b"GNRL":
            for _ in range(count):
                ext, start, packed, raw, marker = struct.unpack("<4x4s8xQIII", read_exact(stream, 36))
                require(marker == 0xBAADF00D and 24 + 36 * count <= start
                        and start + (packed or raw) <= offset, "bad general archive entry")
                extensions.append(ext.rstrip(b"\0").lower())
        stream.seek(offset)
        for index in range(count):
            size, = struct.unpack("<H", read_exact(stream, 2))
            require(0 < size <= 1024, "bad archive name size")
            name = read_exact(stream, size).replace(b"\\", b"/").lower()
            require(b"\0" not in name and all(part and part not in (b".", b"..")
                                              and not part.endswith((b" ", b".")) for part in name.split(b"/")),
                    "ambiguous archive name")
            extension = extensions[index] if extensions else b"dds"
            require(name.rpartition(b".")[2] == extension, "archive name and entry disagree")
            require(plugin.encode() not in name.split(b"/"), "archived plugin assets present")
        require(not stream.read(1), "unexpected archive name data")


def check_media_and_overrides(data, plugin):
    # Enumerate directories directly so an access error cannot look like an empty glob.
    for path in data.iterdir():
        name = path.name.lower()
        if name.endswith(".ba2"):
            check_archive(path, plugin)
        elif name.endswith((".esp", ".esm", ".esl")) and name != plugin:
            with path.open("rb") as stream:
                _, masters = plugin_header(stream)
                require(plugin not in masters, "possible dialogue override in dependent plugin")
        elif name == "sound":
            for folder in path.iterdir():
                if folder.name.lower() == "voice":
                    require(all(item.name.lower() != plugin for item in folder.iterdir()),
                            "loose plugin assets present")


def audit(args):
    row = dict(info=args.info, plugin=args.plugin, speaker=args.speaker,
               speakerPlugin=args.speaker_plugin, voice=args.voice, text=args.text,
               author="sole-unvoiced-response")
    require(args.info != args.speaker and args.speaker != "00000014"
            and args.plugin.lower() != "synth.esp", "excluded identity")
    for value in row.values():
        require(value.strip() and all(ord(c) >= 32 for c in value) and len(value.encode()) <= 512, "invalid field")
    for name in (args.plugin, args.speaker_plugin):
        require(re.fullmatch(r"[A-Za-z0-9_][A-Za-z0-9_ .-]*\.es[pm]", name), "invalid plugin name")
    require(args.plugin.endswith(".esp"), "expected a regular ESP")
    for form in (args.info, args.speaker):
        require(re.fullmatch("[0-9A-F]{8}", form) and int(form[:2], 16) < 254
                and int(form[2:], 16), "expected full loaded form")
    order = args.order.read_text(encoding="utf-8-sig").splitlines()
    installed = {path.name for path in args.data.iterdir()}
    plugins = [name.lower() for name in installed if name.lower().endswith((".esp", ".esm", ".esl"))]
    require(len(plugins) == len(set(plugins)), "ambiguous plugin names")
    require(0 < len(order) <= 254 and len(set(name.lower() for name in order)) == len(order)
            and all(name in installed and name.lower().endswith((".esp", ".esm")) for name in order),
            "invalid full plugin list")
    earlier = set()
    for name in order:
        with (args.data / name).open("rb") as stream:
            flags, dependencies = plugin_header(stream)
            require(not flags & 0x200, "light plugin in full plugin list")
            require(set(dependencies) <= earlier, "missing or late master")
            earlier.add(name.lower())
    for form, name in ((args.info, args.plugin), (args.speaker, args.speaker_plugin)):
        index = int(form[:2], 16)
        require(index < len(order) and order[index] == name, "loaded origin mismatch")
    path = args.data / args.plugin
    with path.open("rb") as stream:
        flags, masters = plugin_header(stream)
        require(not flags,
                "unsupported plugin flags")
        disk_form = (len(masters) << 24) | int(args.info[2:], 16)
        records = selected_info(stream, path.stat().st_size, disk_form)
        parts = next(records, None)
        require(parts and next(records, None) is None, "missing or duplicate owned INFO")
        check_response(parts, args.response, args.text)
    check_media_and_overrides(args.data, args.plugin.lower())
    return row


def main():
    parser = argparse.ArgumentParser(description=__doc__, allow_abbrev=False)
    for name in ("data", "order"):
        parser.add_argument("--" + name, type=Path, required=True)
    for name in ("info", "plugin", "speaker", "speaker-plugin", "voice", "text"):
        parser.add_argument("--" + name, required=True)
    parser.add_argument("--response", type=int, required=True)
    parser.add_argument("--pcm", type=Path)
    parser.add_argument("--output", type=Path)
    parser.add_argument("--confirm-sole-unvoiced-response", action="store_true")
    args = parser.parse_args()
    try:
        row = audit(args)
        print("One matching direct response. No matching plugin voice assets in supplied names. Author verification required.")
        if args.output or args.pcm or args.confirm_sole_unvoiced_response:
            require(args.output and args.pcm and args.confirm_sole_unvoiced_response,
                    "preparation requires recording, new output directory and author confirmation")
            with args.pcm.open("rb") as stream:
                pcm = stream.read(96001)
            require(0 < len(pcm) <= 96000 and len(pcm) % 2 == 0, "invalid PCM length")
            # Headerless samples have no magic. Reject recognizable wrapped recordings.
            require(not pcm.startswith((b"RIFF", b"RIFX", b"RF64", b"BW64", b"riff", b"FORM",
                                        b"OggS", b"fLaC", b"ID3", b".snd", b"caff", b"FUZE",
                                        b"\x1a\x45\xdf\xa3", b"\x30\x26\xb2\x75"))
                    and pcm[4:8] != b"ftyp", "expected raw PCM without a container header")
            args.output.mkdir()
            with (args.output / (args.info + ".pcm")).open("xb") as clip:
                clip.write(pcm)
            with (args.output / "unvoiced-v1.json").open("x", encoding="utf-8") as manifest:
                json.dump([row], manifest, ensure_ascii=False)
            print("Prepared trusted flat pack. Recheck before use if the snapshot changes.")
    except (ValueError, OSError, struct.error) as error:
        parser.error(str(error))


if __name__ == "__main__":
    main()
