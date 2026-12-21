#!/usr/bin/env python3
"""Write catalog rows from candidates with one OpenRouter model, into a review file (never into shipped data).

Each candidate's game facts and wiki excerpt go to the model, which must answer with strict JSON in SYNTH's
existing row shape for the category. Replies are paraphrase-only and pass the guards (copy guard, schema, lore)
before they count as ok; a failing reply is retried once with the reasons. Every reply is cached per candidate,
so a stopped run resumes without paying twice. Token usage and USD cost come from each response's usage block and
are appended to a usage ledger; the run stops before a call that could take the ledger past --budget-usd.

The API key is read from the OPENROUTER_API_KEY environment variable only and is never written anywhere.
"""
import argparse
import json
import os
import re
import sys
import time
import urllib.error
import urllib.request
from datetime import datetime, timezone
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))
import guards  # noqa: E402
from catalog_lib import append_jsonl, name_key, ngrams, outside_checkout, read_jsonl, sha256_text, write_jsonl  # noqa: E402

MODEL = 'deepseek/deepseek-v4.1-flash'
API = 'https://openrouter.ai/api/v1/chat/completions'
PROMPT_VERSION = 'k01-v5'
WIKI_CHARS = 4000
# The model sees vocabulary classes minus topic names and the rule tags (common, esoteric, knowall).
CLASSES_HINT = ('Allowed access tags (use only these, or the subject\'s own snake_case name): ' + ', '.join(sorted(
    c for c in guards.known_classes() - set(json.loads(
        (guards.DATA / 'fallout_worldknowledge_vocabulary.json').read_text(encoding='utf-8'))['topics'])
    if c not in ('common', 'esoteric', 'knowall'))))
RULES = (
    'You write reference text for an in-world Fallout 4 companion system. Rules:\n'
    '- Paraphrase in your own words. Never copy a phrase of more than eight words from the source text.\n'
    '- Use only facts in the supplied game facts and source text. If something is unknown, leave it out.\n'
    '- Describe the subject as it stands when the Sole Survivor first leaves Vault 111 (October 2287). No quest '
    'outcomes, deaths, betrayals, endings, hidden identities or later events.\n'
    '- Stay in-world: never mention players, quests, games, DLC, add-ons, mods, stats, perks, editor IDs or FormIDs.\n'
    '- No loot, locks, safes, workbenches, terminal contents, crafting or scrap yields, counts or numbers that only an '
    'explorer would learn. Never address the reader as you.\n'
    '- Basic (public) text never reveals a secret identity, a hidden alias, a hidden base or what someone does in '
    'secret; that belongs only in the deeper text, if anywhere.\n'
    '- Access tags: use prewar only when the subject itself dates from before the war (prewar_culture is knowledge '
    'of prewar culture). A topic\'s basic tier is common; its deeper tier is a region, faction or profession tag. '
    'A person\'s basic tier is their home region (commonwealth, far_harbor, nuka_world) or community tag; their '
    'deeper tier is the names of people who know them and their faction tag.\n'
    '- Plain ASCII. No double quotes, no line breaks inside values. Reply with one JSON object only.\n')
SPECS = {
    'bios': (
        'Write a character biography template for this named person. JSON keys, all strings:\n'
        'core (one sentence: who they are and where), npc_static_bio (2-3 sentences of background), '
        'worldknowledge_tags (3-6 comma-separated access tags for what this person would know), personality '
        '(1-2 sentences), occupation (short phrase), appearance (short static baseline, no current outfit), '
        'skills (short list sentence), speechstyle (short phrase on how they talk), goals (one sentence).\n'
        'Do not mention the player character. Do not invent family, friendships or history absent from the facts.'),
    'npc_lore': (
        'Write a World Knowledge person article about this named person, as other people would know them. JSON keys:\n'
        'aliases (comma-separated short name forms, may be empty), basic (25-90 words: what any local knows - public '
        'role, place, community), advanced (50-160 words: personal history known to the person and close '
        'acquaintances), basic_classes (1-3 comma-separated access tags of the region, community or location where '
        'locals know them), advanced_classes (0-4 comma-separated access tags of close associates or a small '
        'community, never repeating a basic class), tags (array of 2-6 lowercase phrases of 2-5 words, e.g. '
        '"commonwealth lore", "diamond city residents").'),
    'topic_lore': (
        'Write a World Knowledge topic article. JSON keys:\n'
        'aliases (comma-separated other names, may be empty), topic_desc_basic (25-90 words: what an ordinary '
        'local would know), topic_desc (50-170 words: deeper knowledge for people with the right background), '
        'knowledge_class_basic (1-3 comma-separated access tags for who knows the basics), knowledge_class '
        '(1-4 comma-separated access tags for who knows the deeper text), tags (comma-separated 3-6 lowercase '
        'phrases), category (one of: location, creature, organization, faction, robot, technology, flora, '
        'food_drink, item, medicine, culture, concept, history).\n'
        'Faction secrets (hidden bases, agents, infiltration) belong only in topic_desc with a faction access tag.'),
    'items': (
        'Write a short physical description of this item as a person would see and recognise it. JSON keys:\n'
        'description (20-55 words: look, materials, what it is used for in general terms; no numbers from game '
        'stats, no prices, no find locations).'),
    'quests': (
        'Write one safe public premise for this quest topic: what ordinary locals could know about the situation '
        'before anyone gets involved. JSON keys: safe_basic (12-50 words; no objectives, solutions, rewards or '
        'outcomes).'),
}
SPECS['factions'] = SPECS['topic_lore']
SPECS['quest_rules'] = (
    'Write quest-stage world updates (Dynamic World Knowledge): what becomes true in the world once this quest '
    'reaches a stage, appended to existing articles. JSON keys: rules (list of 0-3 objects; 0 with skip_reason '
    'when the quest changes nothing others would hear about) and skip_reason (string, may be empty). Each rule: '
    'stage (an integer from game_facts.stages only), slug (2-4 lowercase words joined by hyphens), appends (list of '
    '1-4 objects: topic (an allowed topic only), basic_text and/or advanced_text).\n'
    '- Pick the stage whose journal shows the event has already happened (often the finishing stage). Never use a '
    'stage before the event. Each text states only what is true at that stage: no later events, no other branches.\n'
    '- basic_text: news the topic\'s public audience would hear (its basic tier). advanced_text: what insiders of '
    'the topic would know (faction members for a faction topic; the person and close associates for a person '
    'topic). A secret operation, hidden base or identity goes only in advanced_text of a faction or person topic.\n'
    '- Each text is 1-2 sentences, 8-55 words, past or present tense, written as world news. Name the Sole '
    'Survivor as {{player}}. Skip personal errands, rewards, loot and player progression.\n'
    '- Rule rules here override the general ones: outcomes, deaths and endings are allowed, because the rule only '
    'applies once that stage is reached.')
# Topics a quest rule may append to: the shipped World Knowledge articles, with the audience of each level.
QUEST_TOPICS_HINT = 'Allowed topics (topic: public audience / insider audience):\n' + '\n'.join(
    '%s: %s / %s' % (row['topic'], row['knowledge_class_basic'], row['knowledge_class'] or '-')
    for row in guards.catalog_topics().values())


def prompt_for(category, candidate):
    wiki = candidate.get('wiki') or {}
    payload = {'name': candidate['display_name'], 'game_facts': candidate.get('facts', {}),
               'source_infobox': wiki.get('infobox', {}), 'source_text': (wiki.get('text') or '')[:WIKI_CHARS]}
    hint = {'items': '', 'quests': '', 'quest_rules': '\n' + QUEST_TOPICS_HINT}.get(category, '\n' + CLASSES_HINT)
    return [{'role': 'system', 'content': RULES + hint},
            {'role': 'user', 'content': SPECS[category] + '\n\nSubject:\n' + json.dumps(payload, ensure_ascii=False)}]


def shape(category, candidate, reply):
    """Map a model reply onto SYNTH's shipped row shape for the category."""
    wiki = candidate.get('wiki') or {}
    plugin, local = (candidate['key'] or '|').split('|')
    name = candidate['display_name']
    topic = guards.articles.access_tag(name_key(name))
    if category == 'bios':
        return {'plugin': plugin, 'baseid': local, 'npc_name': 'fo4_' + topic, 'display_name': name,
                'is_nonverbal_creature': False,
                'fields': {k: str(reply.get(k, '')).strip() for k in guards.BIO_FIELDS},
                'source_url': wiki.get('source_url')}
    if category == 'npc_lore':
        tags = reply.get('tags', [])
        tags = [t.strip().lower() for t in (tags.split(',') if isinstance(tags, str) else tags) if str(t).strip()]
        return {'topic': topic, 'keys': ['fo4_' + topic], 'name': name, 'aliases': str(reply.get('aliases', '')).strip(),
                'basic_classes': str(reply.get('basic_classes', '')).strip(),
                'advanced_classes': str(reply.get('advanced_classes', '')).strip(), 'tags': tags,
                'basic': str(reply.get('basic', '')).strip(), 'advanced': str(reply.get('advanced', '')).strip()}
    if category in ('topic_lore', 'factions'):
        row = {k: str(reply.get(k, '')).strip() for k in ('aliases', 'topic_desc', 'knowledge_class',
                                                          'topic_desc_basic', 'knowledge_class_basic', 'tags', 'category')}
        return {'topic': topic, **row}
    if category == 'items':
        return {'plugin': plugin, 'baseid': local, 'name': name.lower() if name.isupper() else name,
                'description': str(reply.get('description', '')).strip(), 'source_url': wiki.get('source_url')}
    if category == 'quest_rules':
        facts = candidate['facts']
        rules = []
        for rule in reply.get('rules') or []:
            if not isinstance(rule, dict):
                continue
            slug = re.sub(r'[^a-z0-9]+', '-', str(rule.get('slug', '')).lower()).strip('-')[:48]
            appends = [{k: str(a[k]).strip() for k in ('topic', 'basic_text', 'advanced_text') if str(a.get(k) or '').strip()}
                       for a in rule.get('appends') or [] if isinstance(a, dict)]
            rules.append({'id': facts['editor_id'].lower() + '.' + slug,
                          'trigger': {'kind': 'quest_stage', 'plugin': plugin, 'form_id': local,
                                      'editor_id': facts['editor_id'], 'stage': rule.get('stage')},
                          'appends': appends})
        return {'quest_key': candidate['key'], 'quest_name': name, 'rules': rules,
                'skip_reason': str(reply.get('skip_reason') or '').strip(), 'source_url': wiki.get('source_url')}
    return {'quest_key': (plugin.lower() + '|' + local) if local else None, 'quest_name': name,
            'safe_basic': str(reply.get('safe_basic', '')).strip(), 'participants': [],
            'sources': [wiki['source_url']] if wiki.get('source_url') else []}


def source_record(candidate, topic):
    """Attribution record in the World Knowledge sources.jsonl shape (revision ID from the API fetch)."""
    wiki = candidate.get('wiki') or {}
    if not wiki:
        return {'topic': topic, 'source_url': None, 'revision_id': None, 'evidence': 'Game record metadata only.'}
    return {'topic': topic, 'source_url': wiki['source_url'], 'source_title': wiki['title'],
            'source_urls': [wiki['source_url']], 'history_urls': [wiki['source_url'] + '?action=history'],
            'permanent_url': wiki.get('permanent_url'), 'revision_id': wiki.get('revision_id'),
            'retrieved_at': wiki.get('retrieved_at'), 'license': 'CC-BY-SA-4.0',
            'license_url': 'https://creativecommons.org/licenses/by-sa/4.0/',
            'source_licenses': ['%s (%s source page)' % (wiki.get('license'), wiki.get('host')),
                                'CC-BY-SA-4.0 (adapted catalogue)'],
            'attribution': 'Adapted from the named Fallout Wiki article by its contributors. Changes: concise '
                           'model-assisted paraphrase, spoiler omission and knowledge-tier gating; reviewed in SYNTH.',
            'evidence': 'Wiki match by %s; game identity %s.' % (wiki.get('match'), candidate.get('key')),
            'era': (candidate.get('facts') or {}).get('era_hint', 'postwar')}


def call(key, messages, max_tokens):
    body = json.dumps({'model': MODEL, 'messages': messages, 'temperature': 0.4, 'max_tokens': max_tokens,
                       'response_format': {'type': 'json_object'}, 'usage': {'include': True},
                       'reasoning': {'enabled': False}}).encode('utf-8')
    for attempt in range(4):
        request = urllib.request.Request(API, data=body, headers={
            'Authorization': 'Bearer ' + key, 'Content-Type': 'application/json',
            'HTTP-Referer': 'https://github.com/Dwemer-Dynamics/SYNTH', 'X-Title': 'SYNTH catalog pipeline'})
        try:
            with urllib.request.urlopen(request, timeout=120) as response:
                return json.loads(response.read().decode('utf-8'))
        except urllib.error.HTTPError as error:
            if error.code in (400, 401, 402, 403):
                raise SystemExit('OpenRouter refused the request: HTTP %d' % error.code)
            time.sleep(2 ** (attempt + 1))
        except (urllib.error.URLError, TimeoutError, ConnectionError):
            time.sleep(2 ** (attempt + 1))
    raise SystemExit('OpenRouter unavailable after retries')


def parse(content):
    content = re.sub(r'^```(?:json)?\s*|\s*```$', '', (content or '').strip())
    value = json.loads(content)
    if not isinstance(value, dict):
        raise ValueError('reply is not a JSON object')
    return value


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--cache', type=Path, required=True, help='Catalog cache root')
    parser.add_argument('--candidates', type=Path, required=True, help='Candidates jsonl from build_candidates.py')
    parser.add_argument('--category', required=True, choices=sorted(SPECS))
    parser.add_argument('--out', type=Path, required=True, help='Review jsonl to append rows to')
    parser.add_argument('--budget-usd', type=float, required=True, help='Hard cap on the usage ledger total')
    parser.add_argument('--usage-log', type=Path, help='Usage ledger (default <cache>/usage.jsonl); one per lane')
    parser.add_argument('--limit', type=int, default=20, help='Maximum new rows this run')
    parser.add_argument('--only', action='append', default=[], help='Only these display names (repeatable)')
    parser.add_argument('--require-wiki', action='store_true', help='Skip candidates without a wiki source')
    parser.add_argument('--max-tokens', type=int, default=1200)
    parser.add_argument('--dry-run', action='store_true', help='Print the first prompt and stop; no API call')
    args = parser.parse_args()
    cache = outside_checkout(args.cache, parser)
    out = outside_checkout(args.out, parser)
    ledger = outside_checkout(args.usage_log or cache / 'usage.jsonl', parser)
    replies = cache / 'generated' / args.category
    replies.mkdir(parents=True, exist_ok=True)
    out.parent.mkdir(parents=True, exist_ok=True)
    # Quest rules key on the quest record: several quests share a display name (The Nuclear Option).
    ident = (lambda c: c['key']) if args.category == 'quest_rules' else (lambda c: c['display_name'])
    done = {(r['category'], ident(r['candidate'])) for r in read_jsonl(out)}
    pool = [c for c in read_jsonl(args.candidates) if (args.category, ident(c)) not in done
            and (not args.only or c['display_name'] in args.only) and (c.get('wiki') or not args.require_wiki)]
    if args.dry_run:
        print(json.dumps(prompt_for(args.category, pool[0]), indent=1, ensure_ascii=False) if pool else 'no candidates')
        return
    key = os.environ.get('OPENROUTER_API_KEY', '')
    if not key:
        raise SystemExit('Set OPENROUTER_API_KEY in the environment for this process')
    spent = sum(r.get('cost_usd', 0) for r in read_jsonl(ledger))
    largest = 0.002
    shipped = set().union(*(ngrams(t) for t in guards.shipped_texts()))
    classes = guards.known_classes()
    written = 0
    for candidate in pool[:args.limit]:
        messages = prompt_for(args.category, candidate)
        status, reasons, row, reply = 'error', [], None, None
        for attempt in range(2):
            digest = sha256_text(json.dumps([MODEL, PROMPT_VERSION, messages], ensure_ascii=False))
            cached = replies / (digest + '.json')
            if cached.is_file():
                response = json.loads(cached.read_text(encoding='utf-8'))
            else:
                if spent + largest > args.budget_usd:
                    print(json.dumps({'stopped': 'budget', 'spent_usd': round(spent, 6), 'written': written}))
                    return
                response = call(key, messages, args.max_tokens)
                if (response.get('choices') or [{}])[0].get('finish_reason') != 'length':
                    cached.write_text(json.dumps(response, ensure_ascii=False) + '\n', encoding='utf-8')
                usage = response.get('usage') or {}
                cost = float(usage.get('cost') or 0)
                spent += cost
                largest = max(largest, cost * 1.5)
                append_jsonl(ledger, {'at': datetime.now(timezone.utc).isoformat(timespec='seconds'),
                                      'model': response.get('model', MODEL), 'category': args.category,
                                      'subject': candidate['display_name'], 'prompt_tokens': usage.get('prompt_tokens'),
                                      'completion_tokens': usage.get('completion_tokens'), 'cost_usd': cost,
                                      'total_usd': round(spent, 6)})
            try:
                reply = parse(response['choices'][0]['message'].get('content'))
            except (KeyError, IndexError, ValueError, TypeError) as error:
                status, reasons = 'error', ['invalid reply: %s' % error]
            else:
                row = shape(args.category, candidate, reply)
                status, reasons = guards.check(args.category, row, candidate,
                                               guards.source_grams_for(candidate, shipped), classes)
            if status != 'rejected' and status != 'error':
                break
            messages = messages + [{'role': 'assistant', 'content': json.dumps(reply or {})},
                                   {'role': 'user', 'content': 'Fix these problems and reply with the corrected JSON '
                                                               'object only: ' + '; '.join(reasons)}]
        topic = guards.articles.access_tag(name_key(candidate['display_name']))
        append_jsonl(out, {'category': args.category, 'status': status, 'reasons': reasons, 'row': row,
                           'source': source_record(candidate, topic), 'candidate': candidate,
                           'model': MODEL, 'prompt_version': PROMPT_VERSION})
        written += 1
        print(json.dumps({'subject': candidate['display_name'], 'status': status, 'spent_usd': round(spent, 6)}))
    rows = read_jsonl(out)
    write_jsonl(out.with_suffix('.queue.jsonl'), [r for r in rows if r['status'] != 'ok'])
    print(json.dumps({'written': written, 'spent_usd': round(spent, 6), 'review': str(out)}))


if __name__ == '__main__':
    main()
