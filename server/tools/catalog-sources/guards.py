#!/usr/bin/env python3
"""Guards for generated catalog rows: copy guard, schema validation and lore checks, plus the review queue.

- Copy guard: rejects text that repeats twelve or more consecutive words from its wiki source, the game dump or
  the shipped catalog (the rule from CHIM's oghma build_package.py).
- Schema: the shipped formats and limits (named biography fields; World Knowledge rows and person-article entries
  as validated by build-fallout-npc-articles.py; equipment descriptions; quest safe_basic text).
- Lore (LORE-ACCURACY.md): prewar identities and prewar-tier text get no postwar facts; secret faction facts stay
  out of public basic tiers; spoilers, player references and out-of-world words are flagged.

A row is 'rejected' (schema or copy failure), 'flagged' (needs a human lore check) or 'ok'. Run this file on a
review jsonl to re-check it and rewrite its review queue.
"""
import argparse
import csv
import json
import re
import sys
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))
from catalog_lib import DATA, ngrams, read_jsonl, tool_module, write_jsonl  # noqa: E402

articles = tool_module('build-fallout-npc-articles.py')
BIO_FIELDS = ['core', 'npc_static_bio', 'worldknowledge_tags', 'personality', 'occupation', 'appearance', 'skills',
              'speechstyle', 'goals']
BIO_WORDS = {'core': (4, 40), 'npc_static_bio': (12, 120), 'personality': (4, 60), 'occupation': (2, 30),
             'appearance': (3, 50), 'skills': (3, 40), 'speechstyle': (3, 40), 'goals': (3, 40)}
CATEGORIES = {'location', 'creature', 'organization', 'faction', 'robot', 'technology', 'flora', 'food_drink',
              'item', 'medicine', 'culture', 'concept', 'history', 'person'}
SPOILER = re.compile(r'\b(was killed|killed by|is killed|dies|died|death of|the late|betray\w*|traitor|turns out|'
                     r'revealed?|secretly|is actually|in reality|true identity|replaced by a synth|synth replacement|'
                     r'will later|eventually|ultimately|ending|if the player|depending on)\b', re.I)
OUT_OF_WORLD = re.compile(r'\b(player|players|npc|quest|questline|side quest|dlc|add-on|bethesda|game|gameplay|'
                          r'mechanic|form ?id|editor id|plugin|esm|console|mod|achievement|trophy|stat|stats|'
                          r'sole survivor|vault-tec workshop)\b', re.I)
POSTWAR = re.compile(r'\b(great war|after the war|post-war|postwar|bombs fell|caps|raiders?|super mutants?|ghouls?|'
                     r'feral|minutemen|institute|railroad|brotherhood of steel|gunners|settlements?|wasteland|'
                     r'commonwealth|deathclaws?|mirelurks?|radroach\w*|synths?|diamond city|goodneighbor)\b', re.I)
SECRET = re.compile(r'\b(old north church|switchboard|institute headquarters|cit ruins|beneath the cit|'
                    r'relay|coursers? hunt|synth retention|safehouse|railroad headquarters|hidden base|'
                    r'secret base|undercover|infiltrat\w*|spy for)\b', re.I)
PUBLIC_CLASSES = {'common', 'commonwealth', 'far_harbor', 'nuka_world', 'prewar'}
PLACEHOLDER = '#PLAYER_NAME#'
GAMEPLAY = re.compile(r'\b(loot|scrap(s|ping|ped)?|yields?|(novice|advanced|expert|master)[- ]locked|locked safe|'
                      r'bottlecap mine|can be activated|respawns?|\d+\s+(lead|caps|bottles|rads?|damage|hit points))\b',
                      re.I)


def words(value):
    return len(value.split())


def shipped_texts():
    """Every shipped prose field, for the copy guard (generated rows must not echo existing rows either)."""
    texts = []
    pack = json.loads((DATA / 'fallout4_content_pack.json').read_text(encoding='utf-8'))
    for npc in pack['npcs']:
        texts += list(npc['fields'].values())
    texts += [item['description'] for item in pack['items']]
    with (DATA / 'fallout_worldknowledge_parity_v1.csv').open(encoding='utf-8', newline='') as stream:
        for row in csv.DictReader(stream):
            texts += [row['topic_desc'], row['topic_desc_basic']]
    return texts


def catalog_topics():
    """The shipped World Knowledge articles by topic: the articles a quest rule may append to."""
    with (DATA / 'fallout_worldknowledge_parity_v1.csv').open(encoding='utf-8', newline='') as stream:
        return {row['topic']: row for row in csv.DictReader(stream)}


def known_classes():
    vocabulary = json.loads((DATA / 'fallout_worldknowledge_vocabulary.json').read_text(encoding='utf-8'))
    return set(vocabulary['knowledge_classes']) | set(articles.NEW_CLASSES) | set(vocabulary['topics'])


def schema_errors(category, row, classes):
    errors = []
    classes = classes | {row.get('topic', '')} - {''}

    def access(values, label):
        for value in values:
            if not articles.CLASS_RE.match(value) or articles.access_tag(value) != value:
                errors.append('%s: invalid access tag %s' % (label, value))
            elif value not in classes:
                errors.append('%s: unknown access tag %s' % (label, value))

    def prose(label, value, low, high):
        if not isinstance(value, str) or not value.strip():
            errors.append('%s: missing' % label)
            return
        if not low <= words(value) <= high:
            errors.append('%s: %d words outside %d-%d' % (label, words(value), low, high))
        if '\n' in value or '"' in value or not value.isascii():
            errors.append('%s: newline, double quote or non-ASCII character' % label)

    if category in ('bios',):
        fields = row.get('fields', {})
        if set(fields) != set(BIO_FIELDS):
            errors.append('fields: expected %s' % ','.join(BIO_FIELDS))
        for field, (low, high) in BIO_WORDS.items():
            prose(field, fields.get(field, ''), low, high)
        access([t for t in articles.classes(fields.get('worldknowledge_tags', ''))], 'worldknowledge_tags')
        if not re.fullmatch(r'fo4_[a-z0-9_]{1,96}', row.get('npc_name', '')):
            errors.append('npc_name: invalid')
        if not re.fullmatch(r'00[0-9A-F]{6}', row.get('baseid', '')):
            errors.append('baseid: invalid')
    elif category == 'npc_lore':
        prose('basic', row.get('basic', ''), 20, 220)
        prose('advanced', row.get('advanced', ''), 40, 260)
        basic, advanced = articles.classes(row.get('basic_classes', '')), articles.classes(row.get('advanced_classes', ''))
        access(basic, 'basic_classes')
        access(advanced, 'advanced_classes')
        if not basic or set(basic) & set(advanced):
            errors.append('access tiers overlap or basic tier is unrestricted')
        tags = articles.BASE_TAGS + row.get('tags', [])
        if len(set(tags)) != len(tags) or not 4 <= len(tags) <= 8:
            errors.append('tags: four to eight unique values including the two base tags')
        errors += ['tags: invalid %s' % t for t in tags if t != t.lower() or not 2 <= len(t.split()) <= 5
                   or not articles.TAG_RE.match(t)]
    elif category in ('topic_lore', 'factions'):
        prose('topic_desc_basic', row.get('topic_desc_basic', ''), 20, 220)
        prose('topic_desc', row.get('topic_desc', ''), 40, 280)
        if not articles.CLASS_RE.match(row.get('topic', '')):
            errors.append('topic: invalid')
        if row.get('category') not in CATEGORIES:
            errors.append('category: %s not allowed' % row.get('category'))
        basic = articles.classes(row.get('knowledge_class_basic', ''))
        access(basic, 'knowledge_class_basic')
        access(articles.classes(row.get('knowledge_class', '')), 'knowledge_class')
        if not basic:
            errors.append('knowledge_class_basic: empty')
        tags = [t.strip() for t in row.get('tags', '').split(',') if t.strip()]
        if not 3 <= len(tags) <= 8:
            errors.append('tags: three to eight values')
    elif category == 'items':
        prose('description', row.get('description', ''), 12, 70)
        if not re.fullmatch(r'00[0-9A-F]{6}', row.get('baseid', '')):
            errors.append('baseid: invalid')
    elif category == 'quests':
        prose('safe_basic', row.get('safe_basic', ''), 8, 60)
    elif category == 'quest_rules':
        topics = catalog_topics()
        rules = row.get('rules', [])
        if not 0 <= len(rules) <= 3 or (not rules and not row.get('skip_reason')):
            errors.append('rules: zero to three, with a skip_reason when zero')
        for n, rule in enumerate(rules):
            if not re.fullmatch(r'[a-z0-9][a-z0-9_.-]{2,95}', rule.get('id', '')) or rule['id'].endswith('.'):
                errors.append('rule %d: invalid id' % n)
            if not 1 <= len(rule.get('appends', [])) <= 4:
                errors.append('rule %d: one to four appends' % n)
            for m, append in enumerate(rule.get('appends', [])):
                if append.get('topic') not in topics:
                    errors.append('rule %d append %d: unknown topic %s' % (n, m, append.get('topic')))
                if not append.get('basic_text') and not append.get('advanced_text'):
                    errors.append('rule %d append %d: no text' % (n, m))
                for level in ('basic_text', 'advanced_text'):
                    if append.get(level):
                        prose('rule %d append %d %s' % (n, m, level), append[level], 6, 60)
                        if len(append[level]) > 400:
                            errors.append('rule %d append %d %s: over 400 characters' % (n, m, level))
    return errors


def quest_rule_errors(row, candidate):
    """A rule's stage must be a stage the dump and the wiki stage table both list; one rule per stage and slug."""
    allowed = {s['stage'] for s in (candidate.get('facts') or {}).get('stages', [])}
    errors, seen = [], set()
    for n, rule in enumerate(row.get('rules', [])):
        stage = rule.get('trigger', {}).get('stage')
        if not isinstance(stage, int) or stage not in allowed:
            errors.append('rule %d: stage %s is not a listed stage' % (n, stage))
        if rule.get('id') in seen:
            errors.append('rule %d: duplicate id' % n)
        seen.add(rule.get('id'))
    return errors


def prose_of(category, row):
    if category == 'bios':
        return {k: v for k, v in row.get('fields', {}).items() if k != 'worldknowledge_tags'}
    if category == 'npc_lore':
        return {'basic': row.get('basic', ''), 'advanced': row.get('advanced', '')}
    if category in ('topic_lore', 'factions'):
        return {'basic': row.get('topic_desc_basic', ''), 'advanced': row.get('topic_desc', '')}
    if category == 'items':
        return {'description': row.get('description', '')}
    if category == 'quest_rules':
        return {'r%d.a%d.%s' % (n, m, level): append[level] for n, rule in enumerate(row.get('rules', []))
                for m, append in enumerate(rule.get('appends', [])) for level in ('basic_text', 'advanced_text')
                if append.get(level)}
    return {'safe_basic': row.get('safe_basic', '')}


def lore_flags(category, row, candidate):
    flags = []
    texts = prose_of(category, row)
    joined = ' '.join(texts.values())
    basic = texts.get('basic') or texts.get('core') or joined
    if category == 'quest_rules':
        # Quest rules state outcomes by design (they apply only once the stage is reached); the checks left are
        # out-of-world wording, second person, gameplay detail and faction secrets in a public (basic) text.
        for label, text in texts.items():
            hit = OUT_OF_WORLD.search(text.replace('{{player}}', ''))
            if hit:
                flags.append('out-of-world wording in %s: %s' % (label, hit.group(0)))
            if label.endswith('basic_text') and SECRET.search(text):
                flags.append('faction-only fact in a public basic text: %s' % SECRET.search(text).group(0))
        if re.search(r'you(r|rself)?', joined, re.I):
            flags.append('second-person wording')
        if GAMEPLAY.search(joined):
            flags.append('gameplay detail: %s' % GAMEPLAY.search(joined).group(0))
        return flags
    for label, text in texts.items():
        if SPOILER.search(text) and label != 'advanced':
            flags.append('possible spoiler in %s: %s' % (label, SPOILER.search(text).group(0)))
        hit = OUT_OF_WORLD.search(text.replace(PLACEHOLDER, ''))
        if hit:
            flags.append('out-of-world wording in %s: %s' % (label, hit.group(0)))
    era = (candidate.get('facts') or {}).get('era_hint')
    tags = articles.classes(row.get('fields', {}).get('worldknowledge_tags', '') if category == 'bios'
                            else row.get('knowledge_class_basic', row.get('basic_classes', '')))
    if era == 'prewar' and (POSTWAR.search(joined) or set(tags) - {'prewar', 'prewar_culture', 'sanctuary_hills'}):
        flags.append('prewar identity: postwar facts or tags')
    if 'prewar' in tags and POSTWAR.search(basic):
        flags.append('prewar basic tier carries postwar fact: %s' % POSTWAR.search(basic).group(0))
    if SECRET.search(basic) and set(tags) & PUBLIC_CLASSES:
        flags.append('faction-only fact in a public basic tier: %s' % SECRET.search(basic).group(0))
    if re.search(r'\byou(r|rself)?\b', joined.replace(PLACEHOLDER, ''), re.I):
        flags.append('second-person wording')
    hit = GAMEPLAY.search(joined)
    if hit:
        flags.append('gameplay detail: %s' % hit.group(0))
    every = set(tags) | set(articles.classes(row.get('knowledge_class', row.get('advanced_classes', ''))))
    runtime = sorted(c for c in every if c.startswith('player_') or c.endswith('_observed'))
    if runtime:
        flags.append('runtime-only access tags in a static row: %s' % ','.join(runtime))
    if category == 'bios' and 'prewar' in tags and era != 'prewar':
        flags.append('prewar tag on a postwar identity')
    if category != 'bios' and 'common' in tags:
        flags.append('common basic tier: confirm nearly everyone knows this')
    if category != 'bios' and tags and all(t.endswith('_lore') for t in tags):
        flags.append('basic tier uses only expertise (_lore) classes; regional basics use commonwealth, far_harbor or nuka_world')
    if (candidate.get('facts') or {}).get('starts_dead'):
        flags.append('every placement starts dead: confirm a speaking character exists')
    return flags


def check(category, row, candidate, source_grams, classes):
    """Return (status, reasons) for one generated row."""
    reasons = schema_errors(category, row, classes)
    if category == 'quest_rules':
        reasons += quest_rule_errors(row, candidate)
    for label, text in prose_of(category, row).items():
        copied = ngrams(text) & source_grams
        if copied:
            reasons.append('copy guard: %s repeats "%s"' % (label, sorted(copied)[0]))
    if reasons:
        return 'rejected', reasons
    flags = lore_flags(category, row, candidate)
    return ('flagged', flags) if flags else ('ok', [])


def source_grams_for(candidate, shipped_grams):
    """Twelve-word shingles of the wiki text and dump facts a row was generated from, plus the shipped catalog."""
    grams = set(shipped_grams)
    wiki = candidate.get('wiki') or {}
    grams |= ngrams(wiki.get('text', ''))
    grams |= ngrams(' '.join(str(v) for v in (wiki.get('infobox') or {}).values()))
    grams |= ngrams(json.dumps(candidate.get('facts', {})))
    return grams


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('review', type=Path, help='Review jsonl written by generate.py')
    args = parser.parse_args()
    shipped = set().union(*(ngrams(t) for t in shipped_texts()))
    classes = known_classes()
    rows = read_jsonl(args.review)
    for record in rows:
        if record.get('row') is not None:
            record['status'], record['reasons'] = check(record['category'], record['row'], record['candidate'],
                                                        source_grams_for(record['candidate'], shipped), classes)
    write_jsonl(args.review, rows)
    queue = [r for r in rows if r.get('status') != 'ok']
    write_jsonl(args.review.with_suffix('.queue.jsonl'), queue)
    counts = {s: sum(r.get('status') == s for r in rows) for s in ('ok', 'flagged', 'rejected', 'error')}
    print(json.dumps({'rows': len(rows), **counts, 'queue': len(queue)}))


if __name__ == '__main__':
    main()
