#!/usr/bin/env python3
"""
Eén schrijfwijze per tag in de meegeleverde oefeningenbestanden (zoals in TC Portaal): past ExerciseService::TAG_SAME
(uit de PHP) toe op data/exercises/*.json.gz (startpakket en onlinebasketballcoach.nl).

  python3 tools/tags_een_schrijfwijze.py          # schrijft de bestanden
  python3 tools/tags_een_schrijfwijze.py --check  # alleen tellen
"""
import glob, gzip, json, os, re, sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
php = open(os.path.join(ROOT, 'includes/Domain/Plans/ExerciseService.php'), encoding='utf-8').read()
block = php[php.index('public const TAG_SAME = ['):]
block = block[:block.index('];')]
SAME = {a.replace("\\'", "'"): b.replace("\\'", "'") for a, b in re.findall(r"'((?:[^'\\]|\\.)*)' => '((?:[^'\\]|\\.)*)'", block)}


def fix(tags):
    """Tags as a list (or "a,b" text): one spelling, unique (case-insensitive), order kept."""
    was_text = isinstance(tags, str)
    lst = tags.split(',') if was_text else list(tags or [])
    out = []
    for t in lst:
        t = str(t).strip()
        t = SAME.get(t.lower(), t)
        if t and t.lower() not in [x.lower() for x in out]:
            out.append(t)
    return ','.join(out) if was_text else out


def walk(items):
    n = 0
    for e in items:
        if isinstance(e, dict) and 'tags' in e and e['tags']:
            new = fix(e['tags'])
            if new != e['tags']:
                e['tags'] = new
                n += 1
    return n


def items_of(d):
    return d.get('exercises') or d.get('items') or []


files = sorted(glob.glob(os.path.join(ROOT, 'data/exercises/*.json.gz')))
check = '--check' in sys.argv
for f in files:
    gz = f.endswith('.gz')
    raw = gzip.open(f).read().decode('utf-8') if gz else open(f, encoding='utf-8').read()
    d = json.loads(raw)
    if not isinstance(d, dict):
        continue
    n = walk(items_of(d))
    print(f'{os.path.relpath(f, ROOT)}: {n} oefeningen aangepast')
    if n and not check:
        compact = not raw.lstrip().startswith('{\n')
        out = json.dumps(d, ensure_ascii=False, separators=(',', ':')) if compact else json.dumps(d, ensure_ascii=False, indent=1)
        if gz:
            with gzip.open(f, 'wb', 9) as g:
                g.write(out.encode('utf-8'))
        else:
            open(f, 'w', encoding='utf-8').write(out + ('\n' if raw.endswith('\n') else ''))
