#!/usr/bin/env python3
"""Fetch Fallout Wiki pages through the MediaWiki API into a private, resumable cache.

Walks Fallout 4 and add-on categories (or reads an explicit title list), then fetches each page's latest revision
in batches. Every cached page records its source URL, title, revision ID, retrieval date and licence. No HTML
scraping: only api.php on fallout.fandom.com, with fallout.wiki as the fallback host. At most one request per
second per host, exponential backoff on 429/5xx, and a run-time budget so a run can be stopped and resumed.
"""
import argparse
import hashlib
import json
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import urllib.robotparser
from datetime import date
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))
from catalog_lib import outside_checkout, write_jsonl  # noqa: E402

USER_AGENT = 'SYNTH-catalog-pipeline/1.0 (+https://github.com/Dwemer-Dynamics/SYNTH; MediaWiki API, 1 req/s)'
HOSTS = {
    'fandom': {'base': 'https://fallout.fandom.com', 'api': '/api.php', 'wiki': '/wiki/',
               'license': 'CC-BY-SA-3.0', 'license_url': 'https://creativecommons.org/licenses/by-sa/3.0/',
               'rights_url': 'https://www.fandom.com/licensing'},
    'falloutwiki': {'base': 'https://fallout.wiki', 'api': '/api.php', 'wiki': '/wiki/',
                    'license': 'CC-BY-SA-4.0', 'license_url': 'https://creativecommons.org/licenses/by-sa/4.0/',
                    'rights_url': 'https://fallout.wiki/'},
}
CATEGORIES = {
    'characters': ['Fallout 4 human characters', 'Fallout 4 ghoul characters', 'Fallout 4 synth characters',
                   'Fallout 4 super mutant characters', 'Fallout 4 robots and computers', 'Fallout 4 companions',
                   'Fallout 4 animal characters', 'Far Harbor human characters', 'Far Harbor synth characters',
                   'Far Harbor Children of Atom characters', 'Far Harbor robots and computers',
                   'Nuka-World human characters', 'Nuka-World robots and computers', 'Automatron robots and computers',
                   'Automatron characters', 'Vault-Tec Workshop characters'],
    'locations': ['Fallout 4 locations', 'Fallout 4 settlements', 'Fallout 4 unmarked locations',
                  'Far Harbor locations', 'Nuka-World locations', 'Nuka-World rides', 'Automatron locations',
                  'Vault-Tec Workshop locations'],
    'creatures': ['Fallout 4 creatures', 'Far Harbor creatures', 'Nuka-World creatures'],
    'items': ['Fallout 4 weapons', 'Fallout 4 unique weapons', 'Fallout 4 armor and clothing',
              'Fallout 4 unique armor and clothing', 'Fallout 4 consumables', 'Fallout 4 junk items',
              'Fallout 4 miscellaneous items', 'Far Harbor consumables', 'Far Harbor armor and clothing',
              'Far Harbor unique weapons', 'Nuka-World consumables', 'Nuka-World armor and clothing',
              'Nuka-World junk items'],
    'quests': ['Fallout 4 quests', 'Fallout 4 side quests', 'Fallout 4 miscellaneous quests',
               'Far Harbor quests', 'Nuka-World quests', 'Automatron quests', 'Vault-Tec Workshop quests'],
    'perks': ['Fallout 4 perks', 'Far Harbor perks', 'Nuka-World perks'],
    'factions': ['Fallout 4 factions', 'Far Harbor factions', 'Nuka-World factions', 'Automatron factions'],
}
# Subcategories that hold meta pages, files or people outside the game world.
SKIP_SUBCATEGORY = re.compile(r'dialogue|script|mentioned|cut |cut$|voice|image|artist|designer|programmer|quality|'
                              r'music|song|achievement|gameplay|discussion|source text|holotape|note|template', re.I)
# Sections that carry no paraphrasable lore (lists, mechanics, production notes).
SKIP_SECTION = re.compile(r'^(notes|behind the scenes|bugs|gallery|appearances|references|quotes|dialogue|inventory|'
                          r'locations?|variants|crafting|weapon mods|mods|related quests?|interactions|'
                          r'interactions overview|effects of player.s actions|achievements?|trivia|walkthrough|'
                          r'quest stages|stats|perks|equipment|other interactions|see also|external links|'
                          r'videos|production|technical|endings|quick walkthrough|detailed walkthrough)$', re.I)
TEXT_LIMIT = 12000


class Client:
    """Rate-limited MediaWiki API client for one host."""

    def __init__(self, host, interval):
        self.host, self.info, self.interval, self.last = host, HOSTS[host], interval, 0.0
        self.requests = 0

    def get(self, params):
        url = self.info['base'] + self.info['api'] + '?' + urllib.parse.urlencode(
            {**params, 'format': 'json', 'formatversion': '2', 'maxlag': '5'})
        for attempt in range(6):
            wait = self.last + self.interval - time.monotonic()
            if wait > 0:
                time.sleep(wait)
            self.last = time.monotonic()
            self.requests += 1
            try:
                request = urllib.request.Request(url, headers={'User-Agent': USER_AGENT, 'Accept-Encoding': 'identity'})
                with urllib.request.urlopen(request, timeout=60) as response:
                    payload = json.loads(response.read().decode('utf-8'))
                if payload.get('error', {}).get('code') == 'maxlag':
                    raise urllib.error.HTTPError(url, 503, 'maxlag', {}, None)
                return payload
            except urllib.error.HTTPError as error:
                if error.code == 403 or error.code == 404:
                    raise
                retry = error.headers.get('Retry-After') if error.headers else None
                delay = float(retry) if retry and retry.isdigit() else min(60, 2 ** (attempt + 1))
            except (urllib.error.URLError, TimeoutError, ConnectionError, json.JSONDecodeError):
                delay = min(60, 2 ** (attempt + 1))
            time.sleep(delay)
        raise RuntimeError('%s: API unavailable after retries' % self.host)


def robots_allows(client):
    """True unless a readable robots.txt disallows api.php. A challenge page or outage is recorded, not evaded."""
    url = client.info['base'] + '/robots.txt'
    try:
        request = urllib.request.Request(url, headers={'User-Agent': USER_AGENT})
        with urllib.request.urlopen(request, timeout=30) as response:
            body = response.read(200000).decode('utf-8', errors='replace')
    except (urllib.error.URLError, TimeoutError, ConnectionError) as error:
        return True, 'robots.txt unavailable (%s); API reuse governed by the site licence' % error
    if '<html' in body[:500].lower():
        return True, 'robots.txt served an HTML challenge; API reuse governed by the site licence'
    parser = urllib.robotparser.RobotFileParser()
    parser.parse(body.splitlines())
    allowed = parser.can_fetch(USER_AGENT, client.info['base'] + client.info['api'])
    return allowed, 'robots.txt %s api.php' % ('allows' if allowed else 'disallows')


def page_path(cache, host, title):
    digest = hashlib.sha1(title.encode('utf-8')).hexdigest()
    return cache / 'pages' / host / digest[:2] / (digest + '.json')


def walk(client, categories, depth):
    """Return {title: [categories]} for article pages in the categories and their non-meta subcategories."""
    members = {}
    seen = set()
    queue = [(c, 0) for c in categories]
    while queue:
        category, level = queue.pop(0)
        if category in seen:
            continue
        seen.add(category)
        params = {'action': 'query', 'list': 'categorymembers', 'cmtitle': 'Category:' + category,
                  'cmtype': 'page|subcat', 'cmlimit': '500'}
        while True:
            payload = client.get(params)
            for member in payload.get('query', {}).get('categorymembers', []):
                if member['ns'] == 14:
                    sub = member['title'].split(':', 1)[1]
                    if level < depth and not SKIP_SUBCATEGORY.search(sub):
                        queue.append((sub, level + 1))
                elif member['ns'] == 0:
                    members.setdefault(member['title'], []).append(category)
            if 'continue' not in payload:
                break
            params = {**params, **payload['continue']}
    return members


def infobox(wikitext):
    """First {{Infobox ...}} as a flat field map (values reduced to plain text)."""
    start = wikitext.find('{{Infobox')
    if start < 0:
        return {}
    level, end = 0, start
    while end < len(wikitext) - 1:
        pair = wikitext[end:end + 2]
        level += 1 if pair == '{{' else -1 if pair == '}}' else 0
        end += 2 if pair in ('{{', '}}') else 1
        if level == 0:
            break
    body = wikitext[start + 2:end - 2]
    fields = {}
    for part in re.split(r'\n\s*\|', body)[1:]:
        if '=' in part:
            key, value = part.split('=', 1)
            ids = re.findall(r'\{\{(?:ID|DLC ID)\|([0-9A-Fa-f]{6,8})', value)
            fields[key.strip().lower()] = ' / '.join(ids) if ids else plain(value)[:300]
    return fields


def plain(wikitext):
    """Readable text from wikitext: templates, tables, files, refs and markup removed; links reduced to labels."""
    text = re.sub(r'<!--.*?-->', '', wikitext, flags=re.S)
    text = re.sub(r'<ref[^>/]*/>|<ref[^>]*>.*?</ref>', '', text, flags=re.S | re.I)
    text = re.sub(r'\{\|.*?\|\}', '', text, flags=re.S)
    for _ in range(8):
        text, count = re.subn(r'\{\{[^{}]*\}\}', '', text)
        if not count:
            break
    text = re.sub(r'\[\[(?:File|Image|Category|[a-z]{2}):[^\[\]]*(?:\[\[[^\]]*\]\][^\[\]]*)*\]\]', '', text, flags=re.I)
    text = re.sub(r'\[\[(?:[^|\]]*\|)?([^\]]*)\]\]', r'\1', text)
    text = re.sub(r'\[https?://\S+ ([^\]]*)\]', r'\1', text)
    text = re.sub(r'<br\s*/?>', ' ', text, flags=re.I)
    text = re.sub(r'<[^>]+>', '', text)
    text = text.replace("'''", '').replace("''", '').replace('&nbsp;', ' ')
    text = re.sub(r'^[*#:;]+\s*', '', text, flags=re.M)
    return re.sub(r'[ \t]+', ' ', text).strip()


def article_text(wikitext):
    """Lead plus lore sections, without the infobox and list/mechanics sections, capped for prompts."""
    chunks = re.split(r'^(={2,6})\s*(.*?)\s*\1\s*$', wikitext, flags=re.M)
    kept = [chunks[0]]
    skipping_level = None
    for i in range(1, len(chunks) - 1, 3):
        level, heading, body = len(chunks[i]), plain(chunks[i + 1]), chunks[i + 2]
        if skipping_level is not None and level > skipping_level:
            continue
        skipping_level = level if SKIP_SECTION.match(heading) else None
        if skipping_level is None:
            kept.append('\n%s:\n%s' % (heading, body))
    text = re.sub(r'\n{3,}', '\n\n', plain('\n'.join(kept)))
    return text[:TEXT_LIMIT]


def source_record(info, title, revision, retrieved):
    slug = urllib.parse.quote(title.replace(' ', '_'), safe='()_,:\'!-')
    url = info['base'] + info['wiki'] + slug
    return {'title': title, 'source_url': url, 'history_url': url + '?action=history',
            'revision_id': revision, 'permanent_url': url + '?oldid=%s' % revision if revision else None,
            'retrieved_at': retrieved, 'license': info['license'], 'license_url': info['license_url'],
            'rights_url': info['rights_url'], 'attribution': 'Fallout Wiki contributors (%s)' % info['base']}


def fetch_pages(client, cache, titles, deadline, batch):
    """Fetch uncached titles; returns (fetched, missing, stopped_early)."""
    pending = [t for t in titles if not page_path(cache, client.host, t).is_file()]
    fetched = missing = 0
    today = date.today().isoformat()
    for i in range(0, len(pending), batch):
        if time.monotonic() > deadline:
            return fetched, missing, True
        group = pending[i:i + batch]
        payload = client.get({'action': 'query', 'prop': 'revisions|categories', 'rvprop': 'ids|timestamp|content',
                              'rvslots': 'main', 'cllimit': 'max', 'redirects': '1', 'titles': '|'.join(group)})
        query = payload.get('query', {})
        aliases = {r['from']: r['to'] for r in query.get('normalized', []) + query.get('redirects', [])}
        pages = {p['title']: p for p in query.get('pages', [])}
        for title in group:
            final = title
            while final in aliases and aliases[final] != final:
                final = aliases[final]
            page = pages.get(final, {'missing': True})
            if page.get('missing') or not page.get('revisions'):
                record = {'requested_title': title, 'missing': True, 'host': client.host, 'retrieved_at': today}
                missing += 1
            else:
                revision = page['revisions'][0]
                wikitext = revision['slots']['main'].get('content', '')
                record = {'requested_title': title, 'host': client.host, 'pageid': page['pageid'],
                          'timestamp': revision['timestamp'],
                          'categories': [c['title'].split(':', 1)[1] for c in page.get('categories', [])],
                          'infobox': infobox(wikitext), 'text': article_text(wikitext),
                          'source': source_record(client.info, final, revision['revid'], today)}
                fetched += 1
            path = page_path(cache, client.host, title)
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text(json.dumps(record, ensure_ascii=False) + '\n', encoding='utf-8')
    return fetched, missing, False


def write_sources(cache):
    """Rebuild sources.jsonl (one row per cached page: URL, title, revision ID, licence) from the page cache."""
    rows = []
    for path in sorted((cache / 'pages').glob('*/*/*.json')):
        record = json.loads(path.read_text(encoding='utf-8'))
        if not record.get('missing'):
            rows.append({**record['source'], 'host': record['host'], 'requested_title': record['requested_title']})
    rows.sort(key=lambda r: (r['host'], r['title']))
    write_jsonl(cache / 'sources.jsonl', rows)
    return len(rows)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--cache', type=Path, required=True, help='Wiki cache folder, outside the checkout')
    parser.add_argument('--kind', action='append', choices=sorted(CATEGORIES), help='Category set to walk (repeatable)')
    parser.add_argument('--category', action='append', default=[], help='Extra category name to walk (repeatable)')
    parser.add_argument('--titles', type=Path, help='Text file with one exact page title per line')
    parser.add_argument('--depth', type=int, default=1, help='Subcategory depth (default 1)')
    parser.add_argument('--host', choices=sorted(HOSTS), default='fandom')
    parser.add_argument('--no-fallback', action='store_true', help='Do not retry fallout.wiki when fandom refuses')
    parser.add_argument('--max-seconds', type=int, default=540, help='Stop cleanly after this many seconds')
    parser.add_argument('--batch', type=int, default=20, help='Titles per revisions request (max 50)')
    parser.add_argument('--interval', type=float, default=1.0, help='Seconds between requests (minimum 1.0)')
    args = parser.parse_args()
    cache = outside_checkout(args.cache, parser)
    deadline = time.monotonic() + args.max_seconds
    hosts = [args.host] + ([] if args.no_fallback or args.host == 'falloutwiki' else ['falloutwiki'])
    report = {'started': date.today().isoformat(), 'hosts': []}
    for host in hosts:
        client = Client(host, max(1.0, args.interval))
        allowed, robots = robots_allows(client)
        entry = {'host': host, 'robots': robots}
        report['hosts'].append(entry)
        if not allowed:
            continue
        try:
            titles = {}
            for kind in args.kind or []:
                path = cache / 'categories' / host / (kind + '.json')
                if not path.is_file():
                    path.parent.mkdir(parents=True, exist_ok=True)
                    path.write_text(json.dumps(walk(client, CATEGORIES[kind], args.depth), ensure_ascii=False,
                                               indent=1, sort_keys=True) + '\n', encoding='utf-8')
                titles.update(json.loads(path.read_text(encoding='utf-8')))
            if args.category:
                titles.update(walk(client, args.category, args.depth))
            if args.titles:
                titles.update({t.strip(): ['explicit'] for t in args.titles.read_text(encoding='utf-8').splitlines()
                               if t.strip()})
            fetched, missing, stopped = fetch_pages(client, cache, sorted(titles), deadline, min(50, args.batch))
            entry.update({'titles': len(titles), 'fetched': fetched, 'missing': missing, 'stopped_early': stopped,
                          'requests': client.requests})
            break
        except urllib.error.HTTPError as error:
            entry['refused'] = 'HTTP %d' % error.code
    report['sources'] = write_sources(cache)
    with (cache / 'runs.jsonl').open('a', encoding='utf-8') as stream:
        stream.write(json.dumps(report) + '\n')
    print(json.dumps(report))


if __name__ == '__main__':
    main()
