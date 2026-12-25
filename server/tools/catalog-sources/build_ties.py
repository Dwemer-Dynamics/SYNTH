#!/usr/bin/env python3
"""List who may know each person article's subject personally (the tie candidates), from the game dump.

Fallout 4 port of CHIM 4's who-knows-whom step (oghma-npcs build_candidates.py ties). Readers and subjects are both
person articles, bound to their NPC_ records by data/fallout_worldknowledge_subjects.csv. A candidate is listed with
why:
- `relationship`: a RELA record joins the two (kept without review);
- `member of <faction>`: both belong to a small faction (household, shop, crew), at most MAX_GROUP article people.
  A curated faction (resources/factions) whose knowledge tag the article's advanced level already lists is skipped:
  its tag already opens that level to every member;
- `lives or works at <cell>`: both are placed in one cell with at most MAX_HOME article people;
- `speaks in <quest>`: both speak in one quest with at most MAX_QUEST article people (DIAL/INFO speaker dump).
prune_ties.py then asks the model which shared-place and shared-group candidates know the subject personally.

Writes <out>/candidates.jsonl (one object per article with candidates) and <out>/summary.json. Reads the dump only;
no network, no database, nothing written inside the checkout.
"""
import argparse
import collections
import csv
import json
import re
import sys
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))
from catalog_lib import DATA, outside_checkout, read_jsonl, write_jsonl  # noqa: E402

MAX_GROUP = 12
MAX_HOME = 8
MAX_QUEST = 6
MAX_CANDIDATES = 30
# Script and system factions say nothing about who knows whom.
UTILITY_FACTION = re.compile(r'crime|companion|workshop|settlement|trading|trade|dialog|diaog|player|ally|enemy|'
                             r'disallow|scan|vendor|hate|friend|aggro|nofollow|captive|ignore|alias|temp|tracking|'
                             r'^don|^has|^is[A-Z]|^potential|^current|^cwss|^re[A-Z]|^dn\d', re.I)
# Named quests that hold shared, combat, radio or recorded lines rather than one story.
SYSTEM_QUEST = re.compile(r'dialogue|combat|system|shared|parent|holotape|radio|hellos|generic|recruit|master quest|'
                          r'startup|scripting|rumor|<alias|^\[|^dlc0', re.I)
# Combat and creature factions shared by unrelated people.
GENERIC_FACTION = re.compile(r'^(raiders?|gunners?|allied|merchant|feral ghoul|ghoul faction|eyebot faction|gives|job|'
                             r'super ?mutant|synth|robot|turret)', re.I)


def bound_records(dump):
    """Person article topic -> its NPC_ records, through the subject bindings."""
    people = {row['topic'] for row in csv.DictReader((DATA / 'fallout_worldknowledge_parity_v1.csv').open(encoding='utf-8'))
              if row['category'] == 'person'}
    topics = collections.defaultdict(set)
    for row in csv.DictReader((DATA / 'fallout_worldknowledge_subjects.csv').open(encoding='utf-8')):
        if row['topic'] in people:
            topics[(row['plugin'].lower(), row['formid'][-6:])].add(row['topic'])
    records = collections.defaultdict(list)
    for npc in read_jsonl(dump / 'NPC_.jsonl'):
        plugin, _, form_id = npc['key'].partition('|')
        for topic in topics.get((plugin.lower(), form_id[-6:]), ()):
            records[topic].append(npc)
    return records


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--cache', type=Path, required=True, help='Catalog cache root (reads <cache>/dump)')
    parser.add_argument('--out', type=Path, required=True, help='Output directory')
    args = parser.parse_args()
    dump = outside_checkout(args.cache, parser) / 'dump'
    out = outside_checkout(args.out, parser)
    records = bound_records(dump)
    articles = {row['topic']: row for row in csv.DictReader((DATA / 'fallout_worldknowledge_parity_v1.csv').open(encoding='utf-8'))
                if row['topic'] in records}
    by_key = {npc['key']: topic for topic, npcs in records.items() for npc in npcs}
    curated = {f"{f['plugin']}|{f['local_formid']}": f['knowledge_tag'] for f in json.loads(
        (DATA.parent / 'resources/factions/fallout4-curated.json').read_text(encoding='utf-8'))['factions'] if 'knowledge_tag' in f}

    groups, homes, quests, relations = (collections.defaultdict(set) for _ in range(4))
    for topic, npcs in records.items():
        for npc in npcs:
            for faction in npc['factions']:
                if faction['name'] and not UTILITY_FACTION.search(faction['name']) and not GENERIC_FACTION.search(faction['name']):
                    groups[(faction['faction'], faction['name'])].add(topic)
            for place in npc['placements']:
                if place['cell'] and not place['starts_dead']:
                    homes[place['cell'] + (' @ ' + place['world'] if place['world'] else '')].add(topic)
    # RELA (relationship) and INFO speaker records come from the extended dump; both are optional.
    for rela in read_jsonl(dump / 'RELA.jsonl'):
        parent, child = by_key.get(rela.get('parent')), by_key.get(rela.get('child'))
        if parent and child and parent != child:
            relations[parent].add(child)
            relations[child].add(parent)
    quest_names = {q['key']: q['name'] for q in read_jsonl(dump / 'QUST.jsonl') if q['name'] and not SYSTEM_QUEST.search(q['name'])}
    for info in read_jsonl(dump / 'INFO.jsonl'):
        speakers = [entry['key'] for entry in info.get('speaker_ids') or []] + ([info['speaker']] if info.get('speaker') else [])
        for speaker in speakers:
            if speaker in by_key and info.get('quest') in quest_names:
                quests[quest_names[info['quest']]].add(by_key[speaker])

    shared = [('member of ', groups, MAX_GROUP), ('lives or works at ', homes, MAX_HOME), ('speaks in ', quests, MAX_QUEST)]

    def label_of(key):
        return key[1] if isinstance(key, tuple) else key.split(' @ ')[0]
    candidates, counts = [], collections.Counter()
    for topic in sorted(records):
        npcs = records[topic]
        advanced = {tag.strip() for tag in articles[topic]['knowledge_class'].split(',')}
        ties = {other: 'relationship' for other in sorted(relations[topic]) if other not in advanced}
        for label, members, cap in shared:
            for key in sorted((k for k, v in members.items() if topic in v and 2 <= len(v) <= cap), key=str):
                if isinstance(key, tuple) and curated.get(key[0]) in advanced:
                    continue
                for other in sorted(members[key] - {topic}):
                    if other not in ties and other not in advanced:
                        ties[other] = label + label_of(key)
        if not ties:
            continue
        listed = sorted(ties.items(), key=lambda item: (item[1] != 'relationship', item[0]))[:MAX_CANDIDATES]
        counts.update(why.split(' ')[0] for _, why in listed)
        npc = npcs[0]
        candidates.append({
            'topic': topic, 'name': npc['name'],
            'facts': {'race': npc['race_name'], 'class': npc['class_name'],
                      'factions': sorted({f['name'] for n in npcs for f in n['factions']
                                          if f['name'] and not UTILITY_FACTION.search(f['name'])}),
                      'places': sorted({p['cell'] for n in npcs for p in n['placements'] if p['cell']}),
                      'starts_dead': all(p['starts_dead'] for n in npcs for p in n['placements']) if any(n['placements'] for n in npcs) else False,
                      'basic': articles[topic]['topic_desc_basic']},
            'tie_candidates': [{'tag': other, 'name': records[other][0]['name'], 'why': why} for other, why in listed]})
    write_jsonl(out / 'candidates.jsonl', candidates)
    summary = {'articles': len(records), 'with_candidates': len(candidates), 'reasons': dict(counts),
               'rela_rows': len(read_jsonl(dump / 'RELA.jsonl')), 'info_rows_read': (dump / 'INFO.jsonl').is_file()}
    (out / 'summary.json').write_text(json.dumps(summary, indent=1) + '\n', encoding='utf-8')
    print(json.dumps(summary))


if __name__ == '__main__':
    main()
