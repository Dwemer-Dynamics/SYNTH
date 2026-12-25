#!/usr/bin/env python3
"""Draft person appends for the quest-stage rules: the same news, added to the article of each person it names.

A rule in data/fallout_quest_stage_rules.json adds text to topic articles when its stage is reached. When that text
names a person who has a person article but the rule has no append for them, the person's article never hears the
news. For each such (rule, person) pair the catalog model writes one append for the person's article from the rule's
own appends only: {"basic_text"} for news the person's community would hear, {"advanced_text"} for what only people
close to them would know, or both. Replies are cached and the usage ledger caps spend (--budget-usd), as in
generate.py. Output: --out, one {"rule", "append"} line per pair, for review; apply_person_appends.py ships the
reviewed person_appends.json.
"""
import argparse
import csv
import json
import os
import re
import sys
from datetime import datetime, timezone
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))
import generate  # noqa: E402
from catalog_lib import DATA, append_jsonl, outside_checkout, read_jsonl, sha256_text  # noqa: E402

PROMPT_VERSION = 'k17-person-appends-v1'
MAX_APPENDS = 6
MAX_TEXT = 400
SYSTEM_PROMPT = (
    "You add one event to a Fallout 4 person's knowledge article. You get a quest-stage rule: the news that rule adds "
    "to other articles when the stage is reached, and the person it names with their article's public summary.\n"
    "Write the same news as it concerns that person, using only facts the rule's texts state. basic_text is what "
    "people in the person's community would hear; advanced_text is what only people close to the person would know. "
    "Give one or both. Each is one or two sentences, at most 300 characters, past tense, in your own words, plain ASCII "
    "with no double quotes. Write {{player}} for the player character, as the rule's texts do. Never mention quests, "
    "stages, game mechanics or the word player.\n"
    "Answer with one JSON object: {\"basic_text\": \"...\", \"advanced_text\": \"...\"} (omit a key you don't use), or "
    "{\"skip\": true} when the news says nothing about this person.")


def pairs():
    """(rule, person topic) pairs: a person article is named in the rule's text but has no append there."""
    rules = json.loads((DATA / 'fallout_quest_stage_rules.json').read_text(encoding='utf-8'))['rules']
    rows = {r['topic']: r for r in csv.DictReader((DATA / 'fallout_worldknowledge_parity_v1.csv').open(encoding='utf-8'))}
    people = {topic: row for topic, row in rows.items() if row['category'] == 'person'}
    for rule in rules:
        if len(rule['appends']) >= MAX_APPENDS:
            continue
        have = {append['topic'] for append in rule['appends']}
        text = ' '.join(append.get(level, '') for append in rule['appends'] for level in ('basic_text', 'advanced_text'))
        for topic, row in sorted(people.items()):
            name = topic.replace('_', ' ')
            if topic in have:
                continue
            # A one-word name must appear capitalized as a name, not as a place or a common word.
            if ' ' not in name:
                if not re.search(r'(?<!Fort )\b' + re.escape(name.capitalize()) + r'\b(?! (?:Hills|Point|Farm|Station))', text):
                    continue
            elif not re.search(r'\b' + re.escape(name) + r'\b', re.sub(r'[^a-z0-9 ]', ' ', text.lower())):
                continue
            yield rule, topic, row


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--cache', type=Path, required=True, help='Catalog cache root (model replies are cached here)')
    parser.add_argument('--out', type=Path, required=True, help='Draft jsonl to append to')
    parser.add_argument('--budget-usd', type=float, required=True, help='Hard cap on the usage ledger total')
    parser.add_argument('--usage-log', type=Path, help='Usage ledger (default <cache>/usage.jsonl); one per lane')
    parser.add_argument('--limit', type=int, default=500, help='Maximum new drafts this run')
    parser.add_argument('--dry-run', action='store_true', help='Print the first prompt and stop; no API call')
    args = parser.parse_args()
    cache = outside_checkout(args.cache, parser)
    out = outside_checkout(args.out, parser)
    ledger = outside_checkout(args.usage_log or cache / 'usage.jsonl', parser)
    replies = cache / 'generated' / 'person_appends'
    replies.mkdir(parents=True, exist_ok=True)
    out.parent.mkdir(parents=True, exist_ok=True)
    done = {(row['rule'], row['topic']) for row in read_jsonl(out)}
    key = os.environ.get('OPENROUTER_API_KEY', '')
    if not key and not args.dry_run:
        raise SystemExit('Set OPENROUTER_API_KEY in the environment for this process')
    spent = sum(r.get('cost_usd', 0) for r in read_jsonl(ledger))
    largest = 0.002
    written = 0
    for rule, topic, row in pairs():
        if (rule['id'], topic) in done:
            continue
        if written >= args.limit:
            break
        user = {'rule': {'id': rule['id'], 'appends': rule['appends']},
                'person': {'topic': topic, 'summary': row['topic_desc_basic']}}
        messages = [{'role': 'system', 'content': SYSTEM_PROMPT}, {'role': 'user', 'content': json.dumps(user, ensure_ascii=False)}]
        if args.dry_run:
            print(json.dumps(messages, indent=1, ensure_ascii=False))
            return
        digest = sha256_text(json.dumps([generate.MODEL, PROMPT_VERSION, messages], ensure_ascii=False))
        cached = replies / (digest + '.json')
        if cached.is_file():
            response = json.loads(cached.read_text(encoding='utf-8'))
        else:
            if spent + largest > args.budget_usd:
                print(json.dumps({'stopped': 'budget', 'spent_usd': round(spent, 6), 'written': written}))
                return
            response = generate.call(key, messages, 500)
            if (response.get('choices') or [{}])[0].get('finish_reason') != 'length':
                cached.write_text(json.dumps(response, ensure_ascii=False) + '\n', encoding='utf-8')
            usage = response.get('usage') or {}
            cost = float(usage.get('cost') or 0)
            spent += cost
            largest = max(largest, cost * 1.5)
            append_jsonl(ledger, {'at': datetime.now(timezone.utc).isoformat(timespec='seconds'),
                                  'model': response.get('model', generate.MODEL), 'category': 'person_appends',
                                  'subject': topic, 'prompt_tokens': usage.get('prompt_tokens'),
                                  'completion_tokens': usage.get('completion_tokens'), 'cost_usd': cost,
                                  'total_usd': round(spent, 6)})
        try:
            reply = generate.parse(response['choices'][0]['message'].get('content'))
        except (KeyError, IndexError, ValueError, TypeError) as exception:
            reply = {'error': str(exception)}
        append = {'topic': topic, **{level: reply[level].strip() for level in ('basic_text', 'advanced_text')
                                     if isinstance(reply.get(level), str) and reply[level].strip()}}
        problems = [level for level in ('basic_text', 'advanced_text') if len(append.get(level, '')) > MAX_TEXT
                    or '"' in append.get(level, '') or not append.get(level, '').isascii()]
        status = 'skip' if reply.get('skip') else 'error' if 'error' in reply or len(append) == 1 or problems else 'draft'
        append_jsonl(out, {'rule': rule['id'], 'topic': topic, 'status': status, 'append': append})
        written += 1
    print(json.dumps({'written': written, 'spent_usd': round(spent, 6), 'out': str(out)}))


if __name__ == '__main__':
    main()
