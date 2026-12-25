"""Build the Create Character catalog (server/resources/creator.json) from an installed Fallout4.esm.

Reads only Fallout4.esm and its English string table; never writes to the game folder. The catalog lists:
- faces: appearance donors keyed by Fallout4.esm local ID, [race, sex, preset number]. Human faces are the
  character-creation presets; Ghoul faces are the only non-templated adult ghoul faces in the master (male only).
- outfits: vanilla OTFT presets whose every piece resolves to one playable, named, non-power-armor ARMO with
  non-overlapping slots, [label, [piece ids]]. A leveled entry is represented by its first listed armor.
- items: playable, named, script-free ARMO/WEAP/ALCH/AMMO/MISC records, [name, category, slot mask, weight, value].
  Misc records are junk with scrap components, or everyday loot that has none (EVERYDAY_MISC).
"""
from pathlib import Path
import argparse
import json
import struct
import zlib

MASTER = 'Fallout4.esm'
HUMAN_RACE = 0x013746
GHOUL_RACE = 0x0EAFB6
CATEGORIES = {b'ARMO': 'Apparel', b'WEAP': 'Weapons', b'AMMO': 'Ammunition', b'ALCH': 'Aid', b'MISC': 'Misc'}
WANTED = {b'NPC_', b'OTFT', b'LVLI', b'KYWD', b'RACE'} | set(CATEGORIES)
NON_PLAYABLE = 0x4  # ARMO/WEAP/AMMO record flag
CAPS = 0x00000F
# Mod parts, workshop shipments and companion-only ammo are not carried items.
SKIPPED_PREFIXES = ('miscmod_', 'shipment_', 'companionammo', 'vrworkshop', 'cc_', 'skin', 'old')
# Obsolete, stand-in and quest-only records.
SKIPPED_TERMS = ('obsolete', '_fake', 'mq102pipboy')
# Apparel a human cannot wear: creature-only pieces and Dogmeat's gear.
UNWEARABLE_KEYWORDS = ('playerCannotEquip', 'ClothingDogmeat')
TECHNICAL_WEAPONS = ('dummy', 'unarmed', 'mortar', 'beacon', 'signal', 'relay', 'artillery', 'nukemissile', 'fatmanbomb',
                     'test', 'debug')
# Everyday loot with no scrap components; the other component-free misc records are quest or puzzle items.
EVERYDAY_MISC = ('bobbypin', 'napkinclean', 'subwayticket', 'stingwingbarb', 'overduebook', 'comicburnt', 'bookburnt',
                 'magazineburnt', 'folderpapers01', 'lunchboxkids01', 'botmodel')


def fields(data):
    """Subrecords of one record body; XXXX carries the size of the next oversized field."""
    offset, large = 0, None
    while offset < len(data):
        tag, size = struct.unpack_from('<4sH', data, offset)
        offset += 6
        if tag == b'XXXX':
            large = struct.unpack_from('<I', data, offset)[0]
            offset += size
            continue
        if large is not None:
            size, large = large, None
        yield tag, data[offset:offset + size]
        offset += size


def records(buffer):
    """Every wanted top-level record of the master, decompressed."""
    found = {}

    def walk(start, end):
        offset = start
        while offset < end:
            tag, size, flags, form = struct.unpack_from('<4sIII', buffer, offset)
            if tag == b'GRUP':
                walk(offset + 24, offset + size)
                offset += size
                continue
            if tag in WANTED:
                body = buffer[offset + 24:offset + 24 + size]
                if flags & 0x40000:
                    body = zlib.decompress(body[4:])
                found[form] = (tag, flags, list(fields(body)))
            offset += 24 + size

    walk(0, len(buffer))
    return found


def strings(path):
    """Fallout4_en.STRINGS from the Interface archive (BA2 GNRL), as {id: text}."""
    data = path.read_bytes()
    _, _, kind, count, names = struct.unpack_from('<4sI4sIQ', data, 0)
    if kind != b'GNRL':
        raise ValueError('Expected a general BA2 archive')
    entries = [struct.unpack_from('<I4sIIQIII', data, 24 + 36 * i) for i in range(count)]
    offset = names
    for entry in entries:
        length = struct.unpack_from('<H', data, offset)[0]
        name = data[offset + 2:offset + 2 + length].decode('latin1').lower()
        offset += 2 + length
        if name.endswith('fallout4_en.strings'):
            start, packed, size = entry[4], entry[5], entry[6]
            blob = zlib.decompress(data[start:start + packed]) if packed else data[start:start + size]
            total = struct.unpack_from('<I', blob, 0)[0]
            base = 8 + total * 8
            table = {}
            for i in range(total):
                key, at = struct.unpack_from('<II', blob, 8 + i * 8)
                end = blob.index(b'\0', base + at)
                table[key] = blob[base + at:end].decode('cp1252')
            return table
    raise ValueError('Fallout4_en.STRINGS not found')


def build(data_dir):
    master = records((data_dir / MASTER).read_bytes())
    text = strings(data_dir / 'Fallout4 - Interface.ba2')

    def get(form_fields, tag):
        return next((value for key, value in form_fields if key == tag), None)

    def editor(form_fields):
        value = get(form_fields, b'EDID')
        return value.split(b'\0')[0].decode('latin1') if value else ''

    def name(form_fields):
        value = get(form_fields, b'FULL')
        return ' '.join(text.get(struct.unpack('<I', value)[0], '').split()) if value and len(value) == 4 else ''

    keywords = {form: editor(body) for form, (tag, _, body) in master.items() if tag == b'KYWD'}
    races = {form: editor(body) for form, (tag, _, body) in master.items() if tag == b'RACE'}

    def worn_by_creature(form_fields):
        race = get(form_fields, b'RNAM')
        return bool(race) and 'SuperMutant' in races.get(struct.unpack('<I', race)[0], '')

    def has_keyword(form_fields, word):
        value = get(form_fields, b'KWDA')
        return bool(value) and any(keywords.get(key) == word
                                   for key in struct.unpack(f'<{len(value) // 4}I', value))

    def slot_mask(form_fields):
        value = get(form_fields, b'BOD2')
        return struct.unpack_from('<I', value, 0)[0] if value else 0

    items, named = {}, set()
    for form, (tag, flags, body) in sorted(master.items()):
        if tag not in CATEGORIES or form > 0xFFFFFF:
            continue
        label, edid = name(body), editor(body).lower()
        if (not label or get(body, b'VMAD') or edid.startswith(SKIPPED_PREFIXES) or any(term in edid for term in SKIPPED_TERMS)
                or (tag in (b'ARMO', b'WEAP', b'AMMO') and flags & NON_PLAYABLE)
                or (tag == b'ARMO' and (not slot_mask(body) or has_keyword(body, 'ArmorTypePower') or worn_by_creature(body)
                                        or any(has_keyword(body, word) for word in UNWEARABLE_KEYWORDS)))
                or (tag == b'MISC' and form != CAPS and get(body, b'CVPA') is None and 'junk' not in edid
                    and not edid.startswith(EVERYDAY_MISC))):
            continue
        if tag == b'MISC' and form == CAPS:
            label = 'Bottle Caps'
        weight = value = 0
        data = get(body, b'DATA')
        # ARMO, MISC and AMMO DATA start with value then weight; ALCH keeps weight in DATA and value in ENIT.
        # Weapon weight and value live in instance data and stay 0 (unknown).
        if tag in (b'ARMO', b'MISC', b'AMMO') and data and len(data) >= 8:
            value, weight = struct.unpack_from('<If', data, 0)
        elif tag == b'ALCH' and data and len(data) >= 4:
            weight = struct.unpack_from('<f', data, 0)[0]
            effects = get(body, b'ENIT')
            value = struct.unpack_from('<i', effects, 0)[0] if effects and len(effects) >= 4 else 0
        # Survival status effects are weightless ALCH records; quest and scripted-event weapons carry technical names.
        if (tag == b'ALCH' and weight <= 0) or (tag == b'WEAP' and any(term in edid or term in label.lower()
                                                                     for term in TECHNICAL_WEAPONS)):
            continue
        if (CATEGORIES[tag], label) in named:
            continue
        named.add((CATEGORIES[tag], label))
        items[f'{form:06X}'] = [label[:120], 'Caps' if form == CAPS else CATEGORIES[tag], slot_mask(body) if tag == b'ARMO' else 0,
                                round(weight, 2), value]

    def first_armor(form, depth=0):
        entry = master.get(form)
        if not entry or depth > 4:
            return None
        tag, _, body = entry
        if tag == b'ARMO':
            return form
        if tag == b'LVLI':
            for key, value in body:
                if key == b'LVLO':
                    found = first_armor(struct.unpack_from('<I', value, 4)[0], depth + 1)
                    if found:
                        return found
        return None

    outfits, seen = {}, set()
    for form, (tag, _, body) in sorted(master.items()):
        value = get(body, b'INAM') if tag == b'OTFT' else None
        if not value:
            continue
        pieces, slots = [], 0
        for entry in struct.unpack(f'<{len(value) // 4}I', value):
            armor = first_armor(entry)
            key = f'{armor:06X}' if armor is not None else ''
            if key not in items:
                pieces = []
                break
            if items[key][2] & slots:
                continue
            slots |= items[key][2]
            pieces.append(key)
        signature = tuple(sorted(pieces))
        if not pieces or signature in seen:
            continue
        seen.add(signature)
        # Outfits have no display name; the body piece leads, as in the Pip-Boy.
        ordered = sorted(pieces, key=lambda key: -(items[key][2] & 0x808 != 0))
        outfits[f'{form:06X}'] = [' + '.join(items[key][0] for key in ordered)[:160], ordered]

    faces, counts = {}, {}
    for form, (tag, _, body) in sorted(master.items()):
        if tag != b'NPC_':
            continue
        acbs, race = get(body, b'ACBS'), get(body, b'RNAM')
        if not acbs or not race or get(body, b'TPTA') or get(body, b'VMAD'):
            continue
        flags = struct.unpack_from('<I', acbs, 0)[0]
        race = struct.unpack('<I', race)[0]
        edid = editor(body)
        human = race == HUMAN_RACE and flags & 0x4 and edid.startswith('Preset')
        ghoul = race == GHOUL_RACE and edid.startswith('EncTriggermanGhoulFace')
        if not (human or ghoul) or not get(body, b'PNAM'):
            continue
        group = ('Human' if human else 'Ghoul', 'Female' if flags & 0x1 else 'Male')
        counts[group] = counts.get(group, 0) + 1
        faces[f'{form:06X}'] = [*group, counts[group]]
    return {'faces': faces, 'outfits': outfits, 'items': items}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--data', type=Path, required=True, help='Fallout 4 Data folder (read only)')
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--check', action='store_true', help='Fail if --output differs from a fresh build; write nothing')
    args = parser.parse_args()
    catalog = build(args.data)
    text = json.dumps(catalog, separators=(',', ':'), ensure_ascii=False) + '\n'
    if args.check:
        if args.output.read_text(encoding='utf-8') != text:
            raise SystemExit(f'{args.output} is out of date; run without --check')
    else:
        args.output.write_text(text, encoding='utf-8', newline='\n')
    print(f"faces={len(catalog['faces'])} outfits={len(catalog['outfits'])} items={len(catalog['items'])}")
