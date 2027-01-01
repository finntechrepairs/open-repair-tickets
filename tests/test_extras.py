"""The extras (dashboard, people and stock) on a clean install: what they do, and attempts to get around them."""

import re, subprocess
from concurrent.futures import ThreadPoolExecutor
from client import *
import client

Browser('/setup/').ask(
    'go',
    {
        'code': 'open-sesame-123',
        'shop': 'S',
        'email': 'shop@example.com',
        'currency': 'gbp',
        'name': 'alex',
        'pass': 'correct horse',
        'data': DATA,
        'url': BASE,
        'timezone': 'Europe/London',
    },
)
time.sleep(2.2)
me = Browser('/staff/')
me.login('alex', 'correct horse')
S = lambda **k: me.ask('settings_save', k)
S(mail_how='smtp', mail_host='localhost', mail_port=8097, mail_user='user', mail_pass='pass')
new = lambda **k: me.ask('create', {'name': 'Sam', 'email': 'sam@example.com', 'type': 'Phone', **k})[1]['ticket']['id']
get = lambda i: me.ask('get', query='&id=' + i)[1]['ticket']
row = lambda i, who=me: [t for t in who.ask('list')[1]['tickets'] if t['id'] == i][0]
DAY = 86400


def rewrite(i, fn):
    """Change a ticket's file directly, to make one from another day."""
    t = read('tickets/' + i)
    fn(t)
    json.dump(t, open(f'{DATA}/tickets/{i}.json', 'w'))


# --- off until switched on
b = me.boot()
check('everything new starts off', not b['dash'] and not b['assign'] and not b['stock'] and b['people'] == [], b)
check('no stock while it is off', me.ask('stock')[1] == {'items': [], 'types': [], 'ok': True})
T = new()
for api, x in [
    ('stock_save', {'name': 'A'}),
    ('part', {'id': T, 'stock': 's000000000000'}),
    ('part_type', {'id': T, 'type': 't000000000000'}),
]:
    r = me.ask(api, x)
    check(f'{api} refused while stock is off', r[0] in (404, 409), r)
me.ask('save', {'id': T, 'who': 'alex'})
check('assigning is ignored while it is off', get(T)['who'] == '')
rewrite(T, lambda t: t.update(created=t['created'] - 90 * DAY))
check('nothing is called stuck while the dashboard is off', row(T)['stuck'] is False)
S(dash_on=True, assign_on=True, stock_on=True)
b = me.boot()
check('and can be switched on', b['dash'] and b['assign'] and b['stock'] and b['people'] == ['alex'], b)

# --- a second person, who is not an owner
me.ask('user_add', {'name': 'bo', 'pass': 'another horse', 'role': 'staff', 'now': 'correct horse'})
me.ask('user_add', {'name': '12345', 'pass': 'another horse', 'role': 'staff', 'now': 'correct horse'})
bo = Browser('/staff/')
bo.login('bo', 'another horse')

# --- who a repair belongs to
r = me.ask('save', {'id': T, 'who': 'bo'})
check(
    'assigned, and in the history once',
    r[1]['ticket']['who'] == 'bo' and [x['text'] for x in r[1]['ticket']['history']][-1:] == ['Assigned to bo'],
    r,
)
check('shown on the board', row(T)['who'] == 'bo')
check('a name that is all digits works too', me.ask('save', {'id': T, 'who': '12345'})[1]['ticket']['who'] == '12345')
r = me.ask('save', {'id': T, 'who': 'nobody'})
check('only to somebody with a login', r[0] == 404 and get(T)['who'] == '12345', r)
check('and not to a list', me.ask('save', {'id': T, 'who': ['bo']})[1]['ticket']['who'] == '')
me.ask('save', {'id': T, 'who': 'bo'})
n = len(get(T)['history'])
me.ask('save', {'id': T, 'who': 'bo', 'priority': 'high'})
check('saving the same person again adds nothing', len(get(T)['history']) == n)
me.ask('user_add', {'name': 'temp', 'pass': 'another horse', 'role': 'staff', 'now': 'correct horse'})
T2 = new()
me.ask('save', {'id': T2, 'who': 'temp'})
me.ask('user_remove', {'name': 'temp'})
r = me.ask('save', {'id': T2, 'who': 'temp', 'fault': 'still works'})
check('a ticket can be saved after its person has gone', r[0] == 200 and r[1]['ticket']['who'] == 'temp', r)
check('but they cannot be given another', me.ask('save', {'id': T, 'who': 'temp'})[0] == 404)
c = Browser('/', '203.0.113.7')
c.code = '1'
r = c.ask('open', {'number': T, 'email': 'sam@example.com'})
seen = json.dumps(r[1]) + json.dumps(c.ask('me')[1]) + c.go()[1]['raw']
check(
    'the customer never sees who it is assigned to',
    T in seen and '"photos"' in seen and '"who"' not in seen and 'Assigned' not in seen and '"bo"' not in seen,
    seen,
)

# --- tickets made by an older version have none of the new facts
old = new()
rewrite(
    old, lambda t: (t.pop('who'), t['parts'].append({'id': 'a1', 'name': 'Old part', 'cost': 100, 'qty': 2, 'state': 'fitted'}))
)
check('an old ticket opens and lists', row(old)['who'] == '' and get(old)['parts'][0]['name'] == 'Old part')
r = me.ask('part', {'id': old, 'part': 'a1', 'state': 'received'})
check('an old part can be changed', r[0] == 200 and r[1]['ticket']['parts'][0]['state'] == 'received', r)
check('and removed', me.ask('part', {'id': old, 'part': 'a1', 'remove': True, 'restock': True})[1]['ticket']['parts'] == [])

# --- stuck repairs
check('a new ticket is not stuck', row(old)['stuck'] is False)
check('one that has not moved for 90 days is', row(T)['stuck'] is True)
me.ask('move', {'id': T, 'stage': 'diagnosing'})
check('moving it starts the count again', row(T)['stuck'] is False and abs(row(T)['since'] - time.time()) < 20)


def moved(i, days):
    def f(t):
        for x in t['history']:
            if x['kind'] == 'stage':
                x['ts'] = int(time.time() - days * DAY)

    rewrite(i, f)


moved(T, 2.9)
check('not before the limit', row(T)['stuck'] is False)
moved(T, 3.01)
check('from the limit on', row(T)['stuck'] is True)
me.ask('note', {'id': T, 'text': 'still looking'})
check('a note does not count as moving on', row(T)['stuck'] is True)
r = S(stuck={'diagnosing': '0', 'ready': '9999', 'received': 'x', 'made_up': 5})[1]['settings']['stuck']
check(
    '0 is never, limits are kept sensible',
    r['diagnosing'] == 0 and r['ready'] == 365 and r['received'] == 0 and 'made_up' not in r,
    r,
)
check('the rest stay as they were', r['quote_sent'] == 7 and r['awaiting_parts'] == 14)
check('never means never', row(T)['stuck'] is False)
S(stuck={'diagnosing': 3, 'received': 3, 'ready': 1})
me.ask('archive', {'id': T, 'on': True})
check('an archived ticket is not stuck', row(T)['stuck'] is False)
me.ask('archive', {'id': T, 'on': False})

# --- the stock list
n = len(mails())
r = me.ask('stock_save', {'name': 'Screen <b>X</b>', 'sku': 'Shelf 2', 'cost': '12.50', 'low': '2', 'qty': '5'})
A = r[1]['made']
item = lambda i: [x for x in me.ask('stock')[1]['items'] if x['id'] == i][0]
check(
    'an item can be added',
    item(A) == {'id': A, 'is_low': False, 'name': 'Screen <b>X</b>', 'sku': 'Shelf 2', 'cost': 1250, 'low': 2, 'qty': 5},
    r,
)
for why, x in [
    ('no name', {'name': ' '}),
    ('cost that is not one', {'name': 'A', 'cost': 'lots'}),
    ('cost below nothing', {'name': 'A', 'cost': '-1'}),
    ('count below nothing', {'name': 'A', 'qty': '-1'}),
    ('half a part', {'name': 'A', 'qty': '1.5'}),
    ('far too many', {'name': 'A', 'qty': '9999999'}),
    ('a count that is a list', {'name': 'A', 'low': [1]}),
    ('an item that is not there', {'name': 'A', 'item': 'snope'}),
    ('an item that is a list', {'name': 'A', 'item': ['x']}),
]:
    before = me.ask('stock')[1]
    r = me.ask('stock_save', x)
    ok = r[0] in (400, 404) and me.ask('stock')[1] == before
    if why == 'a count that is a list':  # read as an empty box
        ok = r[0] == 200 and item(r[1]['made'])['low'] is None
        me.ask('stock_remove', {'item': r[1]['made']})
    check('stock refused: ' + why, ok, r)
me.ask('stock_save', {'item': A, 'name': 'Screen', 'sku': '', 'cost': '13', 'low': '2', 'qty': '500'})
check(
    'changing its details leaves the count alone', item(A)['qty'] == 5 and item(A)['cost'] == 1300 and item(A)['name'] == 'Screen'
)
me.ask('stock_add', {'item': A, 'n': '3'})
check('a delivery adds', item(A)['qty'] == 8)
check('but cannot take away', me.ask('stock_add', {'item': A, 'n': '-3'})[0] == 400 and item(A)['qty'] == 8)
me.ask('stock_count', {'item': A, 'n': '4'})
log = me.ask('stock_log', query='&item=' + A)[1]['log']
check(
    'a count corrects it, and every change is remembered',
    [(x['change'], x['now'], x['why'], x['by']) for x in log]
    == [(-4, 4, 'Counted', 'alex'), (3, 8, 'Arrived', 'alex'), (5, 5, 'First count', 'alex')],
    log,
)
check('no email while there is enough', len(mails()) == n)

# --- stock on a ticket
T3 = new()
r = bo.ask('part', {'id': T3, 'stock': A, 'qty': 1})
p = r[1]['ticket']['parts'][0]
check(
    'a part from stock brings its name and cost',
    (p['name'], p['cost'], p['qty'], p['state'], p['taken']) == ('Screen', 1300, 1, 'received', 1) and item(A)['qty'] == 3,
    r,
)
check('the stock says which ticket took it, and who', me.ask('stock_log', query='&item=' + A)[1]['log'][0]['why'] == T3)
check('still no email', len(mails()) == n)
r = me.ask('part', {'id': T3, 'stock': A, 'qty': 1})
check(
    'reaching the warning level sends one email',
    len(mails()) == n + 1 and 'Running low: Screen' in mails()[-1]['subject'],
    mails()[-1],
)
check('and says how many are left', 'Screen: 2 left' in mails()[-1]['text'])
r = me.ask('part', {'id': T3, 'stock': A, 'qty': 5})
big = r[1]['ticket']['parts'][2]
check(
    'too few: takes what there is, and is still needed', big['taken'] == 2 and big['state'] == 'needed' and item(A)['qty'] == 0, r
)
check('no second email while it stays low', len(mails()) == n + 1)
r = me.ask('part', {'id': T3, 'part': big['id'], 'take': True})
check('nothing more to take', r[1]['ticket']['parts'][2]['taken'] == 2 and item(A)['qty'] == 0)
me.ask('stock_add', {'item': A, 'n': 10})
r = me.ask('part', {'id': T3, 'part': big['id'], 'take': True})
check(
    'the rest can be taken once more arrive',
    r[1]['ticket']['parts'][2]['taken'] == 5 and r[1]['ticket']['parts'][2]['state'] == 'received' and item(A)['qty'] == 7,
    r,
)
r = me.ask('part', {'id': T3, 'part': big['id'], 'take': True})
check('taking twice takes nothing extra', item(A)['qty'] == 7)
me.ask('part', {'id': T3, 'part': big['id'], 'qty': 3})
check('needing fewer puts the others back', item(A)['qty'] == 9 and get(T3)['parts'][2]['taken'] == 3)
me.ask('part', {'id': T3, 'part': big['id'], 'qty': 4})
check('needing more waits to be asked', item(A)['qty'] == 9 and get(T3)['parts'][2]['taken'] == 3)
r = me.ask('part', {'id': T3, 'part': big['id'], 'qty': 1, 'cost': 'rubbish'})
check('a refused change moves no stock', r[0] == 400 and item(A)['qty'] == 9 and get(T3)['parts'][2]['qty'] == 4, r)
me.ask('part', {'id': T3, 'part': big['id'], 'remove': True, 'restock': True})
check('removed and put back', item(A)['qty'] == 12 and len(get(T3)['parts']) == 2)
me.ask('part', {'id': T3, 'part': big['id'], 'remove': True, 'restock': True})
check('a second press does not put them back again', item(A)['qty'] == 12)
me.ask('part', {'id': T3, 'part': get(T3)['parts'][0]['id'], 'remove': True})
check('removed because it was used or broken', item(A)['qty'] == 12 and len(get(T3)['parts']) == 1)
x = get(T3)['parts'][0]
r = me.ask('part', {'id': T3, 'part': x['id'], 'taken': 900, 'stock': 'other'})
check('a browser cannot claim that more was taken', get(T3)['parts'][0]['taken'] == x['taken'] and item(A)['qty'] == 12)
r = me.ask('part', {'id': T3, 'name': 'By hand', 'taken': 900, 'remove': False})
check('nor on a part added by hand', 'taken' not in r[1]['ticket']['parts'][-1], r)
for bad in ['snope', ['x'], {'a': 1}, 7]:
    r = me.ask('part', {'id': T3, 'stock': bad})
    check(f'an item that is not there: {bad}', r[0] == 404 and len(get(T3)['parts']) == 2, r)
check(
    'a ticket that is not there moves no stock',
    me.ask('part', {'id': 'FIX-AAAAAA', 'stock': A})[0] == 404 and item(A)['qty'] == 12,
)

# --- many at once
me.ask('stock_count', {'item': A, 'n': 10})
ts = [new() for _ in range(6)]
with ThreadPoolExecutor(8) as ex:
    rs = list(ex.map(lambda k: me.ask('part', {'id': ts[k % 6], 'stock': A, 'qty': 1})[0], range(24)))
took = sum(p['taken'] for t in ts for p in get(t)['parts'])
check(
    '24 at once for 10 in stock: 10 taken, none lost or made up',
    rs == [200] * 24 and took == 10 and item(A)['qty'] == 0,
    (rs, took),
)

# --- if the ticket cannot be saved, the stock goes back
me.ask('stock_count', {'item': A, 'n': 10})
T4 = new()
rewrite(T4, lambda t: t.update(parts=[{'id': f'p{i}', 'name': 'x', 'cost': 0, 'qty': 1, 'state': 'needed'} for i in range(99)]))
B = me.ask('stock_save', {'name': 'Glue', 'qty': '4', 'low': '0'})[1]['made']
r = me.ask('stock_type', {'name': 'Screen repair', 'parts': [{'item': A, 'qty': '1'}, {'item': B, 'qty': 2}]})
K = r[1]['made']
r = me.ask('part_type', {'id': T4, 'type': K})
check('a full ticket is refused before any stock moves', r[0] == 400 and item(A)['qty'] == 10 and item(B)['qty'] == 4, r)
# What a full disk would do: the stock has been taken, then saving the ticket fails.
php = f"""require '{os.path.realpath('../repairs')}/lib/boot.php'; require ORT_ROOT . '/lib/pay.php'; require ORT_ROOT . '/lib/stock.php';
try {{ change_with_stock('{T3}', 'x', function (&$t, $take) {{ echo $take('{A}', 3), ort_stock()->item('{A}')['qty']; throw new RuntimeException('full'); }}); }}
catch (RuntimeException $e) {{ echo $e->getMessage(); }}"""
inside = (
    ['docker', 'exec', '-u', 'www-data', 'ort-test'] if os.environ.get('ORT_PHP') else []
)  # as the same user as the web server
r = subprocess.run([*inside, 'php', '-r', php], capture_output=True, text=True)
check('a ticket that will not save leaves the stock as it was', r.stdout == '37full' and item(A)['qty'] == 10, r)
me.ask('stock_count', {'item': A, 'n': 10})

# --- repair types
r = me.ask('part_type', {'id': T2, 'type': K})
check(
    'a repair type adds all its parts',
    [(p['name'], p['qty'], p['taken']) for p in r[1]['ticket']['parts']] == [('Screen', 1, 1), ('Glue', 2, 2)]
    and item(A)['qty'] == 9
    and item(B)['qty'] == 2,
    r,
)
for why, x in [
    ('no name', {'name': '', 'parts': [{'item': A, 'qty': 1}]}),
    ('no parts', {'name': 'X', 'parts': []}),
    ('parts that are not a list', {'name': 'X', 'parts': 'x'}),
    ('a part that is not in stock', {'name': 'X', 'parts': [{'item': 'snope', 'qty': 1}]}),
    ('none of a part', {'name': 'X', 'parts': [{'item': A, 'qty': 0}]}),
    ('too many parts', {'name': 'X', 'parts': [{'item': f's{i}', 'qty': 1} for i in range(31)]}),
]:
    r = me.ask('stock_type', x)
    check('repair type refused: ' + why, r[0] in (400, 404) and len(r[1].get('types', [])) == 0, r)
check('staff cannot delete an item', bo.ask('stock_remove', {'item': B})[0] == 403 and item(B)['qty'] == 2)
r = me.ask('stock_remove', {'item': B})
check('the owner can, and it leaves its repair types', [p['item'] for p in r[1]['types'][0]['parts']] == [A], r)
check('tickets keep the part', get(T2)['parts'][1]['name'] == 'Glue')
r = me.ask('part', {'id': T2, 'part': get(T2)['parts'][1]['id'], 'remove': True, 'restock': True})
check('putting back a part that has been deleted does no harm', r[0] == 200 and len(r[1]['ticket']['parts']) == 1, r)
me.ask('stock_remove', {'item': A})
r = me.ask('part_type', {'id': T2, 'type': K})
check('a repair type with nothing left in it explains itself', r[0] == 400, r)
me.ask('stock_type_remove', {'type': K})
check('a repair type can be deleted', me.ask('stock')[1]['types'] == [])

# --- month by month
for t in me.ask('list')[1]['tickets']:
    me.ask('archive', {'id': t['id'], 'on': True})
    me.ask('destroy', {'id': t['id']})
check('staff do not see the figures', bo.ask('months')[0] == 403)


def done(quote, parts=0, ts=None, decline=False):
    i = new(quote=quote, labour='10')
    if parts:
        me.ask('part', {'id': i, 'name': 'P', 'cost': parts, 'qty': 2})
    me.ask('move', {'id': i, 'stage': 'completed'})
    if decline:
        rewrite(i, lambda t: t.update(decision={'what': 'declined', 'amount': t['quote'], 'ts': 0}))
    if ts:
        rewrite(i, lambda t: [x.update(ts=ts) for x in t['history'] if x['kind'] == 'stage'])
    return i


import datetime, zoneinfo

LONDON = zoneinfo.ZoneInfo('Europe/London')
now = datetime.datetime.now(LONDON)
start = now.replace(day=1, hour=0, minute=0, second=0, microsecond=0)
D = done('100', '15.25')
done('', '5')
done('80', decline=True)
done('60', ts=int(start.timestamp()) - 1)
done('61', ts=int(start.timestamp()))
me.ask('move', {'id': new(quote='999'), 'stage': 'cancelled'})
new(quote='999')
me.ask('archive', {'id': D, 'on': True})
r = me.ask('months')[1]
m = r['months']
check(
    'twelve months, newest first',
    len(m) == 12 and m[0]['month'] == now.strftime('%Y-%m') and m[0]['month'] > m[1]['month'] > m[11]['month'],
    m,
)
check(
    'this month: only what was completed, archived or not',
    {k: m[0][k] for k in ('done', 'unpriced', 'price', 'cost')}
    == {'done': 4, 'unpriced': 2, 'price': 16100, 'cost': 4000 + 3050 + 1000},
    m[0],
)
check(
    'a second before midnight belongs to last month',
    {k: m[1][k] for k in ('done', 'unpriced', 'price', 'cost')} == {'done': 1, 'unpriced': 0, 'price': 6000, 'cost': 1000},
    m[1],
)
check('no card payments column without any', r['cards'] is False)
os.makedirs(DATA + '/payments', exist_ok=True)
pays = lambda **k: {
    'id': pid(), 'kind': 'fee', 'live': True, 'currency': 'gbp', 'amount': 2000, 'refunded': 0, 'disputed': False,
    'state': 'paid', 'paid_at': int(time.time()), 'created': int(time.time()), 'checked': int(time.time()), 'token': '0' * 32,
    'label': 'x', 'lines': [], 'due': 0, 'invoice': '', 'intent': '', 'told': True, 'told_dispute': True, 'emailed': True,
    **k,
}  # fmt: skip
items = [
    pays(),
    pays(amount=5000, refunded=1000),
    pays(live=False, amount=77700),
    pays(state='open', amount=88800, paid_at=0),
    pays(disputed=True, amount=99900),
    pays(currency='eur', amount=300),
]
json.dump({'ticket': D, 'customers': [], 'items': items}, open(f'{DATA}/payments/{D}.json', 'w'))
r = me.ask('months')[1]
check(
    'card payments: real, paid, less refunds, not disputed, each currency on its own',
    r['cards'] and not r['test'] and r['months'][0]['cards'] == ['£60', '€3'],
    r['months'][0],
)

# --- nobody without a login, and nothing by a link
out = Browser('/staff/')
for api in ['stock', 'stock_log', 'months']:
    check(f'{api} needs a login', out.ask(api)[0] == 401)
for api in ['stock_save', 'stock_add', 'stock_count', 'stock_type', 'stock_type_remove', 'stock_remove', 'part_type']:
    check(f'{api} needs a login', out.ask(api, {'name': 'x'})[0] == 401)
    check(f'{api} needs this login\'s code', me.ask(api, {'name': 'x'}, code='0' * 32)[0] == 403)
    check(f'{api} cannot be done by a link', me.go(f'index.php?api={api}')[0] == 404)
check('an unknown stock request is refused', me.ask('stock_nope', {})[0] == 404)
for f in ['stock.php', 'dash.php']:
    r = http(f'{BASE}/lib/{f}')
    check(f'lib/{f} shows nothing', r[0] in (403, 404) and 'function' not in r[1]['raw'], r)

# --- a large stock list
big = {
    f's{i:012x}': {'name': f'Part {i}', 'sku': f'Shelf {i}', 'cost': i, 'low': 2, 'qty': 5, 'log': [{'ts': 1, 'by': 'alex', 'change': 1, 'now': 1, 'why': 'FIX-AAAAAA'}] * 20}
    for i in range(2000)
}  # fmt: skip
json.dump({'items': big, 'types': {}}, open(DATA + '/stock.json', 'w'))
r = me.ask('stock_save', {'name': 'One too many'})
check('the list stops at 2,000 items', r[0] == 409, r[1].get('error'))
T5 = new()
start = time.time()
r = me.ask('part', {'id': T5, 'stock': 's000000000005', 'qty': 1})
took = time.time() - start
check(f'taking a part from a full list takes {took:.2f}s', r[0] == 200 and took < 1.5, r)

log = open(DIR + '/php.log').read() if os.path.exists(DIR + '/php.log') else ''
check('no PHP errors', not re.search(r'PHP (Fatal|Warning|Deprecated|Notice|Parse)|TypeError|Undefined', log), log[-1500:])
print('\nfailed:', client.failed)
raise SystemExit(client.failed > 0)
