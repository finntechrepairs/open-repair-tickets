"""Checks every language file against the wording in the code. It needs no server: python3 test_languages.py"""

import glob, json, os, re, sys

ROOT = os.path.realpath(os.path.join(os.path.dirname(__file__), '..', 'repairs'))
failed = 0


def check(name, ok, info=''):
    global failed
    failed += not ok
    print(('ok    ' if ok else 'FAIL  ') + name + ('' if ok else '   -> ' + str(info)[:600]))


def text(lit):
    """The text of a 'string' or "string" as written in PHP or JavaScript."""
    q, body = lit[0], lit[1:-1]
    if q == "'" and lit.endswith("'") and '\\n' not in body and '\\u' not in body:
        return body.replace("\\'", "'").replace('\\\\', '\\')
    return (
        json.loads('"' + body.replace("\\'", "'").replace('"', '\\"').replace('\\\\"', '\\"') + '"')
        if q == "'"
        else json.loads(lit)
    )


used, odd = {}, []
files = glob.glob(ROOT + '/assets/*.js') + glob.glob(ROOT + '/**/*.php', recursive=True)
for f in sorted(files):
    src = open(f, encoding='utf-8').read()
    for m in re.finditer(r'(?<![\w$>:])tr\(\s*', src):
        lit = re.match(r'''("(?:[^"\\]|\\.)*"|'(?:[^'\\]|\\.)*')\s*[,)]''', src[m.end() :])
        where = os.path.relpath(f, ROOT) + ':' + str(src.count('\n', 0, m.start()) + 1)
        if 'function tr(' in src[max(0, m.start() - 9) : m.end()] or src[m.end() :].startswith('s, ...a'):
            continue
        if lit:
            used.setdefault(text(lit.group(1)), where)
        else:
            odd.append(where)
check('every tr(...) starts with plain wording, so it can be found and translated', not odd, odd)
check('the app has wording to translate', len(used) > 500, len(used))

holes = lambda s: sorted(re.findall(r'\{\d+\}', s))
langs = sorted(glob.glob(ROOT + '/assets/lang/*.js'))
check('there are language files', len(langs) >= 4, langs)
for f in langs:
    code = os.path.basename(f)[:-3]
    src = open(f, encoding='utf-8').read()
    try:
        w = json.loads(src[src.index('{') : src.rindex('}') + 1])
    except ValueError as e:
        check(f'{code}: the file can be read', False, e)
        continue
    check(f'{code}: has its own name', isinstance(w.get('@name'), str) and w['@name'].strip() != '')
    check(
        f'{code}: the file sets ORT_LANG and nothing else',
        re.fullmatch(r'\s*(/\*.*?\*/\s*)?var ORT_LANG = \{.*\};\s*', src, re.S) is not None,
    )
    missing = [k for k in used if not isinstance(w.get(k), str) or not w[k].strip()]
    check(f'{code}: has all {len(used)} pieces of wording', not missing, [(k, used[k]) for k in missing[:6]])
    extra = [k for k in w if k not in used and not k.startswith('@')]
    check(f'{code}: has nothing the app no longer uses', not extra, extra[:6])
    wrong = [k for k in used if isinstance(w.get(k), str) and holes(k) != holes(w[k])]
    check(f'{code}: keeps every {{0}} placeholder', not wrong, wrong[:6])
    kept = ['config.php', 'config.sample.php', 'reset-login.txt', 'https://', 'rk_', 'Stripe', 'Turnstile', 'SMTP']
    lost = [k for k in used if isinstance(w.get(k), str) and any((a in k) != (a in w[k]) for a in kept)]
    check(f'{code}: keeps file names and product names as they are', not lost, lost[:6])
    markup = [k for k in w if isinstance(w[k], str) and re.search(r'<[a-zA-Z/!]', w[k])]
    check(f'{code}: has no HTML in it', not markup, markup[:6])

print('\nfailed:', failed)
if __name__ == '__main__':
    raise SystemExit(failed > 0)
