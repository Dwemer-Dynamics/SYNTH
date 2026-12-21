#!/usr/bin/env python3
"""Dump catalog facts from the seven official Fallout 4 masters into a private cache. Never modifies game files.

Reads NPC_ (with placements through ACHR and CELL), WEAP, ARMO, ALCH, MISC, BOOK, NOTE, TERM, QUST, FACT, LCTN,
map-marker REFR, PERK, OMOD and MGEF records, plus the KYWD, RACE, VTYP, CLAS and WRLD names they point to. Identity
is the owning plugin plus the 8-hex local FormID; the last official master in load order wins an override.

Only titles, names, identifiers and a few short perk/effect descriptions are kept. The cache is for candidate
building and the copy guard only; nothing from it is shipped.
"""
import argparse
import json
import struct
import sys
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))
from catalog_lib import outside_checkout, tool_module, write_jsonl  # noqa: E402

esm = tool_module('export-fallout-actors.py')
NAMED = ['WEAP', 'ARMO', 'ALCH', 'MISC', 'BOOK', 'NOTE', 'TERM', 'FACT', 'LCTN', 'PERK', 'OMOD', 'MGEF',
         'KYWD', 'RACE', 'VTYP', 'CLAS', 'WRLD', 'QUST', 'NPC_', 'CELL']
WANTED = {sig.encode() for sig in NAMED} | {b'TES4', b'ACHR', b'REFR'}
CELL_GROUPS = (6, 8, 9)


def zstring(value):
    return value.split(b'\0', 1)[0].decode('utf-8', errors='replace')


def dump_plugin(root, plugin):
    """Return one master's records keyed by type, with form references already resolved to plugin|local keys."""
    path = root / plugin
    data = path.read_bytes()
    tables = {}
    sources = []
    for table in ('strings', 'dlstrings', 'ilstrings'):
        labels, source, error = esm.strings(root, path.stem, table)
        tables.update(labels)
        sources += source
        if error:
            sources.append({'table': table, 'error': error})
    owners = [plugin]
    localized = False
    out = {sig: [] for sig in NAMED + ['ACHR', 'MARKER']}

    def key(value):
        slot = value >> 24
        if slot >= len(owners) or not value & 0xFFFFFF:
            return None
        return '%s|%08X' % (owners[slot], value & 0xFFFFFF)

    def text(value):
        if not value:
            return ''
        if localized and len(value) == 4:
            return tables.get(struct.unpack('<I', value)[0], '')
        return zstring(value)

    def ref(value):
        return key(struct.unpack('<I', value[:4])[0]) if len(value) >= 4 else None

    for offset, sig, flags, form, body, groups in esm.records(data, plugin, WANTED):
        if sig == b'REFR' and b'XMRK' not in body:
            continue
        parts = list(esm.fields(body))
        if sig == b'TES4':
            owners = [zstring(v) for k, v in parts if k == b'MAST'] + [plugin]
            localized = bool(flags & 0x80)
            continue
        values = {}
        for k, v in parts:
            values.setdefault(k, v)  # first occurrence; later DATA/DESC belong to nested entries
        row = {'key': key(form), 'export_plugin': plugin, 'editor_id': zstring(values.get(b'EDID', b'')),
               'deleted': bool(flags & 0x20)}
        cell = next((label for kind, label in reversed(groups) if kind in CELL_GROUPS), None)
        world = next((label for kind, label in reversed(groups) if kind == 1), None)
        name = sig.decode()
        if name == 'ACHR':
            out[name].append({'key': row['key'], 'base': ref(values.get(b'NAME', b'')),
                              'cell': key(cell) if cell else None, 'deleted': row['deleted'],
                              'starts_dead': bool(flags & 0x200)})
            continue
        row['name'] = text(values.get(b'FULL', b''))
        if name == 'REFR':
            tnam = values.get(b'TNAM', b'')
            out['MARKER'].append({**row, 'marker_type': tnam[0] if tnam else None,
                                  'world': key(world) if world else None, 'cell': key(cell) if cell else None})
            continue
        if b'KWDA' in values:
            kwda = values[b'KWDA']
            row['keywords'] = [key(v) for v in struct.unpack('<%dI' % (len(kwda) // 4), kwda)]
        if name in ('WEAP', 'ARMO'):
            row['nonplayable'] = bool(flags & 0x4)
        if name == 'NPC_':
            acbs = struct.unpack_from('<I', values[b'ACBS'])[0] if len(values.get(b'ACBS', b'')) >= 4 else 0
            row.update({'female': bool(acbs & 0x1), 'essential': bool(acbs & 0x2), 'unique': bool(acbs & 0x20),
                        'protected': bool(acbs & 0x800), 'race': ref(values.get(b'RNAM', b'')),
                        'voice': ref(values.get(b'VTCK', b'')), 'class': ref(values.get(b'CNAM', b'')),
                        'template': ref(values.get(b'TPLT', b'')),
                        'factions': [{'faction': ref(v), 'rank': struct.unpack_from('<b', v, 4)[0] if len(v) > 4 else 0}
                                     for k, v in parts if k == b'SNAM' and len(v) >= 5]})
        elif name == 'CELL':
            data_flags = values.get(b'DATA', b'\0')
            row.update({'interior': bool(data_flags[0] & 0x1), 'location': ref(values.get(b'XLCN', b'')),
                        'world': key(world) if world else None})
        elif name == 'LCTN':
            row['parent'] = ref(values.get(b'PNAM', b''))
        elif name == 'QUST':
            dnam = values.get(b'DNAM', b'')
            row.update({'flags': struct.unpack_from('<H', dnam)[0] if len(dnam) >= 2 else 0,
                        'filter': zstring(values.get(b'FLTR', b'')),
                        'stages': sorted({struct.unpack_from('<H', v)[0] for k, v in parts if k == b'INDX' and len(v) >= 2})})
        elif name == 'FACT':
            fact = values.get(b'DATA', b'')
            row['flags'] = struct.unpack_from('<I', fact)[0] if len(fact) >= 4 else 0
        elif name == 'PERK':
            perk = values.get(b'DATA', b'')
            row.update({'description': text(values.get(b'DESC', b'')),
                        'level': perk[1] if len(perk) > 1 else None, 'ranks': perk[2] if len(perk) > 2 else None,
                        'playable': bool(perk[3]) if len(perk) > 3 else None})
        elif name == 'OMOD':
            row.update({'description': text(values.get(b'DESC', b'')),
                        'legendary': row['editor_id'].lower().startswith('mod_legendary')})
        elif name == 'MGEF':
            row.update({'description': text(values.get(b'DNAM', b'')),
                        'legendary': 'legendary' in row['editor_id'].lower()})
        out[name].append(row)
    return {'plugin': plugin, 'sha256': esm.digest(path), 'masters': owners[:-1], 'localized': localized,
            'strings_sources': sources, 'records': out}


def merge(parts_dir, dump_dir):
    """Apply official load-order overrides and write one jsonl per record type plus a manifest."""
    parts = [json.loads((parts_dir / (plugin + '.json')).read_text(encoding='utf-8')) for plugin in esm.PLUGINS]
    winners = {}
    placements = {}
    for part in parts:
        for sig, rows in part['records'].items():
            for row in rows:
                if sig == 'ACHR':
                    placements.setdefault(row['key'], {}).update(row)
                elif row['key']:
                    winners.setdefault(sig, {})[row['key']] = row
    cells = winners.get('CELL', {})
    names = {k: r['name'] or r['editor_id'] for sig in ('LCTN', 'WRLD', 'FACT', 'RACE', 'VTYP', 'CLAS', 'KYWD')
             for k, r in winners.get(sig, {}).items()}
    by_base = {}
    for achr in placements.values():
        if achr['deleted'] or not achr['base']:
            continue
        cell = cells.get(achr['cell'] or '', {})
        label = cell.get('name') or cell.get('editor_id') or ''
        location = names.get(cell.get('location') or '', '')
        by_base.setdefault(achr['base'], []).append({'ref': achr['key'], 'cell': label, 'location': location,
                                                     'world': names.get(cell.get('world') or '', ''),
                                                     'starts_dead': achr['starts_dead']})
    counts = {}
    for sig, rows in winners.items():
        out = []
        for row in rows.values():
            if sig == 'NPC_':
                row = {**row, 'placements': by_base.get(row['key'], []),
                       'race_name': names.get(row['race'] or '', ''), 'voice_name': names.get(row['voice'] or '', ''),
                       'class_name': names.get(row['class'] or '', ''),
                       'factions': [{**f, 'name': names.get(f['faction'] or '', '')} for f in row['factions']]}
            elif 'keywords' in row:
                row = {**row, 'keyword_ids': [names.get(k or '', '') for k in row['keywords']]}
            if sig in ('LCTN', 'CELL'):
                row = {**row, 'parent_name': names.get(row.get('parent') or row.get('location') or '', '')}
            out.append(row)
        out.sort(key=lambda r: r['key'])
        write_jsonl(dump_dir / (sig + '.jsonl'), out)
        counts[sig] = len(out)
    manifest = {'schema': 'synth.catalog-dump.v1', 'plugins': [{k: p[k] for k in ('plugin', 'sha256', 'masters',
                'localized', 'strings_sources')} for p in parts], 'counts': counts,
                'note': 'Private cache of official master metadata. Never ship or commit.'}
    (dump_dir / 'manifest.json').write_text(json.dumps(manifest, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')
    return counts


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--data', type=Path, required=True, help='Fallout 4 Data folder (read only)')
    parser.add_argument('--cache', type=Path, required=True, help='Catalog cache root, outside the checkout')
    parser.add_argument('--plugin', action='append', choices=esm.PLUGINS, help='Dump only these masters (repeatable)')
    parser.add_argument('--force', action='store_true', help='Re-dump masters that already have a cached part')
    args = parser.parse_args()
    cache = outside_checkout(args.cache, parser)
    if cache.is_relative_to(args.data.resolve()):
        parser.error('Cache must be outside the game data folder')
    parts_dir = cache / 'dump' / 'parts'
    parts_dir.mkdir(parents=True, exist_ok=True)
    missing = [p for p in esm.PLUGINS if not (args.data / p).is_file()]
    if missing:
        raise SystemExit('Official masters unavailable: ' + ', '.join(missing))
    for plugin in args.plugin or esm.PLUGINS:
        target = parts_dir / (plugin + '.json')
        if target.is_file() and not args.force:
            continue
        try:
            part = dump_plugin(args.data, plugin)
        except (ValueError, KeyError, IndexError, OSError, struct.error) as error:
            raise SystemExit('Dump refused %s: %s: %s' % (plugin, type(error).__name__, error))
        target.write_text(json.dumps(part, ensure_ascii=False) + '\n', encoding='utf-8')
        print(json.dumps({'plugin': plugin, 'records': {k: len(v) for k, v in part['records'].items() if v}}))
    if all((parts_dir / (p + '.json')).is_file() for p in esm.PLUGINS):
        print(json.dumps({'merged': merge(parts_dir, cache / 'dump')}))


if __name__ == '__main__':
    main()
