"""Bookings on a clean install: opening hours, the times on offer, fees up front, and attempts to get around them."""

import random, re, subprocess
from concurrent.futures import ThreadPoolExecutor
from datetime import date, datetime, timedelta
from zoneinfo import ZoneInfo
from client import *
import client

NOW = 'correct horse'
LONDON = ZoneInfo('Europe/London')
setup = {'code': 'open-sesame-123', 'shop': 'Example Repairs', 'email': 'shop@example.com', 'currency': 'gbp', 'name': 'alex'}
Browser('/setup/').ask('go', {**setup, 'pass': NOW, 'data': DATA, 'url': BASE, 'timezone': 'Europe/London'})
time.sleep(2.2)
me = Browser('/staff/')
me.login('alex', NOW)
S = lambda **k: me.ask('settings_save', {'now': NOW, **k})
S(mail_how='smtp', mail_host='localhost', mail_port=8097, mail_user='user', mail_pass='pass', proxy='cloudflare', request_on=True)
new = lambda **k: me.ask('create', {'name': 'Sam', 'email': 'sam@example.com', 'type': 'Phone', 'model': 'X', **k})[1]['ticket'][
    'id'
]
get = lambda i: me.ask('get', query='&id=' + i)[1]['ticket']
show = lambda i: me.ask('book_show', query='&id=' + i)[1]
REPAIRS = os.path.realpath('../repairs')
inside = ['docker', 'exec', '-u', 'www-data', 'ort-test'] if os.environ.get('ORT_PHP') else []
DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun']


def php(code):
    """Run some PHP against this install, as the web server's own user."""
    start = f"require '{REPAIRS}/lib/boot.php'; require ORT_ROOT . '/lib/pay.php'; require ORT_ROOT . '/lib/invoices.php';"
    r = subprocess.run([*inside, 'php', '-r', start + code], capture_output=True, text=True)
    return r.stdout or r.stderr


def tweak(i, **k):
    """Change a booking behind the app's back, to move time on."""
    php(
        f"ort_files()->change('bookings.json', function (&$d) {{ foreach (json_decode('{json.dumps(k)}', true) as $k => $v) $d['items']['{i}'][$k] = $v; }});"
    )


n_ip = 0


def ip():
    global n_ip
    n_ip += 1
    return f'198.51.{n_ip // 250}.{n_ip % 250 + 1}'


def customer(t, email='sam@example.com'):
    c = Browser('/', ip())
    r = c.ask('open', {'number': t, 'email': email}, code='1')
    c.code = r[1].get('code', '')
    return c, r[1].get('view')


def form(**k):
    """Send the request form from a new visitor, with an address of their own, which is in JO."""
    global JO
    b = Browser('/request/', ip())
    made = made_early.pop()
    JO = k.pop('email', f'jo{n_ip}@example.com')
    asked = {'name': 'Jo', 'email': JO, 'type': 'Phone', 'model': 'Y', 'fault': 'Broken', 'return': RET, 'made': made}
    return b.ask('send', {**asked, **k})


def stock_up(n):
    global made_early
    made_early = [Browser('/request/', ip()).boot()['made'] for _ in range(n)]
    time.sleep(3.2)


at = lambda d, t: int(datetime.fromisoformat(f'{d}T{t}').replace(tzinfo=LONDON).timestamp())
clock = lambda ts: datetime.fromtimestamp(ts, LONDON).strftime('%H:%M')
today = datetime.now(LONDON).date()
D = lambda n: str(today + timedelta(days=n))
every = lambda h: {d: h for d in DAYS}
offered = lambda: Browser('/request/', ip()).ask('times')[1]['times']
on = lambda d: [clock(x) for x in offered().get(d, [])]
RET = Browser('/request/').boot()['returns'][0]
stock_up(40)

# --- off until switched on
T = new()
b = Browser('/request/', ip()).boot()
check('bookings start off', not me.boot()['book']['on'] and not b['book']['on'] and b['times'] == {} or b['times'] == [], b)
c, v = customer(T)
check('no booking on the customer page', v['book'] == {'booking': None, 'can': False, 'fee': None}, v['book'])
r = c.ask('book', {'start': at(D(1), '10:00')})
check('a customer cannot book while it is off', r[0] == 409, r)
r = me.ask('book_set', {'id': T, 'date': D(1), 'time': '10:00'})
check('nor can staff', r[0] == 409 and show(T)['booking'] is None, r)
r = form(start=at(D(1), '10:00'))
check('the form takes no notice of a time', r[0] == 200 and r[1]['booking'] is None and r[1]['why'] == '', r)

# --- settings
for why, k in [
    ('open when nobody is', {'book_on': True, 'book_hours': every('')}),
    ('hours that are not hours', {'book_hours': every('soon')}),
    ('closing before opening', {'book_hours': every('17:00-9:00')}),
    ('closing as it opens', {'book_hours': every('9:00-9:00')}),
    ('hour 25', {'book_hours': every('9:00-25:00')}),
    ('minute 75', {'book_hours': every('9:75-17:00')}),
    ('13pm', {'book_hours': every('9am-13pm')}),
    ('hours that overlap', {'book_hours': every('9:00-13:00, 12:00-17:00')}),
    ('five lots of hours', {'book_hours': every('1-2,3-4,5-6,7-8,9-10')}),
    ('hours that are a list', {'book_hours': every(['9:00-17:00'])}),
    ('a booking of no length', {'book_length': '0'}),
    ('a booking of half a minute', {'book_length': '30.5'}),
    ('a buffer below nothing', {'book_buffer': '-5'}),
    ('no places', {'book_places': '0'}),
    ('a year ahead', {'book_ahead': '365'}),
    ('a day that is not one', {'book_closed': [{'from': '2027-02-30', 'to': ''}]}),
    ('a holiday that ends first', {'book_closed': [{'from': D(9), 'to': D(8)}]}),
    ('a holiday with no start', {'book_closed': [{'from': '', 'to': D(8)}]}),
    ('a fee without saying what happens to it', {'book_fee': True}),
]:
    r = S(**k)
    check('settings refused: ' + why, r[0] == 400 or why == 'hours that are a list' and r[0] < 500, r)
check('and nothing was switched on', not me.boot()['book']['on'])
for typed, want in [
    ('9-17', [['09:00', '17:00']]),
    ('9am to 5:30pm', [['09:00', '17:30']]),
    ('13:30 – 17:00, 9.00-12.30', [['09:00', '12:30'], ['13:30', '17:00']]),
    ('12am-12pm', [['00:00', '12:00']]),
    ('', []),
]:
    got = S(book_hours={**every('9-17'), 'mon': typed})[1]['settings']['book_hours']['mon']
    check(f'hours typed as {typed!r}', got == want, got)
base = dict(
    book_on=True,
    book_hours=every('9:00-12:00'),
    book_length='30',
    book_buffer='15',
    book_places='1',
    book_notice='0',
    book_ahead='14',
    book_note='Ring the bell, please.\nFirst floor.',
)
r = S(**base)
check('bookings switched on', r[0] == 200 and me.boot()['book']['on'], r)

# --- the times on offer
check('times leave room to clear up', on(D(1)) == ['09:00', '09:45', '10:30', '11:15'], on(D(1)))
check('the last day is the one in Settings', D(14) in offered() and D(15) not in offered(), list(offered()))
S(book_hours=every('9:00-10:30, 13:00-13:30, 15:00-15:20'))
check('a lunch break, and a gap too short to use', on(D(1)) == ['09:00', '09:45', '13:00'], on(D(1)))
S(book_hours=every('9:00-12:00'), book_closed=[{'from': D(2), 'to': D(3)}, {'from': D(5), 'to': ''}, {'from': '', 'to': ''}])
t = offered()
check('closed on holidays', D(1) in t and D(2) not in t and D(3) not in t and D(4) in t and D(5) not in t, list(t))
S(book_closed=[])
S(book_hours=every('0:00-23:59'), book_notice='30')
first = min(x for d in offered().values() for x in d)
check('notice is kept', time.time() + 30 * 3600 < first < time.time() + 31 * 3600, first - time.time())
S(book_notice='0')
first = min(x for d in offered().values() for x in d)
check('nothing in the past', time.time() < first < time.time() + 2 * 3600)
S(book_hours=every('9:00-12:00'))

# --- clocks that change: a shop open 00:30 to 03:30 on the two Sundays that London's clocks change
out = json.loads(
    php(
        "ort_files()->change('settings.json', function (&$s) { $s['book_hours']['sun'] = [['00:30', '03:30']]; $s['book_ahead'] = 90; });"
        "setting(null, true); $m = new ReflectionMethod('Bookings', 'offered');"
        "foreach (['2027-03-28', '2027-10-31'] as $d) $o[$d] = $m->invoke(null, [], $d, '', false);"
        "$o['gap'] = Bookings::at('2027-03-28', '01:30'); $o['ok'] = Bookings::at('2027-03-28', '02:30'); $o['none'] = Bookings::at('2027-02-30', '10:00'); echo json_encode($o);"
    )
)
spring, autumn = out['2027-03-28'], out['2027-10-31']
check('clocks go forward: an hour fewer', len(spring) == 3 and [b - a for a, b in zip(spring, spring[1:])] == [2700] * 2, out)
check(
    'clocks go back: an hour more',
    len(autumn) == 5 and len(set(autumn)) == 5 and set(b - a for a, b in zip(autumn, autumn[1:])) == {2700},
    out,
)
check('a time the clocks skip is not a time', out['gap'] is None and out['ok'] and out['none'] is None, out)
S(**base)

# --- a customer books
before = len(mails())
c, v = customer(T)
check('a customer can book', v['book']['can'] and v['book']['booking'] is None and v['book']['fee'] is None, v['book'])
TEN = at(D(1), '10:30')
r = c.ask('book', {'start': TEN})
k = r[1]['view']['book']['booking']
check('booked', r[0] == 200 and k['state'] == 'booked' and k['start'] == TEN and k['end'] == TEN + 1800 and r[1]['pay'] == '', r)
check('the time has gone', on(D(1)) == ['09:00', '09:45', '11:15'], on(D(1)))
m = mails()[before:]
mine = [x for x in m if x['to'] == 'sam@example.com']
words = f"{['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'][(today + timedelta(1)).weekday()]} {(today + timedelta(1)).day} "
check(
    'the customer is told, once',
    len(mine) == 1 and words in mine[0]['text'] and '10:30' in mine[0]['text'] and 'Ring the bell' in mine[0]['text'],
    mine,
)
check('the shop is told', any(x['to'] == 'shop@example.com' and T in x['subject'] for x in m), [x['subject'] for x in m])
ics = [p for p in mine[0]['head'].walk() if p.get_content_type() == 'text/calendar']
body = ics[0].get_payload(decode=True).decode() if ics else ''
utc = lambda ts: datetime.fromtimestamp(ts, ZoneInfo('UTC')).strftime('%Y%m%dT%H%M%SZ')
check('with a calendar file', f'DTSTART:{utc(TEN)}\r\n' in body and f'DTEND:{utc(TEN + 1800)}\r\n' in body and T in body, body)
check(
    'made as calendar apps expect',
    all(len(l.encode()) <= 75 for l in body.split('\r\n'))
    and 'Ring the bell\\, please.\\nFirst floor.' in body.replace('\r\n ', ''),
    body,
)
r = c.go('index.php?api=ics')
check(
    'the same file from the page',
    r[0] == 200
    and r[1]['raw'].replace('\r\n', '\n') == body.replace('\r\n', '\n')
    and 'attachment' in r[2]['Content-Disposition'],
    r[1],
)
check('but not for a stranger', Browser('/', ip()).go('index.php?api=ics')[0] == 404)
check('staff see it on the board', [x['book']['start'] for x in me.ask('list')[1]['tickets'] if x['id'] == T] == [TEN])
check('and that the customer did something', [x['waiting'] for x in me.ask('list')[1]['tickets'] if x['id'] == T] == [True])
for why, s in [
    ('a time that is taken by nobody but is not offered', TEN + 60),
    ('a time outside opening hours', at(D(1), '20:00')),
    ('a time in the past', int(time.time()) - 86400),
    ('a day too far ahead', at(D(15), '09:00')),
    ('the first minute of a day too far ahead', at(D(15), '00:00')),
]:
    r = c.ask('book', {'start': s})
    check('refused: ' + why, r[0] == 409 and r[1]['kind'] == 'taken' and read('bookings')['items'][T]['start'] == TEN, r)
for why, s in [('words', 'soon'), ('a list', [TEN]), ('a fraction', TEN + 0.5), ('nothing', None), ('yes', True)]:
    r = c.ask('book', {'start': s})
    check('refused: ' + why, r[0] in (400, 429), r)
T2 = new(email='kim@example.com')
c2, _ = customer(T2, 'kim@example.com')
r = c2.ask('book', {'start': TEN})
check('two people cannot have one time', r[0] == 409 and r[1]['kind'] == 'taken', r)
r = c2.ask('unbook', {})
check('nor cancel one they do not have', r[0] == 409 and T in read('bookings')['items'], r)
before = len(mails())
c, v = customer(T := new())
c.ask('book', {'start': at(D(2), '09:00')})
r = c.ask('book', {'start': at(D(2), '09:45')})
check('moving it frees the old time', r[0] == 200 and on(D(2)) == ['09:00', '10:30', '11:15'], on(D(2)))
m = [x for x in mails()[before:] if x['to'] == 'sam@example.com']
seq = [
    re.search(r'SEQUENCE:(\d+)', p.get_payload(decode=True).decode())[1]
    for x in m
    for p in x['head'].walk()
    if p.get_content_type() == 'text/calendar'
]
check(
    'the calendar entry is moved, not doubled',
    len(m) == 2 and 'moved' in m[1]['subject'] and seq == ['0', '1'],
    (seq, [x['subject'] for x in m]),
)
r = c.ask('unbook', {})
check('cancelling frees it', r[0] == 200 and r[1]['view']['book']['booking'] is None and '09:45' in on(D(2)), r)
check('and says so', 'cancelled' in mails()[-2]['text'] + mails()[-1]['text'])
S(book_notice='48')
c, v = customer(new())
me.ask('book_set', {'id': v['id'], 'date': D(1), 'time': '09:00'})
r1, r2 = c.ask('unbook', {}), c.ask('book', {'start': at(D(4), '09:00')})
check(
    'too late to cancel or move online',
    r1[0] == 409 and r2[0] == 409 and read('bookings')['items'][v['id']]['start'] == at(D(1), '09:00'),
    (r1, r2),
)
check('and the page knows it', c.ask('me')[1]['view']['book']['booking']['change'] is False)
me.ask('book_drop', {'id': v['id']})
S(book_notice='0')
c, v = customer(new())
codes = [c.ask('book', {'start': at(D(6), ['09:00', '09:45'][i % 2])})[0] for i in range(14)]
check('a limit on changes of mind', codes[:12] == [200] * 12 and codes[12:] == [429] * 2, codes)
S(book_on=False)
r = c.ask('me')[1]['view']['book']
check('switched off, a booking already made is still shown', r['booking'] and not r['booking']['change'] and not r['can'], r)
check(
    'and staff can still cancel it', me.ask('book_drop', {'id': v['id']})[0] == 200 and v['id'] not in read('bookings')['items']
)
S(book_on=True)

# --- a race for one time
ids = [new(email=f'p{i}@example.com') for i in range(12)]
people = [customer(t, f'p{i}@example.com')[0] for i, t in enumerate(ids)]
NINE = at(D(7), '09:00')
with ThreadPoolExecutor(12) as x:
    r = list(x.map(lambda p: p.ask('book', {'start': NINE}), people))
won = [x for x in r if x[0] == 200]
check(
    '12 people press at once: one gets it',
    len(won) == 1 and sum(b['start'] == NINE for b in read('bookings')['items'].values()) == 1,
    [x[0] for x in r],
)
S(book_places='3')
TWO = at(D(8), '09:00')
with ThreadPoolExecutor(12) as x:
    r = list(x.map(lambda p: p.ask('book', {'start': TWO}), people))
check('with three places, three do', sum(x[0] == 200 for x in r) == 3 and '09:00' not in on(D(8)), [x[0] for x in r])
S(book_places='1')

# --- no two bookings ever overlap by more than the places, whatever staff and customers do
random.seed(4)
S(book_hours=every('9:00-17:00'), book_places='2', book_length='45', book_buffer='20')
for i in range(60):
    t = random.choice(ids)
    if random.random() < 0.5:
        day = offered().get(D(9)) or [0]
        php_start = random.choice(day)
        me.ask('book_set', {'id': t, 'start': php_start})
    else:
        me.ask(
            'book_set',
            {
                'id': t,
                'date': D(9),
                'time': f'{random.randint(8, 17):02d}:{random.choice([0, 5, 17, 40]):02d}',
                'length': random.choice([10, 45, 90]),
            },
        )
items = [(x['start'], x['end'] + x['buffer']) for x in read('bookings')['items'].values()]
most = max(sum(a <= s < z for a, z in items) for s, _ in items)
free = offered().get(D(9), [])
clash = [
    clock(s)
    for s in free
    if max(sum(a <= p < z for a, z in items) for p in [s] + [a for a, _ in items if s <= a < s + 65 * 60]) >= 2
]
check('never more than two at once, buffers included', most <= 2, most)
check('and nothing is offered where there is no room', not clash, clash)
for t in ids:
    me.ask('book_drop', {'id': t})
S(**base)

# --- staff
T = new()
r = me.ask('book_set', {'id': T, 'date': D(3), 'time': '19:10', 'length': 90, 'email': True})
k = r[1]['booking']
check(
    'staff can book any time',
    r[0] == 200 and k['start'] == at(D(3), '19:10') and k['end'] - k['start'] == 5400 and r[1]['emailed'],
    r,
)
U = new()
r = me.ask('book_set', {'id': U, 'date': D(3), 'time': '20:50'})
check('told when it overlaps, with the clearing up', r[0] == 409 and r[1]['kind'] == 'clash' and show(U)['booking'] is None, r)
r = me.ask('book_set', {'id': U, 'date': D(3), 'time': '20:50', 'force': True})
check('and can do it anyway', r[0] == 200 and show(U)['booking'], r)
n = len(mails())
me.ask('book_drop', {'id': U})
check('no email unless they want one', len(mails()) == n and show(U)['booking'] is None)
for why, k in [
    ('yesterday', {'date': D(-1), 'time': '10:00'}),
    ('no day', {'time': '10:00'}),
    ('a day that is not one', {'date': '2027-02-30', 'time': '10:00'}),
    ('a time that is not one', {'date': D(1), 'time': '25:00'}),
    ('ten years on', {'date': '2037-01-05', 'time': '10:00'}),
    ('no minutes', {'date': D(1), 'time': '18:00', 'length': 0}),
    ('two days long', {'date': D(1), 'time': '18:00', 'length': 2880}),
    ('a length in words', {'date': D(1), 'time': '18:00', 'length': '30'}),
]:
    r = me.ask('book_set', {'id': U, **k})
    check('staff refused: ' + why, r[0] == 400 and show(U)['booking'] is None, r)
check(
    'no booking for a ticket that is not there', me.ask('book_set', {'id': 'FIX-AAAAAA', 'date': D(1), 'time': '18:00'})[0] == 404
)
r = me.ask('book_block', {'date': D(4), 'time': '09:00', 'length': 100, 'label': '<b>Lunch</b>', 'all': True})
check('time blocked out', r[0] == 200 and on(D(4)) == ['11:15'], on(D(4)))
S(book_places='5')
check('a block for the whole shop holds with more places', on(D(4)) == ['11:15'], on(D(4)))
me.ask('book_block', {'date': D(4), 'time': '11:00', 'length': 60, 'all': False})
check('a block of one place leaves the others', on(D(4)) == ['11:15'], on(D(4)))
S(book_places='1')
check('until there is only one', on(D(4)) == [], on(D(4)))
w = me.ask('book_week', query='&from=' + D(3))[1]
it = [x for x in w['days'][D(4)]['items']]
check(
    'the calendar shows a week',
    len(w['days']) == 7
    and [x['id'] for x in w['days'][D(3)]['items']] == [T]
    and len(it) == 2
    and it[0]['label'] == '<b>Lunch</b>',
    w,
)
for x in it:
    me.ask('book_unblock', {'block': x['id']})
check('unblocked', len(on(D(4))) == 4)
me.ask('book_unblock', {'block': T})
check('unblocking cannot remove a customer', show(T)['booking'])
w = me.ask('book_week')[1]
check(
    'it starts on Monday',
    list(w['days'])[0] == str(today - timedelta(days=today.weekday())) and w['today'] == str(today),
    list(w['days']),
)
for q in ['x', '2027-13-01', "2027-01-01' OR 1", '', '[]']:
    check(f'an odd week {q!r}', me.ask('book_week', query='&from=' + urllib.request.quote(q))[0] == 200)
n = len(mails())
me.ask('move', {'id': T, 'stage': 'cancelled'})
check(
    'cancelling the repair frees its time',
    show(T)['booking'] is None and any('Cancelled the booking' in x['text'] for x in get(T)['history']),
)
c, v = customer(T)
check('and it cannot be booked again', not v['book']['can'] and c.ask('book', {'start': at(D(3), '09:00')})[0] == 409)
T = new()
me.ask('book_set', {'id': T, 'date': D(3), 'time': '09:00'})
me.ask('archive', {'id': T, 'on': True})
check(
    'so does archiving it', show(T)['booking'] is None and me.ask('book_set', {'id': T, 'date': D(3), 'time': '09:00'})[0] == 409
)

# --- who may do what
me.ask('user_add', {'name': 'sam', 'pass': 'ten letters or more', 'role': 'staff', 'now': NOW})
staff = Browser('/staff/')
staff.login('sam', 'ten letters or more')
T = new()
check('staff can book', staff.ask('book_set', {'id': T, 'date': D(3), 'time': '09:00'})[0] == 200)
check('but not change the settings', staff.ask('settings_save', {'book_on': False})[0] == 403 and me.boot()['book']['on'])
out = Browser('/staff/')
for a in ['book_show&id=' + T, 'book_week']:
    check('not without logging in: ' + a, out.ask(a)[0] == 401)
for a in ['book_set', 'book_drop', 'book_keep', 'book_block', 'book_unblock', 'book_tidy']:
    check('not without logging in: ' + a, out.ask(a, {'id': T})[0] == 401)
code = staff.code
staff.code = 'wrong'
check('nor from another website', staff.ask('book_drop', {'id': T})[0] in (401, 403) and show(T)['booking'])
staff.code = code
c, _ = customer(T)
good = c.code
c.code = 'x' * 64
check('a customer page needs its own code', c.ask('unbook', {})[0] in (401, 403) and show(T)['booking'])
c.code = good
me.ask('book_drop', {'id': T})

# --- the request form
r = form(start=at(D(3), '10:30'))
i = r[1]['id']
check('booked from the form', r[0] == 200 and r[1]['booking']['start'] == at(D(3), '10:30') and r[1]['pay'] == '', r)
m = [x for x in mails() if x['to'] == JO and i in x['text']]
check(
    'in the same email as the number',
    len(m) == 1 and '10:30' in m[0]['text'] and any(p.get_content_type() == 'text/calendar' for p in m[0]['head'].walk()),
    m,
)
check(
    'the shop sees the time',
    any('10:30' in x['text'] for x in mails() if x['to'] == 'shop@example.com' and i in x['subject'] + x['text']),
)
r = form(start=at(D(3), '10:30'))
check(
    'just taken: the request is kept, and says why',
    r[0] == 200 and r[1]['booking'] is None and 'taken' in r[1]['why'] and get(r[1]['id'])['fault'] == 'Broken',
    r,
)
S(book_must=True)
n = len(me.ask('list')[1]['tickets'])
r = form()
check('a time is needed when the shop says so', r[0] == 400 and len(me.ask('list')[1]['tickets']) == n, r)
S(book_hours={**every(''), 'mon': '9:00-9:30'}, book_closed=[{'from': D(0), 'to': D(40)}])
r = form()
check('but not when there are none', r[0] == 200 and r[1]['booking'] is None, r)
S(**base, book_must=False, book_closed=[])
for bad in ['soon', [1], {'a': 1}, True, 1.5]:
    r = form(start=bad)
    check(f'a start of {bad!r} is no start', r[0] == 200 and r[1]['booking'] is None, r)

# --- a fee up front
terms = 'We give it back if you cancel a day before.'
S(fee_label='Bench fee', fee_amount='24', fee_note='', book_fee=True, book_terms=terms)
check('no fee without Stripe', Browser('/request/', ip()).boot()['fee'] is None)
me.ask('pay_key', {'which': 'test', 'key': fake_key('rk', 'test', 'goodgoodgoodgood'), 'now': NOW})
check('nor in test mode', Browser('/request/', ip()).boot()['fee'] is None)
me.ask('pay_key', {'which': 'live', 'key': fake_key('rk', 'live', 'goodgoodgoodgood'), 'now': NOW})
r = me.ask('pay_mode', {'mode': 'live'})
f = Browser('/request/', ip()).boot()['fee']
check(
    'the fee is shown, with what happens to it',
    f and f['total'] == 2400 and f['shown'] == '£24' and f['terms'] == terms and f['label'] == 'Bench fee',
    (r, f),
)
SLOT = at(D(5), '09:45')
r = form(start=SLOT, fee=100)
check('a different fee is not taken', r[0] == 200 and r[1]['booking'] is None and '£24' in r[1]['why'] and '09:45' in on(D(5)), r)
r = form(start=SLOT, fee=2400)
i, k = r[1]['id'], r[1]['booking']
check(
    'held for half an hour',
    k and abs(k['until'] - time.time() - 1800) < 5 and r[1]['pay'].startswith(f'../pay/?r={i}.') and r[1]['amount'] == '£24',
    r,
)
check('nobody else can have it', '09:45' not in on(D(5)))
m = [x for x in mails() if x['to'] == JO and i in x['text']]
check(
    'the email has the link, the time limit and the terms',
    len(m) == 1
    and '/pay/?r=' + i in m[0]['text']
    and clock(k['until']) in m[0]['text']
    and terms in m[0]['text']
    and 'booked in' not in m[0]['text'],
    m,
)
check('and no calendar file yet', not any(p.get_content_type() == 'text/calendar' for p in m[0]['head'].walk()))
inv = list(read('payments/' + i)['items'].values())[0]
si = fakes()['invoices'][inv['invoice']]
check(
    'Stripe has the right amount and says when to pay by',
    si['total'] == 2400 and clock(k['until']) in si['q']['description'] and si['status'] == 'open',
    si,
)
r = http(BASE + '/pay/?r=' + i + '.' + inv['token'])
check('the link goes to Stripe', r[0] == 303 and r[2]['Location'].startswith('https://invoice.stripe.com/'), r[0])
c, v = customer(i, JO)
b = v['book']['booking']
check(
    'the page says it is held',
    b['state'] == 'held' and b['amount'] == '£24' and b['pay'].startswith('pay/?r=') and c.go('index.php?api=ics')[0] == 404,
    b,
)
r = c.ask('book', {'start': at(D(5), '10:30'), 'fee': 2400})
k2 = r[1]['view']['book']['booking']
check(
    'moving it gives no more time to pay',
    k2['start'] == at(D(5), '10:30') and k2['until'] == k['until'] and len(read('payments/' + i)['items']) == 1,
    r,
)
n = len(mails())
pay_in_stripe(inv['invoice'])
r = notice(inv['invoice'], live=True)
k = show(i)['booking']
m = mails()[n:]
mine = [x for x in m if x['to'] == JO]
check('paid: confirmed', r[0] == 200 and k['until'] == 0 and not k['lost'], (r, k))
check(
    'the customer gets one email, with the calendar file',
    len(mine) == 1
    and 'booked in' in mine[0]['text']
    and any(p.get_content_type() == 'text/calendar' for p in mine[0]['head'].walk()),
    [x['subject'] for x in m],
)
notice(inv['invoice'], live=True)
c.ask('me')
http(BASE + '/pay/?r=' + i + '.' + inv['token'])
check('hearing it again changes nothing', len([x for x in mails()[n:] if x['to'] == JO]) == 1)
r = c.ask('book', {'start': at(D(5), '09:00')})
check(
    'moving a paid booking costs nothing',
    r[0] == 200 and r[1]['pay'] == '' and r[1]['view']['book']['booking']['state'] == 'booked',
    r,
)
c.ask('unbook', {})
v = c.ask('me')[1]['view']['book']
check(
    'cancelled, the fee still counts for a new time',
    v['booking'] is None and v['fee'] is None and c.ask('book', {'start': at(D(5), '09:00')})[1]['pay'] == '',
)
c.ask('unbook', {})

# --- not paid in time
stock_up(12)
r = form(start=SLOT, fee=2400)
i = r[1]['id']
inv = list(read('payments/' + i)['items'].values())[0]
tweak(i, until=int(time.time()) - 5)
check('the moment it runs out, others can book it', '09:45' in on(D(5)))
check('but the link works a little longer', http(BASE + '/pay/?r=' + i + '.' + inv['token'])[0] == 303)
n = len(mails())
tweak(i, until=int(time.time()) - 200)
check('the board says there is something to clear away', me.ask('list')[1]['late'] is True)
r = me.ask('book_tidy', {})
m = [x for x in mails()[n:] if x['to'] == JO]
check(
    'cleared away',
    r[1]['freed'] == 1 and show(i)['booking'] is None and fakes()['invoices'][inv['invoice']]['status'] == 'void',
    r,
)
check(
    'the customer is told, once, and that nothing was charged',
    len(m) == 1
    and 'not been charged' in m[0]['text']
    and me.ask('book_tidy', {})[1]['freed'] == 0
    and len([x for x in mails()[n:] if x['to'] == JO]) == 1,
    m,
)
r = http(BASE + '/pay/?r=' + i + '.' + inv['token'])
check('the old link says so', r[0] == 410 and 'no longer holding' in r[1]['raw'], r[1]['raw'][-900:])
c, v = customer(i, JO)
r = c.ask('book', {'start': SLOT, 'fee': 2400})
check(
    'they can try again', r[0] == 200 and r[1]['view']['book']['booking']['state'] == 'held' and '/pay/?r=' + i in r[1]['pay'], r
)
inv = [x for x in read('payments/' + i)['items'].values() if x['state'] == 'open'][0]

# --- paid late
tweak(i, until=int(time.time()) - 30)
pay_in_stripe(inv['invoice'])
notice(inv['invoice'], live=True)
check('paid late, but the time is still free: theirs', show(i)['booking']['until'] == 0 and not show(i)['booking']['lost'])
c.ask('unbook', {})
r = form(start=SLOT, fee=2400)
i = r[1]['id']
inv = list(read('payments/' + i)['items'].values())[0]
tweak(i, until=int(time.time()) - 30)
U = new()
check('somebody else books it', me.ask('book_set', {'id': U, 'start': SLOT})[0] == 200)
n = len(mails())
pay_in_stripe(inv['invoice'])
notice(inv['invoice'], live=True)
k = show(i)['booking']
m = mails()[n:]
check('paid too late: not double booked', k['lost'] and show(U)['booking']['start'] == SLOT and not show(U)['booking']['lost'], k)
check(
    'the customer is asked to choose again',
    any(x['to'] == JO and 'nothing more to pay' in x['text'] for x in m),
    [x['subject'] for x in m],
)
check('and the shop is told', any(x['to'] == 'shop@example.com' and 'new time' in x['subject'] for x in m))
check('the board shows it', [x['book']['lost'] for x in me.ask('list')[1]['tickets'] if x['id'] == i] == [True])
c, v = customer(i, JO)
check(
    'their page says so, and asks for no more money',
    v['book']['booking']['state'] == 'lost' and v['book']['fee'] is None,
    v['book'],
)
r = c.ask('book', {'start': at(D(5), '11:15')})
check('a new time, free of charge', r[0] == 200 and r[1]['pay'] == '' and r[1]['view']['book']['booking']['state'] == 'booked', r)
me.ask('book_drop', {'id': U})

# --- paid in the last second, as it is being cleared away
r = form(start=SLOT, fee=2400)
i = r[1]['id']
inv = list(read('payments/' + i)['items'].values())[0]
tweak(i, until=int(time.time()) - 200)
pay_in_stripe(inv['invoice'])  # and the notice has not come yet
r = me.ask('book_tidy', {})
check(
    'a payment in the last second is not thrown away',
    r[1]['freed'] == 0 and show(i)['booking']['until'] == 0 and not show(i)['booking']['lost'],
    show(i)['booking'],
)
me.ask('book_drop', {'id': i})

# --- without a notice from Stripe at all
r = form(start=SLOT, fee=2400)
i = r[1]['id']
inv = list(read('payments/' + i)['items'].values())[0]
c, v = customer(i, JO)
pay_in_stripe(inv['invoice'])
php(f"ort_files()->change('payments/{i}.json', function (&$r) {{ foreach ($r['items'] as &$x) $x['checked'] = time() - 60; }});")
check('the customer page finds out by itself', c.ask('me')[1]['view']['book']['booking']['state'] == 'booked')
me.ask('book_drop', {'id': i})

# --- Stripe not answering
fakes(fail=[['POST', '/v1/invoices$', '500']] * 3)
r = form(start=SLOT, fee=2400)
i = r[1]['id']
check('Stripe down: still held, with a link', r[0] == 200 and r[1]['booking'] and r[1]['pay'], r)
fakes(fail=[])
r = http(BASE + '/pay/' + r[1]['pay'][7:])
check('and the link works once it is back', r[0] == 303, r[0])
inv = list(read('payments/' + i)['items'].values())[0]
tweak(i, until=int(time.time()) - 200)
fakes(fail=[['GET', '/v1/invoices', '500']] * 3)
r = me.ask('book_tidy', {})
check(
    'Stripe down while clearing away: try later', r[1]['freed'] == 0 and i in read('bookings')['items'] and '09:45' in on(D(5)), r
)
fakes(fail=[])
check('not again straight away', me.ask('book_tidy', {})[1]['freed'] == 0)
tweak(i, tried=0)
check('then it is done', me.ask('book_tidy', {})[1]['freed'] == 1)

# --- staff and held times
r = form(start=SLOT, fee=2400)
i = r[1]['id']
inv = list(read('payments/' + i)['items'].values())[0]
r = me.ask('book_keep', {'id': i})
check(
    'staff can keep it without the fee',
    show(i)['booking']['until'] == 0 and fakes()['invoices'][inv['invoice']]['status'] == 'void',
    r,
)
me.ask('book_drop', {'id': i})
r = form(start=SLOT, fee=2400)
i = r[1]['id']
inv = list(read('payments/' + i)['items'].values())[0]
me.ask('move', {'id': i, 'stage': 'cancelled'})
check(
    'cancelling the repair closes the link',
    i not in read('bookings')['items'] and fakes()['invoices'][inv['invoice']]['status'] == 'void',
)
T = new()
me.ask('pay_ask', {'id': T, 'kind': 'fee', 'pid': pid(), 'total': 2400})
inv = list(read('payments/' + T)['items'].values())[0]
c, v = customer(T)
r = c.ask('book', {'start': SLOT, 'fee': 2400})
check(
    'a fee you had asked for already is used',
    r[0] == 200 and len(read('payments/' + T)['items']) == 1 and r[1]['view']['book']['booking']['state'] == 'held',
    r,
)
tweak(T, until=int(time.time()) - 200)
r = me.ask('book_tidy', {})
check('and stays open when the time runs out', r[1]['freed'] == 1 and fakes()['invoices'][inv['invoice']]['status'] == 'open', r)
pay_in_stripe(inv['invoice'])
notice(inv['invoice'], live=True)
check('paid later, it counts', c.ask('me')[1]['view']['book']['fee'] is None)

me.ask('book_drop', {'id': T})
T = new()
me.ask('pay_ask', {'id': T, 'kind': 'fee', 'pid': pid(), 'total': 2400})
inv = list(read('payments/' + T)['items'].values())[0]
customer(T)[0].ask('book', {'start': SLOT, 'fee': 2400})
pay_in_stripe(inv['invoice'])  # and no notice comes
tweak(T, until=int(time.time()) - 200)
r = me.ask('book_tidy', {})
check('one you had asked for is looked up before the time is let go', r[1]['freed'] == 0 and show(T)['booking']['until'] == 0, r)
me.ask('book_drop', {'id': T})
T = new()
me.ask('book_set', {'id': T, 'start': SLOT})
c, v = customer(T)
r = c.ask('book', {'start': at(D(5), '10:30'), 'fee': 2400})
check(
    'a time staff gave is moved without paying',
    v['book']['fee'] is None and r[0] == 200 and r[1]['pay'] == '' and r[1]['view']['book']['booking']['state'] == 'booked',
    (v['book'], r),
)
me.ask('book_drop', {'id': T})
r = form(start=SLOT, fee=2400)
i = r[1]['id']
inv = list(read('payments/' + i)['items'].values())[0]
S(book_fee=False)
c, v = customer(i, JO)
r = c.ask('book', {'start': at(D(5), '10:30')})
check(
    'the fee is dropped while they were paying: moved, and the link closed',
    r[1]['view']['book']['booking']['state'] == 'booked' and fakes()['invoices'][inv['invoice']]['status'] == 'void',
    r,
)
c.ask('unbook', {})
S(book_fee=True)

# --- eight people paying for one time
stock_up(14)
SLOT = at(D(6), '09:00')
with ThreadPoolExecutor(8) as x:
    r = list(x.map(lambda _: form(start=SLOT, fee=2400), range(8)))
got = [x[1] for x in r if x[1].get('booking')]
check(
    '8 forms at once for one time: one held, eight requests kept',
    len(got) == 1 and all(x[0] == 200 for x in r),
    [(x[0], bool(x[1].get('booking'))) for x in r],
)
check(
    'and one payment asked for',
    sum(os.path.exists(f"{DATA}/payments/{x[1]['id']}.json") and len(read('payments/' + x[1]['id'])['items']) > 0 for x in r)
    == 1,
)

# --- a calendar that is nearly full
php(
    "ort_files()->change('bookings.json', function (&$d) { for ($i = 0; $i < 4500; $i++) { $s = strtotime('tomorrow 09:00') + $i * 1700;"
    "$d['items']['block-' . $i] = ['start' => $s, 'end' => $s + 600, 'buffer' => 0, 'label' => '', 'all' => false, 'until' => 0, 'pid' => '', 'lost' => false, 'seq' => 0, 'made' => 0, 'by' => 'x', 'tried' => 0]; } });"
)
S(book_length='15', book_buffer='0', book_ahead='90', book_hours=every('0:00-23:59'), book_notice='0', book_fee=False)
t0 = time.time()
n = sum(len(x) for x in offered().values())
took = time.time() - t0
check(f'4,500 bookings and 90 days: {n} times found in {took:.2f}s', took < 2 and n > 100, took)
php(
    "ort_files()->change('bookings.json', function (&$d) { $d['items'] = array_filter($d['items'], fn($k) => !str_starts_with($k, 'block-'), ARRAY_FILTER_USE_KEY); });"
)
S(**base)

# --- what is kept
T = new()
me.ask('book_set', {'id': T, 'date': D(2), 'time': '09:00'})
tweak(T, start=int(time.time()) - 500 * 86400, end=int(time.time()) - 500 * 86400 + 60)
me.ask('book_set', {'id': U, 'date': D(2), 'time': '09:00'})
check('old bookings are forgotten', T not in read('bookings')['items'])
me.ask('archive', {'id': U, 'on': True})
me.ask('book_drop', {'id': U})
check('nothing personal in the bookings file', not re.search('@|example', json.dumps(read('bookings'))))
code, j, _ = http(BASE + '/lib/book.php')
check('the code is not a page', code in (403, 404), code)
log = open(f'{DIR}/php.log').read() if os.path.exists(f'{DIR}/php.log') else ''
bad = [l for l in log.split('\n') if 'PHP ' in l]
check('no PHP errors', not bad, bad[:3])
print('\nfailed:', client.failed)
raise SystemExit(client.failed > 0)
