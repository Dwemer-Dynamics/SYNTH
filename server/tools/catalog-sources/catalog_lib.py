"""Shared helpers for the knowledge-catalog source pipeline (dump, wiki fetch, candidates, generation, guards).

Every cache lives outside the checkout. Nothing here connects to a database or ships game text.
"""
import hashlib
import importlib.util
import json
import re
from pathlib import Path

TOOLS = Path(__file__).resolve().parents[1]
SERVER = TOOLS.parent
DATA = SERVER / 'data'
NGRAM = 12


def tool_module(filename):
    """Import a hyphenated sibling tool (for example export-fallout-actors.py) as a module."""
    spec = importlib.util.spec_from_file_location(filename.replace('-', '_')[:-3], TOOLS / filename)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def outside_checkout(path, parser):
    path = Path(path).resolve()
    if path.is_relative_to(SERVER.parent):
        parser.error('Caches and outputs must stay outside the checkout: %s' % path)
    return path


def read_jsonl(path):
    path = Path(path)
    if not path.is_file():
        return []
    with path.open(encoding='utf-8') as stream:
        return [json.loads(line) for line in stream if line.strip()]


def append_jsonl(path, record):
    with Path(path).open('a', encoding='utf-8', newline='\n') as stream:
        stream.write(json.dumps(record, ensure_ascii=False, sort_keys=True) + '\n')


def write_jsonl(path, records):
    Path(path).parent.mkdir(parents=True, exist_ok=True)
    with Path(path).open('w', encoding='utf-8', newline='\n') as stream:
        for record in records:
            stream.write(json.dumps(record, ensure_ascii=False, sort_keys=True) + '\n')


def sha256_text(text):
    return hashlib.sha256(text.encode('utf-8')).hexdigest()


def words(text):
    return re.findall(r"[a-z0-9']+", text.lower())


def ngrams(text, size=NGRAM):
    """Word n-grams for the copy guard (CHIM build_package.py rule: twelve consecutive words)."""
    w = words(text)
    return {' '.join(w[i:i + size]) for i in range(len(w) - size + 1)}


def name_key(value):
    """Loose display-name key for joining wiki titles to game records: drops game qualifiers and punctuation."""
    value = re.sub(r'\s*\((fallout 4|far harbor|nuka-world|automatron|vault-tec workshop|contraptions workshop|'
                   r'wasteland workshop|character|creature|quest|location|faction|perk|item|weapon|armor)\)\s*$',
                   '', value.strip(), flags=re.I)
    return re.sub(r'[^a-z0-9]+', ' ', value.lower()).strip()
