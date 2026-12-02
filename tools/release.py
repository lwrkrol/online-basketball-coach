#!/usr/bin/env python3
"""
Nieuwe versie van Online Basketball Coach: versie ophogen (plugin-header, OBC_VERSION, readme "Stable tag"),
changelog in data/help/help.json (NL), data/help/help-en.json (EN) en readme.txt, commit + tag, en in dist/ de zip
(map online-basketball-coach/, zonder tools/ en CLAUDE.md) en een patch ten opzichte van de vorige tag.

  python3 tools/release.py 1.2.0 nl.txt en.txt

nl.txt en en.txt: één changelogregel per regel (zelfde volgorde). Controleer eerst of nieuwe teksten een Engelse
vertaling hebben (zie CLAUDE.md, missing_strings.py in de TC-repo).
"""
import json, os, re, subprocess, sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
os.chdir(ROOT)
if len(sys.argv) != 4:
    sys.exit(__doc__)
ver = sys.argv[1]
nl = [l.strip() for l in open(sys.argv[2], encoding='utf-8') if l.strip()]
en = [l.strip() for l in open(sys.argv[3], encoding='utf-8') if l.strip()]
if not re.fullmatch(r'\d+\.\d+\.\d+', ver) or not nl or len(nl) != len(en):
    sys.exit('Versie als 1.2.0 en evenveel NL- als EN-regels.')
run = lambda *a: subprocess.run(a, check=True, capture_output=True, text=True).stdout.strip()
prev = run('git', 'describe', '--tags', '--abbrev=0')

s = open('online-basketball-coach.php', encoding='utf-8').read()
old = re.search(r"define\( 'OBC_VERSION', '([\d.]+)' \);", s).group(1)
s = re.sub(r'( \* Version:\s+)[\d.]+', r'\g<1>' + ver, s, count=1).replace(f"define( 'OBC_VERSION', '{old}' );", f"define( 'OBC_VERSION', '{ver}' );")
open('online-basketball-coach.php', 'w', encoding='utf-8').write(s)

for f, items in [('data/help/help.json', nl), ('data/help/help-en.json', en)]:
    s = open(f, encoding='utf-8').read()
    m = re.search(r'\n(\s*)"changelog": \[\n(\s*)\{', s)
    ind = m.group(2); unit = ind[len(m.group(1)):] or '\t'; i2 = ind + unit; i3 = i2 + unit
    block = ind + '{\n' + i2 + f'"version": "{ver}",\n' + i2 + '"items": [\n' + ',\n'.join(i3 + json.dumps(x, ensure_ascii=False) for x in items) + '\n' + i2 + ']\n' + ind + '},\n'
    pos = m.end() - 1 - len(ind)
    s = s[:pos] + block + s[pos:]
    json.loads(s)
    open(f, 'w', encoding='utf-8').write(s)

r = open('readme.txt', encoding='utf-8').read()
r = re.sub(r'Stable tag: [\d.]+', 'Stable tag: ' + ver, r).replace('== Changelog ==\n', '== Changelog ==\n\n= ' + ver + ' =\n' + ''.join('* ' + x + '\n' for x in nl), 1)
open('readme.txt', 'w', encoding='utf-8').write(r)

run('git', 'add', '-A')
run('git', 'commit', '-m', f'Online Basketball Coach {ver}')
run('git', 'tag', f'v{ver}')
os.makedirs('dist', exist_ok=True)
zipf = f'dist/online-basketball-coach-{ver}.zip'
run('git', 'archive', '--format=zip', '--prefix=online-basketball-coach/', '-o', zipf, 'HEAD')
patch = subprocess.run(['git', 'diff', prev, 'HEAD', '--', '.', ':!tools', ':!CLAUDE.md', ':!.gitattributes', ':!.gitignore', ':!*.mo', ':!*.gz', ':!*.xlsx'], capture_output=True, text=True).stdout
open(f'dist/online-basketball-coach-{prev[1:]}-naar-{ver}.patch', 'w', encoding='utf-8').write(patch)
print(f'{old} -> {ver}: {zipf}')
