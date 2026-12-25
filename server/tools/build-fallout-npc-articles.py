#!/usr/bin/env python3
"""Merge the authored Fallout 4 NPC person articles (fallout_npc_articles.py) and the subject-bound person articles
(fallout_npc_lore_articles.jsonl) into the World Knowledge factory catalogue, its source records, vocabulary, manifest
and subject bindings (fallout_worldknowledge_subjects.csv), or verify that the checked-in files match (--check).

Every row is validated against the rules of synthWorldKnowledgeValidateFactoryRow and the alias ownership check.
Run tools/build-fallout-content-sql.py afterwards to regenerate the catalogue SQL.
"""
import argparse
import csv
import hashlib
import io
import json
import re
import sys
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))
from fallout_npc_articles import ENTRIES, UNCERTAIN  # noqa: E402

CATALOG_VERSION = 'content-v8-2026-12-24'
LORE_FILE = 'fallout_npc_lore_articles.jsonl'
TIES_FILE = 'fallout_worldknowledge_ties.json'
FIELDS = ['topic', 'aliases', 'topic_desc', 'knowledge_class', 'topic_desc_basic', 'knowledge_class_basic', 'tags', 'category']
BASE_TAGS = ['fallout four', 'person knowledge']
CLOSING = 'Present whereabouts and attitude toward a particular visitor come from the current encounter.'
LOST = {'fo4_jackson_automatron', 'fo4_zoe_automatron', 'fo4_liza_automatron', 'fo4_shades_automatron',
        'fo4_hurtz', 'fo4_porter_automatron', 'fo4_turing'}
LOST_CLOSING = "Ada's memories are the main surviving account of the caravan."
# Pack templates without an authored article in fallout_npc_articles.py, with the reason.
EXCLUDED = {
    'fo4_trudy': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_patrick': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_wolfgang': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_simone': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_wiseman': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_deirdre': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_holly': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_arlen_glass': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_supervisor_white': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_supervisor_brown': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_supervisor_greene': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_old_man_stockton': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_cricket': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_lucas_miller': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_doc_weathers': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_nat': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_mayor_mcdonough': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_pastor_clements': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_doctor_duff': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_professor_scara': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_polly': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_becky_fallon': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_wellingham': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_ann_codman': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_clarence_codman': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_ronnie_shaw': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_paladin_brandis': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_pam': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_ironsides': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_captain_zao': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_rex_goodman': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_katy': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_dr_penske': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_maria_summerset': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_mark_summerset': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_clair_hutchins': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_fred_allen': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_rufus_rubins': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_hawthorne': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_jacob_orden': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_swanson': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_deezer': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_penny_fitzgerald': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_doctor_patricia': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_honest_dan': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_mel': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_brooks': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_machete_mike': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_boxer': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_knight_captain_larsen': 'biography only; no public person article',
    'fo4_william_moseley': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_maddox': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_cleansed': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_commander_kaylor': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_edward_deegan': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_jack_cabot': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_lorenzo_cabot': 'biography only; no public person article',
    'fo4_wilhelmina_cabot': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_brother_thomas': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_henry_cooke': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_paul_pembroke': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_darcy_pembroke': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_pete_pembroke': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_nelson_latimer': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_malcom_latimer': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_colette': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_marowski': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_doc_crocker': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_scarlett': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_skinny_malone': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_darla': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_sinjin': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_slag': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_tommy_lonegan': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_z1_14': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_newton_oberly': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_lawrence_higgs': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_dean_volkert': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_knight_lucia': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_initiate_clarke': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_meg': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_fist': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_pickman': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_zeke': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_rowdy': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_duke': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_roxy': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_johnny_d': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_bluejay': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_jake_finch': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_bill_sutton': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_wally_warwick': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_janey_warwick': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_erin_reische': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_phil_wallace': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_gavin_everitts': 'subject-bound person article (fallout_npc_lore_articles.jsonl)',
    'fo4_dogmeat': 'the catalogue already ships the dogmeat person article',
    'fo4_deacon_cover_bunkerhill': 'disguise role; a generic name and a hidden identity',
    'fo4_deacon_cover_diamondcity': 'disguise role; a generic name and a hidden identity',
    'fo4_deacon_cover_memoryden': 'disguise role; a generic name and a hidden identity',
    'fo4_deacon_cover_goodneighbor': 'disguise role; a generic name and a hidden identity',
    'fo4_vault88_candidate_one': 'unnamed settler',
    'fo4_vault88_candidate_two': 'unnamed settler',
    'fo4_security_chief_andersen': 'feral ghoul; no rational subject or public knowledge',
    'fo4_julian_vault88': 'feral ghoul; no rational subject or public knowledge',
}
# Rule tags: they describe articles and are never granted to an NPC as a reader tag.
RULE_CLASSES = ['common', 'esoteric', 'knowall', 'prewar']
CLASS_RE = re.compile(r'^[a-z0-9][a-z0-9_]{0,100}$')
TAG_RE = re.compile(r"^[a-z0-9][a-z0-9 .'-]*$")


def sha(data):
    return hashlib.sha256(data).hexdigest()


def access_tag(value):
    """synthWorldKnowledgeNormalizeAccessTag for a plain name."""
    return re.sub(r'[^a-z0-9]+', '_', value.strip().lower()).strip('_')


def comparable(value):
    """synthWorldKnowledgeComparableTopic."""
    value = re.sub(r'[^a-z0-9\s]', ' ', value.strip().replace('_', ' ').lower())
    return re.sub(r'\s+', ' ', value).strip()


def classes(value):
    return [part.strip() for part in re.split(r'[,;]+', value) if part.strip()]


def fail(message):
    raise SystemExit('NPC article pack: ' + message)


def build_rows(root, base_rows, vocabulary, lore_topics):
    pack = json.loads((root / 'data/fallout4_content_pack.json').read_text(encoding='utf-8'))
    npcs = {npc['npc_name']: npc for npc in pack['npcs']}
    covered = [key for entry in ENTRIES for key in entry['keys']]
    if len(covered) != len(set(covered)):
        fail('a template appears in two articles')
    missing = set(npcs) - set(covered) - set(EXCLUDED)
    unknown = set(covered) - set(npcs)
    if missing or unknown or set(EXCLUDED) & set(covered):
        fail(f'template coverage mismatch: missing={sorted(missing)} unknown={sorted(unknown)}')
    known_classes = set(vocabulary['knowledge_classes'])
    topics = [access_tag(entry['name']) for entry in ENTRIES]
    # One name tag per person: the topic. Aliases are never access tags.
    name_tags = set(topics) | {row['topic'] for row in base_rows if row['category'] == 'person'} | set(lore_topics)
    base_topics = {row['topic'] for row in base_rows}
    if len(topics) != len(set(topics)) or set(topics) & base_topics:
        fail('duplicate topic')
    rows = []
    sources = []
    for entry, topic in zip(ENTRIES, topics):
        if topic != access_tag(npcs[entry['keys'][0]]['display_name']):
            fail(f'{topic} does not match its template display name')
        advanced_classes = [topic] + [c for c in classes(entry['advanced_classes']) if c != topic]
        basic_classes = classes(entry['basic_classes'])
        for value in advanced_classes + basic_classes:
            if not CLASS_RE.match(value) or access_tag(value) != value:
                fail(f'{topic}: invalid access tag {value}')
            if value not in known_classes and value not in name_tags:
                fail(f'{topic}: unknown access tag {value}')
        if len(set(advanced_classes)) != len(advanced_classes) or len(set(basic_classes)) != len(basic_classes):
            fail(f'{topic}: repeated access tag')
        if set(advanced_classes) & set(basic_classes) or not basic_classes:
            fail(f'{topic}: access tiers overlap or basic tier is unrestricted')
        tags = BASE_TAGS + entry['tags']
        if len(tags) != len(set(tags)) or not 4 <= len(tags) <= 8:
            fail(f'{topic}: tags must be four to eight unique values')
        for tag in tags:
            if tag != tag.lower() or not 2 <= len(tag.split()) <= 5 or not TAG_RE.match(tag):
                fail(f'{topic}: invalid tag {tag}')
        advanced = entry['advanced'] + ' ' + (LOST_CLOSING if entry['keys'][0] in LOST else CLOSING)
        basic = entry['basic']
        if not 40 <= len(advanced.split()) <= 280 or not 20 <= len(basic.split()) <= 220:
            fail(f'{topic}: article length outside bounds ({len(basic.split())}/{len(advanced.split())} words)')
        if '"' in basic + advanced or '\n' in basic + advanced or not (basic + advanced).isascii():
            fail(f'{topic}: unexpected character in text')
        rows.append({'topic': topic, 'aliases': entry['aliases'], 'topic_desc': advanced,
                     'knowledge_class': ','.join(advanced_classes), 'topic_desc_basic': basic,
                     'knowledge_class_basic': ','.join(basic_classes), 'tags': ', '.join(tags), 'category': 'person'})
        url = npcs[entry['keys'][0]]['source_url']
        sources.append({
            'topic': topic, 'source_url': url, 'source_urls': [url], 'history_urls': [url + '?action=history'],
            'evidence': 'Adapted from the SYNTH character pack template ' + ', '.join(entry['keys'])
                        + ' (fallout4_named_bios.csv) and established base-game and DLC lore.',
            'facts_scope': 'Basic: public role, place and community. Advanced: personal history for the subject, '
                           'listed acquaintances and close community.',
            'interpretation': 'Concise original paraphrase; hidden identities, quest twists and outcomes are omitted.',
            'uncertainties': UNCERTAIN.get(entry['keys'][0], []), 'revision_id': None, 'retrieved_at': None,
            'attribution': 'Fallout Wiki contributors (Fandom) through the character pack sources; see '
                           'fallout4_content_attribution.md.',
            'source_license': 'Fandom original pages CC-BY-SA-3.0; adapted catalogue CC-BY-SA-4.0.',
            'license': 'CC-BY-SA-4.0', 'license_url': 'https://creativecommons.org/licenses/by-sa/4.0/',
            'source_licenses': ['CC-BY-SA-3.0 (Fandom source summaries)', 'CC-BY-SA-4.0 (adapted catalogue)'],
            'disclosure': 'basic_community_scoped; advanced_subject_and_acquaintances', 'era': 'postwar'})
    # Alias ownership across the whole catalogue (synthWorldKnowledgeValidateAliasOwnership).
    owners = {comparable(row['topic']): row['topic'] for row in base_rows + rows}
    for row in base_rows + rows:
        for alias in [a.strip() for a in re.split(r'\s*[,;|]\s*', row['aliases']) if a.strip()]:
            key = comparable(alias)
            if key == '' or key == comparable(row['topic']) or owners.get(key, row['topic']) != row['topic']:
                fail(f"alias {alias} of {row['topic']} conflicts")
            owners[key] = row['topic']
    return rows, sources


def build_lore_rows(entries, base_rows, vocabulary):
    """Subject-bound person articles: catalogue rows, source records and subject bindings.

    Each entry names its NPC base records (Plugin.esm|00XXXXXX) instead of a pack template, plus the reader tags
    those NPCs carry. The advanced level opens to listed associates; the NPC itself never reads its own article
    (managers/WorldKnowledgeManager/PersonSubjects.php).
    """
    known_classes = set(vocabulary['knowledge_classes'])
    topics = [entry['topic'] for entry in entries]
    taken = {row['topic'] for row in base_rows}
    if len(topics) != len(set(topics)) or set(topics) & taken:
        fail('duplicate subject-bound topic')
    name_tags = {row['topic'] for row in base_rows if row['category'] == 'person'} | set(topics)
    rows, sources, bindings = [], [], []
    for entry in entries:
        topic = entry['topic']
        if topic != access_tag(entry['name']):
            fail(f'{topic} does not match its name')
        advanced_classes = [topic] + [c for c in classes(entry['advanced_classes']) if c != topic]
        basic_classes = classes(entry['basic_classes'])
        reader_tags = classes(entry['reader_tags'])
        for value in advanced_classes + basic_classes + reader_tags:
            if not CLASS_RE.match(value) or access_tag(value) != value:
                fail(f'{topic}: invalid access tag {value}')
            if value not in known_classes and value not in name_tags:
                fail(f'{topic}: unknown access tag {value}')
        if set(reader_tags) - known_classes or set(RULE_CLASSES) & set(reader_tags):
            fail(f'{topic}: reader tags must be vocabulary classes other than {", ".join(RULE_CLASSES)}')
        if len(set(advanced_classes)) != len(advanced_classes) or len(set(basic_classes)) != len(basic_classes):
            fail(f'{topic}: repeated access tag')
        if set(advanced_classes) & set(basic_classes) or not basic_classes:
            fail(f'{topic}: access tiers overlap or basic tier is unrestricted')
        tags = BASE_TAGS + entry['tags']
        if len(tags) != len(set(tags)) or not 4 <= len(tags) <= 8:
            fail(f'{topic}: tags must be four to eight unique values')
        for tag in tags:
            if tag != tag.lower() or not 2 <= len(tag.split()) <= 5 or not TAG_RE.match(tag):
                fail(f'{topic}: invalid tag {tag}')
        advanced, basic = entry['advanced'], entry['basic']
        if not 40 <= len(advanced.split()) <= 280 or not 20 <= len(basic.split()) <= 220:
            fail(f'{topic}: article length outside bounds ({len(basic.split())}/{len(advanced.split())} words)')
        if '"' in basic + advanced or '\n' in basic + advanced or not (basic + advanced).isascii():
            fail(f'{topic}: unexpected character in text')
        source = entry['source']
        if not str(source.get('source_url', '')).startswith('https://') or not isinstance(source.get('revision_id'), int):
            fail(f'{topic}: source record needs a URL and a revision ID')
        if not entry['subjects']:
            fail(f'{topic}: no subject')
        for key in entry['subjects']:
            plugin, _, form_id = key.partition('|')
            if not re.fullmatch(r'[A-Za-z0-9_ -]+\.es[mlp]', plugin) or not re.fullmatch(r'[0-9A-F]{8}', form_id):
                fail(f'{topic}: invalid subject {key}')
            bindings.append((plugin.lower(), form_id, topic, ','.join(reader_tags)))
        rows.append({'topic': topic, 'aliases': entry['aliases'], 'topic_desc': advanced,
                     'knowledge_class': ','.join(advanced_classes), 'topic_desc_basic': basic,
                     'knowledge_class_basic': ','.join(basic_classes), 'tags': ', '.join(tags), 'category': 'person'})
        sources.append({'topic': topic, **source})
    owners = {comparable(row['topic']): row['topic'] for row in base_rows + rows}
    for row in base_rows + rows:
        for alias in [a.strip() for a in re.split(r'\s*[,;|]\s*', row['aliases']) if a.strip()]:
            key = comparable(alias)
            if key == '' or key == comparable(row['topic']) or owners.get(key, row['topic']) != row['topic']:
                fail(f"alias {alias} of {row['topic']} conflicts")
            owners[key] = row['topic']
    return rows, sources, bindings


def check_vocabulary(root, rows, bindings, vocabulary):
    """Every access tag is a vocabulary class or a person name tag, and every class an article uses is held by someone.

    A class is held when a character template, a reader tag or a shipped faction (resources/factions) grants it, or
    when it is a location class (granted while standing there). Rule classes need no holder.
    """
    known = set(vocabulary['knowledge_classes'])
    people = {row['topic'] for row in rows if row['category'] == 'person'}
    held = set(RULE_CLASSES) | set(vocabulary['location_classes'])
    for pack in sorted((root / 'data/catalog-packs').glob('*.json')):
        manifest = json.loads(pack.read_text(encoding='utf-8'))
        if manifest['kind'] != 'fallout4_content':
            continue
        for name in manifest['files']:
            for npc in json.loads((root / 'data' / name).read_text(encoding='utf-8'))['npcs']:
                for tag in classes(npc['fields']['worldknowledge_tags']):
                    if tag not in known and tag not in people:
                        fail(f"template {npc['npc_name']}: tag {tag} is not in the vocabulary")
                    held.add(tag)
    held |= {tag for binding in bindings for tag in classes(binding[3])}
    factions = json.loads((root / 'resources/factions/fallout4-curated.json').read_text(encoding='utf-8'))['factions']
    held |= {faction['knowledge_tag'] for faction in factions if 'knowledge_tag' in faction}
    for row in rows:
        for field in ('knowledge_class', 'knowledge_class_basic'):
            for tag in classes(row[field]):
                tag = tag.lstrip('!')
                if tag not in known and tag not in people:
                    fail(f"{row['topic']}: access tag {tag} is not in the vocabulary")
                if tag in known and tag not in held:
                    fail(f"{row['topic']}: no template, reader tag, faction or place grants {tag}")
    if held - known - people:
        fail(f'held tags outside the vocabulary: {sorted(held - known - people)}')


def pack_bindings(root):
    """Subject bindings of the pack person articles: each template's base record and base aliases."""
    pack = json.loads((root / 'data/fallout4_content_pack.json').read_text(encoding='utf-8'))
    npcs = {npc['npc_name']: npc for npc in pack['npcs']}
    bindings = []
    for entry in ENTRIES:
        for key in entry['keys']:
            npc = npcs[key]
            if npc.get('mapping_kind', 'base') == 'base':
                for form_id in [npc['baseid']] + npc.get('base_aliases', []):
                    bindings.append((npc['plugin'].lower(), form_id, access_tag(entry['name']), ''))
    return bindings


def csv_line(row):
    stream = io.StringIO()
    csv.writer(stream, lineterminator='\n').writerow([row[field] for field in FIELDS])
    return stream.getvalue()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--check', action='store_true', help='Fail if the checked-in catalogue files differ')
    options = parser.parse_args()
    root = Path(__file__).resolve().parent.parent
    data = root / 'data'
    paths = {name: data / name for name in ['fallout_worldknowledge_parity_v1.csv', 'fallout_worldknowledge_sources.jsonl',
                                            'fallout_worldknowledge_vocabulary.json', 'fallout_worldknowledge_manifest.json']}
    lore_entries = [json.loads(line) for line in (root / 'tools' / LORE_FILE).read_text(encoding='utf-8').splitlines()
                    if line.strip()]
    pack_topics = {access_tag(entry['name']) for entry in ENTRIES} | {entry['topic'] for entry in lore_entries}

    lines = paths['fallout_worldknowledge_parity_v1.csv'].read_text(encoding='utf-8').splitlines(keepends=True)
    header, body = lines[0], [line for line in lines[1:] if next(csv.reader([line]))[0] not in pack_topics]
    base_rows = [dict(zip(FIELDS, values)) for values in csv.reader(body)]
    source_lines = [line for line in paths['fallout_worldknowledge_sources.jsonl'].read_text(encoding='utf-8').splitlines(keepends=True)
                    if json.loads(line)['topic'] not in pack_topics]
    vocabulary = json.loads(paths['fallout_worldknowledge_vocabulary.json'].read_text(encoding='utf-8'))
    manifest = json.loads(paths['fallout_worldknowledge_manifest.json'].read_text(encoding='utf-8'))

    rows, sources = build_rows(root, base_rows, vocabulary, {entry['topic'] for entry in lore_entries})
    pack_count = len(rows)
    lore_rows, lore_sources, lore_bindings = build_lore_rows(lore_entries, base_rows + rows, vocabulary)
    rows += lore_rows
    sources += lore_sources
    # Who knows whom (tools/catalog-sources/apply_ties.py): each acquaintance's name tag joins the advanced level.
    ties = json.loads((data / TIES_FILE).read_text(encoding='utf-8'))['ties'] if (data / TIES_FILE).is_file() else {}
    people = {row['topic'] for row in base_rows + rows if row['category'] == 'person'}
    by_topic = {row['topic']: row for row in rows}
    for topic, readers in ties.items():
        row = by_topic.get(topic) or fail(f'ties name {topic}, which is not a generated person article')
        advanced, basic = classes(row['knowledge_class']), set(classes(row['knowledge_class_basic']))
        for reader in readers:
            if reader not in people or reader == topic or reader in basic:
                fail(f'{topic}: tie {reader} is not another person article outside its basic level')
        row['knowledge_class'] = ','.join(advanced + [reader for reader in readers if reader not in advanced])
    bindings = sorted(set(pack_bindings(root) + lore_bindings))
    stream = io.StringIO()
    csv.writer(stream, lineterminator='\n').writerows([['plugin', 'formid', 'topic', 'reader_tags']] + [list(b) for b in bindings])
    subjects_text = stream.getvalue()
    catalog = header + ''.join(body) + ''.join(csv_line(row) for row in rows)
    source_text = ''.join(source_lines) + ''.join(json.dumps(record, ensure_ascii=False, separators=(',', ':')) + '\n' for record in sources)

    vocabulary['topics'] = [t for t in vocabulary['topics'] if t not in pack_topics] + [row['topic'] for row in rows]
    check_vocabulary(root, rows + base_rows, bindings, vocabulary)
    tags = [tag for row in rows for tag in row['tags'].split(', ')]
    vocabulary['lexical_tags'] += [tag for tag in dict.fromkeys(tags) if tag not in vocabulary['lexical_tags']]
    if 'person' not in vocabulary['categories_used']:
        vocabulary['categories_used'].append('person')
    total = len(base_rows) + len(rows)
    vocabulary['notes'] = (f'{total} reviewed topics: {len(base_rows)} topic articles kept as authored and {len(rows)} person '
                           'articles for named Fallout 4 NPCs. Access tags are the closed knowledge_classes plus person name '
                           'tags. Topic articles are basic common with a region, faction or profession advanced level; person '
                           'articles are basic home region or community, advanced associates and their groups, never the NPC '
                           'itself. Prewar is an era rule.')
    vocabulary_text = json.dumps(vocabulary, indent=2, ensure_ascii=False) + '\n'

    manifest['catalog_version'] = CATALOG_VERSION
    manifest['checksum_sha256'] = sha(catalog.encode('utf-8'))
    manifest['row_count'] = total
    manifest['source_snapshot']['checksum_sha256'] = sha(source_text.encode('utf-8'))
    manifest['source_snapshot']['row_count'] = total
    manifest['knowledge_vocabulary']['checksum_sha256'] = sha(vocabulary_text.encode('utf-8'))
    manifest['generation'] = {
        'method': f'The {len(base_rows)} topic articles (content-v4 and reviewed catalog-pipeline rows) are kept as authored; {pack_count} person articles for named NPCs in '
                  f'fallout4_named_bios.csv and {len(lore_rows)} subject-bound person articles ({LORE_FILE}) are '
                  'generated by tools/build-fallout-npc-articles.py.',
        'source_file': 'Person articles adapt the character pack rows and their recorded sources; per-topic records and '
                       'lore uncertainties are in the source snapshot. No live history or provider replay.'}
    coverage = manifest['coverage']
    coverage.update({'advanced_articles': total, 'basic_articles': total, 'new_articles': len(rows), 'revised_articles': 0,
                     'previous_catalog_rows': len(base_rows), 'person_articles': len(rows) + 2})
    manifest['editorial_review'] = {
        'status': 'approved', 'reviewer': 'P25b local lore review', 'reviewed_at': '2026-12-11',
        'method': 'Self-review of every person article for spoilers, hidden identities and access tiers; uncertain facts '
                  'are listed per topic in the source snapshot. Subject-bound articles passed the catalog pipeline '
                  'guards and a reviewer read of every public tier (2026-12-20). Local review, not release acceptance.'}
    manifest_text = json.dumps(manifest, indent=2, ensure_ascii=False) + '\n'

    outputs = {paths['fallout_worldknowledge_parity_v1.csv']: catalog, paths['fallout_worldknowledge_sources.jsonl']: source_text,
               paths['fallout_worldknowledge_vocabulary.json']: vocabulary_text, paths['fallout_worldknowledge_manifest.json']: manifest_text,
               data / 'fallout_worldknowledge_subjects.csv': subjects_text}
    for path, content in outputs.items():
        if options.check:
            if not path.is_file() or path.read_bytes() != content.encode('utf-8'):
                fail(f'stale generated file {path.name}')
        else:
            path.write_text(content, encoding='utf-8', newline='\n')
    print(f'{len(rows)} person articles ({len(lore_rows)} subject-bound) {"verified" if options.check else "written"}; '
          f'catalogue {total} rows; {len(bindings)} subject bindings.')


if __name__ == '__main__':
    main()
