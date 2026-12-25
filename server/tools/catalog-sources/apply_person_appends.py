#!/usr/bin/env python3
"""Add the person appends of person_appends.json to the quest-stage rules (data/fallout_quest_stage_rules.json).

Fallout 4 port of CHIM 4's oghma-npcs apply_person_appends.py. Each append goes at the end of its rule's appends, so
every earlier append keeps its index. Running it again adds nothing: an append whose topic the rule already has is
skipped. Every topic must be a person article, and a rule may hold at most MAX_APPENDS appends. --check fails when an
append is missing from the rules and writes nothing. Check the result with `php bin/quest-stage-rules.php verify`.
"""
import argparse
import csv
import json
import sys
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))
from catalog_lib import DATA  # noqa: E402

APPENDS = Path(__file__).resolve().parent / 'person_appends.json'
RULES = DATA / 'fallout_quest_stage_rules.json'
MAX_APPENDS = 6
MAX_TEXT = 400


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--check', action='store_true', help='Fail if an append is missing from the rules; write nothing')
    args = parser.parse_args()
    people = {row['topic'] for row in csv.DictReader((DATA / 'fallout_worldknowledge_parity_v1.csv').open(encoding='utf-8'))
              if row['category'] == 'person'}
    document = json.loads(RULES.read_text(encoding='utf-8'))
    by_id = {rule['id']: rule for rule in document['rules']}
    added = 0
    for rule_id, appends in json.loads(APPENDS.read_text(encoding='utf-8'))['appends'].items():
        rule = by_id.get(rule_id) or sys.exit(f'no quest-stage rule {rule_id}')
        for append in appends:
            texts = [append.get(level) for level in ('basic_text', 'advanced_text') if level in append]
            if append['topic'] not in people:
                sys.exit(f'{rule_id}: {append["topic"]} is not a person article')
            if not texts or any(not isinstance(t, str) or not t.strip() or len(t) > MAX_TEXT for t in texts):
                sys.exit(f'{rule_id}: {append["topic"]} needs a basic or advanced text of at most {MAX_TEXT} characters')
            if any(existing['topic'] == append['topic'] for existing in rule['appends']):
                continue
            rule['appends'].append(append)
            added += 1
        if len(rule['appends']) > MAX_APPENDS:
            sys.exit(f'{rule_id} would have {len(rule["appends"])} appends; the most is {MAX_APPENDS}')
    if args.check:
        if added:
            sys.exit(f'{added} person appends are missing from {RULES.name}; run without --check')
    else:
        RULES.write_text(json.dumps(document, ensure_ascii=False, indent=1) + '\n', encoding='utf-8', newline='\n')
    print(json.dumps({'added': added, 'rules': len(document['rules'])}))


if __name__ == '__main__':
    main()
