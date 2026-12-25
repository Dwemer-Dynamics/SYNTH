#!/usr/bin/env python3
"""Join the private game dump and wiki cache into per-entity candidates and a gap report against shipped data.

Categories: bios (named cast), creature_bios, npc_lore (person articles), topic_lore (locations and creatures),
items (weapons, armour, consumables, misc, magazines, legendary effects), quests, factions, perks, gestures (idles
that dialogue plays on the speaker) and ties (RELA relationships). An entity that
SYNTH already ships (by plugin + local FormID, or by World Knowledge topic/alias) is counted as covered and gets
no candidate. Wiki pages are joined by editor ID or FormID from the infobox first, then by a unique name match.

Writes <out>/candidates/<category>.jsonl, <out>/wanted_titles/<category>.txt (unmatched names to fetch with
fetch_wiki.py --titles) and <out>/gap_report.json. Reads repo data read-only.
"""
import argparse
import csv
import json
import re
import sys
from collections import Counter, defaultdict
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))
from catalog_lib import DATA, name_key, outside_checkout, read_jsonl, tool_module, write_jsonl  # noqa: E402

articles = tool_module('build-fallout-npc-articles.py')
HUMANOID = {'Human': 'human', 'Ghoul': 'ghoul', 'SuperMutantRace': 'super_mutant', 'Gen 1 Synth': 'synth',
            'Gen 2 Synth': 'synth', 'MrHandy': 'robot', 'Protectron': 'robot', 'Assaultron': 'robot',
            'SentryBot': 'robot', 'EyeBot': 'robot', 'RoboBrain': 'robot', 'Robobrain': 'robot',
            'Liberty Prime': 'robot', 'DogmeatRace': 'dog'}
NOT_CREATURE = set(HUMANOID) | {'PowerArmor', 'Vertibird', 'Bubble Turret', 'Tripod Turret', 'Workshop Turret',
                                'Spotlight', 'Indexer', 'AlienRace', 'Swarm'}
GENERIC_NAME = re.compile(r'^(raider|settler|gunner|scavenger|trapper|caravan|guard|provisioner|synth|courser|'
                          r'knight|paladin|scribe|lancer|initiate|minuteman|minutemen|child of atom|disciple|operator|'
                          r'pack |triggerman|super mutant|feral|ghoul|robot|protectron|assaultron|eyebot|mr\.? handy|'
                          r'mister handy|sentry bot|turret|merchant|citizen|resident|farmer|scientist|doctor|'
                          r'vault dweller|security|diamond city|goodneighbor|brotherhood|institute|railroad|'
                          r'harbormen?|trapper|bandit|mercenary|drifter|wastelander|traveler|refugee|cultist|'
                          r'nuka-world|mutant|rust devil|forged|triggermen|survivor|officer|baker|announcer|'
                          r'police chief|spare)\b', re.I)
# FACT names that are script groupings rather than in-world organisations.
INTERNAL_FACTION = re.compile(r'faction|_| -- |generic|dialogue|diaogue|player|people|npc|vendor|clerk|quest|merchant|'
                              r'allied|post-mq|turret|galactic zone|pack$|^just |^for |^no |^make |^prevent |^block |'
                              r'^gives |^after |^consider |^don.t |^ghouls |^allies |["(/+,&]', re.I)
CUT = re.compile(r'^(zz|test|cut|xxx|dummy|deleted|debug)|cut$|_cut_|test', re.I)
FOOD = {'ObjectTypeFood', 'FruitOrVegetable', 'ObjectTypeCaffeinated'}
DRINK = {'ObjectTypeDrink', 'ObjectTypeNukaCola', 'ObjectTypeWater', 'ObjectTypeAlcohol'}
CHEM = {'ObjectTypeChem', 'ObjectTypeStimpak', 'CA_ObjType_ChemBad'}


def comparable(value):
    """Topic comparison key: game qualifiers and a leading article dropped, as World Knowledge compares topics."""
    return articles.comparable(re.sub(r'^the ', '', name_key(value)))


def wiki_index(wiki_dir):
    """Index cached wiki pages by editor ID, local FormID and loose name key, for both hosts."""
    by_edid, by_id, by_name = {}, defaultdict(list), defaultdict(list)
    for path in sorted((wiki_dir / 'pages').glob('*/*/*.json')):
        page = json.loads(path.read_text(encoding='utf-8'))
        if page.get('missing'):
            continue
        box = page['infobox']
        for field in ('edid', 'editor id', 'editorid', 'base edid'):
            for value in re.split(r'[\s/,]+', box.get(field, '')):
                if value:
                    by_edid.setdefault(value.lower(), page)
        for field in ('formid', 'baseid', 'base id', 'refid', 'ref id', 'form id'):
            for value in re.findall(r'[0-9A-Fa-f]{6,8}', box.get(field, '')):
                by_id[value[-6:].upper()].append(page)
        for title in {page['source']['title'], page['requested_title']}:
            by_name[name_key(title)].append(page)
    return by_edid, by_id, by_name


def match(index, editor_ids, local_ids, name, wanted_category=None):
    """Return (page, how) for the best wiki match, or (None, None)."""
    by_edid, by_id, by_name = index
    for edid in editor_ids:
        if edid and edid.lower() in by_edid:
            return by_edid[edid.lower()], 'editor_id'
    key = name_key(name)
    for local in local_ids:
        pages = [p for p in by_id.get(local[-6:], []) if name_key(p['source']['title']) == key or not key]
        if len(pages) >= 1:
            return pages[0], 'form_id'
    pages = by_name.get(key, [])
    if wanted_category:
        pages = [p for p in pages if any(wanted_category in c.lower() for c in p['categories'])] or pages
    if len(pages) == 1:
        return pages[0], 'name'
    return None, None


def wiki_ref(page, how):
    if not page:
        return None
    box = {k: v for k, v in page['infobox'].items() if not k.startswith('image') and k not in ('games', 'icon')}
    return {**{k: page['source'][k] for k in ('title', 'source_url', 'revision_id', 'permanent_url', 'license',
                                              'license_url', 'retrieved_at', 'attribution')},
            'host': page['host'], 'match': how, 'categories': page['categories'], 'infobox': box, 'text': page['text']}


def shipped(root):
    pack = json.loads((root / 'fallout4_content_pack.json').read_text(encoding='utf-8'))
    # Every other fallout4_content catalog pack (cast, creatures) also covers the actors it maps.
    templates = list(pack['npcs'])
    for manifest in sorted((root / 'catalog-packs').glob('*.json')):
        listed = json.loads(manifest.read_text(encoding='utf-8'))
        if listed.get('kind') == 'fallout4_content':
            for name in listed['files']:
                if name != 'fallout4_content_pack.json':
                    templates += json.loads((root / name).read_text(encoding='utf-8'))['npcs']
    npc_keys = set()
    npc_names = set()
    creature_keys = set()
    # Pack templates deliberately left without a person article (build-fallout-npc-articles.py EXCLUDED).
    article_excluded = set()
    for npc in templates:
        if npc.get('mapping_kind') == 'reference':
            keys = {'%s|%s' % (npc['plugin'], npc['reference_local_formid'])}
        else:
            keys = {'%s|%s' % (npc['plugin'], form) for form in [npc['baseid']] + npc.get('base_aliases', [])}
        if npc['is_nonverbal_creature']:
            creature_keys |= keys
            continue
        npc_names.add(comparable(npc['display_name']))
        npc_keys |= keys
        if npc['npc_name'] in articles.EXCLUDED:
            article_excluded |= keys
    with (root / 'fallout_worldknowledge_parity_v1.csv').open(encoding='utf-8', newline='') as stream:
        lore = list(csv.DictReader(stream))
    topics = {}
    for row in lore:
        for name in [row['topic']] + [a for a in re.split(r'\s*[,;|]\s*', row['aliases']) if a]:
            topics.setdefault(comparable(name), row)
    rules = json.loads((root / 'fallout_quest_knowledge_rules.json').read_text(encoding='utf-8'))
    sql = (root / 'fallout4_creature_bio_templates.sql').read_text(encoding='utf-8')
    gestures = (root.parent / 'managers' / 'DialogueManager' / 'GestureCatalog.php').read_text(encoding='utf-8')
    gesture_keys = {'Fallout4.esm|%08X' % int(form, 16) for form in re.findall(r"'0x([0-9A-Fa-f]{6})'", gestures)}
    for path in sorted((root.parent / 'resources' / 'gestures').glob('*.csv')):
        with path.open(encoding='utf-8', newline='') as stream:
            gesture_keys |= {'%s|%s' % (row['mod'], row['animation'].upper()) for row in csv.DictReader(stream)}
    return {'npc_keys': npc_keys, 'npc_names': npc_names, 'article_excluded': article_excluded, 'topics': topics,
            'creature_keys': creature_keys,
            'item_keys': {'%s|%s' % (i['plugin'], i['baseid']) for i in pack['items']},
            'quest_keys': {q['quest_key'].lower() for q in rules['quests']},
            'creature_races': set(re.findall(r"'([A-Za-z0-9_]+Race)', NULL\)", sql)),
            'gesture_keys': gesture_keys}


def usable(row):
    return row.get('name') and not row['deleted'] and not CUT.search(row['editor_id']) and '[' not in row['name']


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--cache', type=Path, required=True, help='Catalog cache root (holds dump/ and wiki/)')
    parser.add_argument('--out', type=Path, help='Output folder (default <cache>/candidates-run)')
    args = parser.parse_args()
    cache = outside_checkout(args.cache, parser)
    out = outside_checkout(args.out or cache / 'candidates-run', parser)
    dump = {sig: read_jsonl(cache / 'dump' / (sig + '.jsonl')) for sig in
            ('NPC_', 'WEAP', 'ARMO', 'ALCH', 'MISC', 'BOOK', 'OMOD', 'QUST', 'FACT', 'LCTN', 'MARKER', 'RACE', 'PERK',
             'IDLE', 'RELA', 'INFO')}
    if not dump['NPC_']:
        raise SystemExit('No dump found under %s/dump; run dump_records.py first' % cache)
    # Dialogue lines per actor (INFO speaker or GetIsID condition) and per speaker idle.
    lines, idle_uses = Counter(), Counter()
    for info in dump['INFO']:
        for actor in {info['speaker']} | {s['key'] for s in info['speaker_ids']}:
            if actor:
                lines[actor] += 1
        if info['speaker_idle']:
            idle_uses[info['speaker_idle']] += 1
    index = wiki_index(cache / 'wiki')
    have = shipped(DATA)
    candidates = defaultdict(list)
    report = {}

    def tally(category, sub, covered, row=None):
        entry = report.setdefault(category, {'total': 0, 'covered': 0, 'missing': 0, 'missing_with_wiki': 0,
                                             'by_subcategory': {}})
        bucket = entry['by_subcategory'].setdefault(sub, Counter(total=0, covered=0, missing=0, missing_with_wiki=0))
        for target in (entry, bucket):
            target['total'] += 1
            target['covered' if covered else 'missing'] += 1
            if not covered and row and row.get('wiki'):
                target['missing_with_wiki'] += 1
        if not covered:
            candidates[category].append({'category': category, 'subcategory': sub, **row})

    # Named cast: one group per display name; covered when any form is shipped.
    groups = defaultdict(list)
    for npc in dump['NPC_']:
        if usable(npc) and npc['unique'] and npc['race_name'] in HUMANOID and not GENERIC_NAME.match(npc['name']):
            groups[npc['name']].append(npc)
    for name, forms in sorted(groups.items()):
        keys = [f['key'] for f in forms]
        refs = [p['ref'] for f in forms for p in f['placements']]
        covered = bool(have['npc_keys'] & set(keys + refs)) or comparable(name) in have['npc_names']
        placements = [p for f in forms for p in f['placements']]
        # Every placement starting dead means a corpse, not a speaking character.
        state = 'dead' if placements and all(p.get('starts_dead') for p in placements) else (
            'placed' if placements else 'unplaced')
        page, how = match(index, [f['editor_id'] for f in forms], [k.split('|')[1] for k in keys + refs], name,
                          'characters')
        lead = max(forms, key=lambda f: (bool(f['placements']), f['essential'], len(f['factions'])))
        facts = {'race': lead['race_name'], 'kind': HUMANOID[lead['race_name']], 'female': lead['female'],
                 'voice_type': lead['voice_name'], 'class': lead['class_name'], 'essential': lead['essential'],
                 'factions': sorted({f['name'] for f in lead['factions'] if f['name']}),
                 'placements': [{k: p[k] for k in ('cell', 'location', 'world')} for p in placements][:6],
                 'starts_dead': state == 'dead', 'dialogue_lines': sum(lines[k] for k in keys),
                 'era_hint': 'prewar' if re.search(r'prewar|pre_war|mq101', ' '.join(f['editor_id'] for f in forms), re.I)
                 else 'postwar'}
        row = {'key': lead['key'], 'keys': keys, 'references': refs[:12], 'display_name': name,
               'editor_ids': [f['editor_id'] for f in forms], 'facts': facts, 'wiki': wiki_ref(page, how)}
        tally('bios', state, covered, row)
        person = (have['topics'].get(comparable(name), {}).get('category') == 'person'
                  or bool(have['article_excluded'] & set(keys + refs)))
        tally('npc_lore', 'has_bio' if covered else 'no_bio', person, row)

    # Creature types: one template per creature race actually used by named or generic actors.
    races = {r['key']: r for r in dump['RACE']}
    used = Counter(n['race'] for n in dump['NPC_'] if not n['deleted'] and n['race_name'] not in NOT_CREATURE)
    mapped_races = {n['race'] for n in dump['NPC_'] if n['key'] in have['creature_keys']}
    for race_key in sorted(used):
        race = races.get(race_key)
        if not race or not race['editor_id']:
            continue
        page, how = match(index, [], [], race['name'] or race['editor_id'], 'creatures')
        row = {'key': race_key, 'display_name': race['name'] or race['editor_id'], 'editor_ids': [race['editor_id']],
               'facts': {'actors_using_race': used[race_key]}, 'wiki': wiki_ref(page, how)}
        tally('creature_bios', race_key.split('|')[0],
              race['editor_id'] in have['creature_races'] or race_key in mapped_races, row)

    # Topic lore: named locations and map markers (deduplicated by name), plus wiki creature pages.
    places = {}
    for row in dump['LCTN'] + dump['MARKER']:
        if usable(row):
            places.setdefault(comparable(row['name']), row)
    for key, place in sorted(places.items()):
        page, how = match(index, [place['editor_id']], [], place['name'], 'locations')
        row = {'key': place['key'], 'display_name': place['name'], 'editor_ids': [place['editor_id']],
               'facts': {'parent': place.get('parent_name', ''), 'map_marker': 'marker_type' in place},
               'wiki': wiki_ref(page, how)}
        tally('topic_lore', 'location', key in have['topics'], row)
    creature_pages = {}
    for pages in index[2].values():
        for page in pages:
            title = page['source']['title']
            if any('creatures' in c.lower() for c in page['categories']) and not re.search(r'^Fallout|Creation', title):
                creature_pages.setdefault(name_key(page['source']['title']), page)
    for key, page in sorted(creature_pages.items()):
        row = {'key': None, 'display_name': page['source']['title'], 'editor_ids': [], 'facts': {},
               'wiki': wiki_ref(page, 'category')}
        tally('topic_lore', 'creature', comparable(key) in have['topics'], row)

    # Items by record type; consumables split by keyword; legendary effects by unique name.
    for sig, sub in (('WEAP', 'weapon'), ('ARMO', 'armor'), ('ALCH', None), ('MISC', 'misc'), ('BOOK', 'book')):
        seen = set()
        for item in dump[sig]:
            if not usable(item) or item.get('nonplayable') or (item['key'], item['name']) in seen:
                continue
            seen.add((item['key'], item['name']))
            kinds = set(item.get('keyword_ids', []))
            bucket = sub or ('chem' if kinds & CHEM else 'drink' if kinds & DRINK else 'food' if kinds & FOOD else
                             'consumable')
            if sig == 'BOOK':
                bucket = 'magazine' if any('Perkmag' in k or 'PerkMag' in k for k in kinds) or ' magazine' in item['name'].lower() else 'book'
            page, how = match(index, [item['editor_id']], [item['key'].split('|')[1]], item['name'], 'items')
            row = {'key': item['key'], 'display_name': item['name'], 'editor_ids': [item['editor_id']],
                   'facts': {'record': sig, 'keywords': sorted(k for k in kinds if k)[:12]}, 'wiki': wiki_ref(page, how)}
            tally('items', bucket, item['key'] in have['item_keys'], row)
    legendary = {}
    for mod in dump['OMOD']:
        if usable(mod) and mod['legendary']:
            legendary.setdefault(mod['name'], mod)
    for name, mod in sorted(legendary.items()):
        row = {'key': mod['key'], 'display_name': name, 'editor_ids': [mod['editor_id']],
               'facts': {'record': 'OMOD', 'effect_summary': mod['description']}, 'wiki': None}
        tally('items', 'legendary_effect', False, row)

    for quest in dump['QUST']:
        if not usable(quest):
            continue
        page, how = match(index, [quest['editor_id']], [quest['key'].split('|')[1]], quest['name'], 'quests')
        filt = quest['filter'].strip('\\').split('\\')[0].lower() or 'unfiled'
        row = {'key': quest['key'], 'display_name': quest['name'], 'editor_ids': [quest['editor_id']],
               'facts': {'filter': quest['filter'], 'stage_count': len(quest['stages'])}, 'wiki': wiki_ref(page, how)}
        tally('quests', filt, quest['key'].lower() in have['quest_keys'], row)

    seen = set()
    for faction in dump['FACT']:
        if not usable(faction) or comparable(faction['name']) in seen or INTERNAL_FACTION.search(faction['name']):
            continue
        seen.add(comparable(faction['name']))
        page, how = match(index, [faction['editor_id']], [], faction['name'])
        row = {'key': faction['key'], 'display_name': faction['name'], 'editor_ids': [faction['editor_id']],
               'facts': {}, 'wiki': wiki_ref(page, how)}
        tally('factions', 'named', comparable(faction['name']) in have['topics'], row)

    for perk in dump['PERK']:
        if not usable(perk) or not perk['playable']:
            continue
        page, how = match(index, [perk['editor_id']], [perk['key'].split('|')[1]], perk['name'], 'perks')
        row = {'key': perk['key'], 'display_name': perk['name'], 'editor_ids': [perk['editor_id']],
               'facts': {'level': perk['level'], 'ranks': perk['ranks'], 'effect_summary': perk['description']},
               'wiki': wiki_ref(page, how)}
        tally('perks', perk['key'].split('|')[0], comparable(perk['name']) in have['topics'], row)

    # Gestures: idles that official dialogue plays on the speaker; covered when GestureCatalog.php cues them.
    idles = {i['key']: i for i in dump['IDLE']}
    for key, uses in sorted(idle_uses.items()):
        idle = idles.get(key, {})
        row = {'key': key, 'display_name': idle.get('editor_id', ''), 'editor_ids': [idle.get('editor_id', '')],
               'facts': {k: idle.get(k) for k in ('event', 'file', 'behavior', 'parent_editor_id')} | {
                   'dialogue_uses': uses}, 'wiki': None}
        tally('gestures', key.split('|')[0], key in have['gesture_keys'], row)

    # Ties: relationship records between actors; none ship yet.
    for rela in dump['RELA']:
        if rela['deleted'] or not rela['parent'] or not rela['child']:
            continue
        row = {'key': rela['key'], 'display_name': '%s / %s' % (rela['parent_name'], rela['child_name']),
               'editor_ids': [rela['editor_id']],
               'facts': {k: rela[k] for k in ('parent', 'child', 'rank_name', 'secret', 'association_editor_id')} | {
                   'both_have_bio': rela['parent'] in have['npc_keys'] and rela['child'] in have['npc_keys']},
               'wiki': None}
        tally('ties', rela['association_editor_id'] or 'unknown', False, row)

    for category, rows in candidates.items():
        write_jsonl(out / 'candidates' / (category + '.jsonl'), rows)
        if category in ('gestures', 'ties'):
            continue
        wanted = sorted({r['display_name'] for r in rows if not r.get('wiki')})
        (out / 'wanted_titles').mkdir(parents=True, exist_ok=True)
        (out / 'wanted_titles' / (category + '.txt')).write_text('\n'.join(wanted) + '\n', encoding='utf-8')
    for entry in report.values():
        entry['by_subcategory'] = {k: dict(v) for k, v in sorted(entry['by_subcategory'].items())}
    report['bios']['missing_speaking'] = sum(1 for r in candidates['bios'] if r['facts']['dialogue_lines'])
    (out / 'gap_report.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
    print(json.dumps({k: {f: v[f] for f in ('total', 'covered', 'missing', 'missing_with_wiki')}
                      for k, v in report.items()}, indent=1))


if __name__ == '__main__':
    main()
