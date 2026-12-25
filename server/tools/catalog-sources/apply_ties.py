#!/usr/bin/env python3
"""Write data/fallout_worldknowledge_ties.json: who knows each person article's subject personally.

Fallout 4 port of the last step of CHIM 4's who-knows-whom pipeline. Per article it joins:
- the relationship (RELA) candidates of build_ties.py, always kept;
- the tags prune_ties.py kept (every ties-*.jsonl in --ties);
- tie_overrides.json beside this script: reviewed `add` and `remove` lists where the game data or the model is wrong.
tools/build-fallout-npc-articles.py then adds each listed name tag to that article's advanced level. Run it, then
tools/build-fallout-content-sql.py. --check fails when the shipped file differs and writes nothing.
"""
import argparse
import json
import sys
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))
from catalog_lib import DATA, read_jsonl  # noqa: E402

OUT = DATA / 'fallout_worldknowledge_ties.json'
OVERRIDES = Path(__file__).resolve().parent / 'tie_overrides.json'


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--candidates', type=Path, required=True, help='candidates.jsonl from build_ties.py')
    parser.add_argument('--ties', type=Path, required=True, help='Directory with the ties-*.jsonl of prune_ties.py')
    parser.add_argument('--check', action='store_true', help='Fail if the shipped ties file differs; write nothing')
    args = parser.parse_args()
    candidates = {row['topic']: row for row in read_jsonl(args.candidates)}
    kept = {}
    for path in sorted(args.ties.glob('ties-*.jsonl')):
        for row in read_jsonl(path):
            if 'error' not in row:
                kept[row['topic']] = row['keep']
    overrides = {k: v for k, v in json.loads(OVERRIDES.read_text(encoding='utf-8')).items() if not k.startswith('_')}
    ties = {}
    for topic, candidate in candidates.items():
        readers = {tie['tag'] for tie in candidate['tie_candidates'] if tie['why'] == 'relationship'} | set(kept.get(topic, []))
        change = overrides.get(topic, {})
        readers = (readers | set(change.get('add', []))) - set(change.get('remove', []))
        if readers:
            ties[topic] = sorted(readers)
    for topic, change in overrides.items():
        if topic not in candidates and change.get('add'):
            ties[topic] = sorted(set(change['add']) - set(change.get('remove', [])))
    document = {
        'schema': 'synth.worldknowledge.ties.v1',
        '_comment': 'Who knows each person article subject personally, as person name tags. Built by '
                    'tools/catalog-sources/apply_ties.py from Fallout 4 relationship records and shared factions, cells and '
                    'quests, pruned by the catalog model and reviewed; read by tools/build-fallout-npc-articles.py.',
        'ties': dict(sorted(ties.items()))}
    text = json.dumps(document, ensure_ascii=False, indent=1) + '\n'
    if args.check:
        if not OUT.is_file() or OUT.read_text(encoding='utf-8') != text:
            raise SystemExit(f'{OUT.name} is out of date; run without --check')
    else:
        OUT.write_text(text, encoding='utf-8', newline='\n')
    print(json.dumps({'articles': len(ties), 'ties': sum(len(v) for v in ties.values())}))


if __name__ == '__main__':
    main()
