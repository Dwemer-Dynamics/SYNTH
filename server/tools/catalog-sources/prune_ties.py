#!/usr/bin/env python3
"""Decide which tie candidates really know a person article's subject personally, with the catalog model.

Fallout 4 port of CHIM 4's oghma-npcs prune_ties.php. For every candidates.jsonl row (build_ties.py) with candidates
who only share a place, a group or a quest with the subject, the model sees the subject's facts, the people the game's
relationship records already tie to it ("known"), and those candidates with why each is listed. It answers
{"keep": [tags]}: who would know the subject personally in October 2287. Relationship ties are always kept.

Each answer is appended to --out as one JSON line ({"topic", "keep", "offered"}); topics already answered there are
skipped, so a run resumes. A reply that is not a subset of the offered tags is retried once, then recorded with
"error". Calls go through generate.py (same model, cache and usage ledger); --budget-usd caps the ledger total.
"""
import argparse
import json
import os
import sys
from datetime import datetime, timezone
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))
import generate  # noqa: E402
from catalog_lib import append_jsonl, outside_checkout, read_jsonl, sha256_text  # noqa: E402

PROMPT_VERSION = 'k17-ties-v1'
SYSTEM_PROMPT = (
    "You decide who personally knows a person in Fallout 4's Commonwealth, Far Harbor or Nuka-World in October 2287.\n"
    "You get the person's facts, the people the game already lists as their family, friends or rivals (\"known\"), and "
    "candidates who only live, work, belong to a group or appear in the same story with them, each with why they are listed.\n"
    "Keep a candidate only if they would know the person personally and well enough to know their habits and character: "
    "family, housemates, daily coworkers, a boss and their staff, crewmates of one small crew, members of one small "
    "household or community.\n"
    "Drop candidates who are only placed there for an unrelated reason: customers, travellers, guests, prisoners, people "
    "who arrive later in a story, enemies who never meet them, or someone who merely shares a large building or a big faction.\n"
    "Answer with one JSON object: {\"keep\": [\"tag\", ...]} using only the candidates' tags. An empty list is fine.")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--cache', type=Path, required=True, help='Catalog cache root (model replies are cached here)')
    parser.add_argument('--candidates', type=Path, required=True, help='candidates.jsonl from build_ties.py')
    parser.add_argument('--out', type=Path, required=True, help='ties jsonl to append answers to')
    parser.add_argument('--budget-usd', type=float, required=True, help='Hard cap on the usage ledger total')
    parser.add_argument('--usage-log', type=Path, help='Usage ledger (default <cache>/usage.jsonl); one per lane')
    parser.add_argument('--limit', type=int, default=500, help='Maximum new answers this run')
    parser.add_argument('--only', action='append', default=[], help='Only these topics (repeatable)')
    parser.add_argument('--dry-run', action='store_true', help='Print the first prompt and stop; no API call')
    args = parser.parse_args()
    cache = outside_checkout(args.cache, parser)
    out = outside_checkout(args.out, parser)
    ledger = outside_checkout(args.usage_log or cache / 'usage.jsonl', parser)
    replies = cache / 'generated' / 'ties'
    replies.mkdir(parents=True, exist_ok=True)
    out.parent.mkdir(parents=True, exist_ok=True)
    done = {row['topic'] for row in read_jsonl(out) if 'error' not in row}
    pool = []
    for candidate in read_jsonl(args.candidates):
        offered = [tie for tie in candidate['tie_candidates'] if tie['why'] != 'relationship']
        if offered and candidate['topic'] not in done and (not args.only or candidate['topic'] in args.only):
            pool.append((candidate, offered))
    key = os.environ.get('OPENROUTER_API_KEY', '')
    if not key and not args.dry_run:
        raise SystemExit('Set OPENROUTER_API_KEY in the environment for this process')
    spent = sum(r.get('cost_usd', 0) for r in read_jsonl(ledger))
    largest = 0.002
    written = 0
    for candidate, offered in pool[:args.limit]:
        facts = candidate['facts']
        person = {'name': candidate['name'], 'race': facts['race'], 'class': facts['class'], 'factions': facts['factions'],
                  'places': facts['places'], 'dead_at_start': facts['starts_dead'], 'summary': facts['basic']}
        known = [tie['name'] for tie in candidate['tie_candidates'] if tie['why'] == 'relationship']
        user = {'person': person, 'known': known,
                'candidates': [{'tag': tie['tag'], 'name': tie['name'], 'why': tie['why']} for tie in offered]}
        messages = [{'role': 'system', 'content': SYSTEM_PROMPT},
                    {'role': 'user', 'content': json.dumps(user, ensure_ascii=False)}]
        if args.dry_run:
            print(json.dumps(messages, indent=1, ensure_ascii=False))
            return
        allowed = {tie['tag'] for tie in offered}
        result, error = None, None
        for attempt in range(2):
            digest = sha256_text(json.dumps([generate.MODEL, PROMPT_VERSION, messages], ensure_ascii=False))
            cached = replies / (digest + '.json')
            if cached.is_file():
                response = json.loads(cached.read_text(encoding='utf-8'))
            else:
                if spent + largest > args.budget_usd:
                    print(json.dumps({'stopped': 'budget', 'spent_usd': round(spent, 6), 'written': written}))
                    return
                response = generate.call(key, messages, 600)
                if (response.get('choices') or [{}])[0].get('finish_reason') != 'length':
                    cached.write_text(json.dumps(response, ensure_ascii=False) + '\n', encoding='utf-8')
                usage = response.get('usage') or {}
                cost = float(usage.get('cost') or 0)
                spent += cost
                largest = max(largest, cost * 1.5)
                append_jsonl(ledger, {'at': datetime.now(timezone.utc).isoformat(timespec='seconds'),
                                      'model': response.get('model', generate.MODEL), 'category': 'ties',
                                      'subject': candidate['name'], 'prompt_tokens': usage.get('prompt_tokens'),
                                      'completion_tokens': usage.get('completion_tokens'), 'cost_usd': cost,
                                      'total_usd': round(spent, 6)})
            try:
                keep = generate.parse(response['choices'][0]['message'].get('content')).get('keep')
            except (KeyError, IndexError, ValueError, TypeError) as exception:
                keep, error = None, 'invalid reply: %s' % exception
            if isinstance(keep, list) and all(isinstance(tag, str) and tag in allowed for tag in keep):
                result = {'topic': candidate['topic'], 'keep': sorted(set(keep)), 'offered': len(offered)}
                break
            error = error or 'not a subset of the offered tags'
            messages = messages + [{'role': 'assistant', 'content': json.dumps({'keep': keep})},
                                   {'role': 'user', 'content': 'Reply again with {"keep": [...]} using only the '
                                                               'candidates\' tags.'}]
        append_jsonl(out, result or {'topic': candidate['topic'], 'error': error})
        written += 1
        print(json.dumps({'topic': candidate['topic'], 'kept': len(result['keep']) if result else None,
                          'offered': len(offered), 'spent_usd': round(spent, 6)}))
    print(json.dumps({'written': written, 'spent_usd': round(spent, 6), 'out': str(out)}))


if __name__ == '__main__':
    main()
