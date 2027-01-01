"""Tax, the app's own invoices and the spreadsheet of them, on a clean install: the sums, the rules and attempts to get around them."""

import csv, io, random, re, shutil, subprocess, zlib
from concurrent.futures import ThreadPoolExecutor
from client import *
import client

NOW = 'correct horse'
setup = {'code': 'open-sesame-123', 'shop': 'Example Repairs', 'email': 'shop@example.com', 'currency': 'gbp', 'name': 'alex'}
Browser('/setup/').ask('go', {**setup, 'pass': NOW, 'data': DATA, 'url': BASE, 'timezone': 'Europe/London'})
time.sleep(2.2)
me = Browser('/staff/')
me.login('alex', NOW)
S = lambda **k: me.ask('settings_save', {'now': NOW, **k})
S(mail_how='smtp', mail_host='localhost', mail_port=8097, mail_user='user', mail_pass='pass')
new = lambda **k: me.ask('create', {'name': 'Sam', 'email': 'sam@example.com', 'type': 'Phone', 'model': 'X', **k})[1]['ticket'][
    'id'
]
get = lambda i: me.ask('get', query='&id=' + i)[1]['ticket']
line = lambda d='Repair', p=10000, q=1, t=True: {'d': d, 'p': p, 'q': q, 't': t}
REPAIRS = os.path.realpath('../repairs')
inside = ['docker', 'exec', '-u', 'www-data', 'ort-test'] if os.environ.get('ORT_PHP') else []


def php(code):
    """Run some PHP against this install, as the web server's own user."""
    start = f"require '{REPAIRS}/lib/boot.php'; require ORT_ROOT . '/lib/pay.php'; require ORT_ROOT . '/lib/invoices.php';"
    return subprocess.run([*inside, 'php', '-r', start + code], capture_output=True, text=True)


def customer(t, email='sam@example.com', ip='203.0.113.50'):
    c = Browser('/', ip)
    r = c.ask('open', {'number': t, 'email': email}, code='1')
    c.code = r[1].get('code', '')
    return c, r[1].get('view')


# --- off until switched on
b = me.boot()
check('tax and invoices start off', not b['tax']['on'] and not b['invoices'] and not b['books'], b)
T = new(quote='100')
r = me.ask('inv_make', {'id': T, 'pid': pid(), 'name': 'Sam', 'lines': [line()], 'total': 10000})
check('no invoice while they are off', r[0] == 409 and me.ask('inv_show', {'id': T})[1]['items'] == [], r)
check('a price without tax is only a price', get(T)['price'] is None and get(T)['quote'] == 10000)
for why, k in [
    ('tax without a rate', {'tax_on': True}),
    ('a tax with no name', {'tax_rates': [{'name': '', 'rate': '20'}]}),
    ('a tax with no rate', {'tax_rates': [{'name': 'VAT', 'rate': ''}]}),
    ('a rate below nothing', {'tax_rates': [{'name': 'VAT', 'rate': '-5'}]}),
    ('a rate over 100', {'tax_rates': [{'name': 'VAT', 'rate': '100.001'}]}),
    ('a rate that is not one', {'tax_rates': [{'name': 'VAT', 'rate': 'lots'}]}),
    ('a rate that is a list', {'tax_rates': [{'name': 'VAT', 'rate': [20]}]}),
    ('six taxes', {'tax_rates': [{'name': f'T{i}', 'rate': '1'} for i in range(6)]}),
    ('a way of pricing that is not there', {'tax_mode': 'x'}),
    ('invoices without an address', {'invoice_on': True}),
    ('a number that starts oddly', {'invoice_prefix': 'A"\r\nB'}),
]:
    r = S(**k)
    check('settings refused: ' + why, r[0] == 400 and not me.boot()['tax']['on'] and not me.boot()['invoices'], r)
r = S(
    tax_rates=[{'name': 'VAT', 'rate': '20%'}, {'name': '', 'rate': ''}],
    tax_on=True,
    tax_mode='in',
    tax_id='VAT number GB123456789',
)
check(
    'a rate is read as typed, and empty rows are left out', r[1]['settings']['tax_rates'] == [{'name': 'VAT', 'rate': 20000}], r
)
for typed, rate in [('8.875', 8875), ('5,5', 5500), (' 19 % ', 19000), ('0', 0), ('100', 100000), ('0.001', 1)]:
    got = S(tax_rates=[{'name': 'T', 'rate': typed}])[1]['settings']['tax_rates'][0]['rate']
    check(f'rate {typed!r}', got == rate, got)

# --- the sums
VAT = [{'name': 'VAT', 'rate': '20'}]


def quote(q, taxed=''):
    p = get(new(quote=q, taxed=taxed))['price']
    return (p['net'], [x['amount'] for x in p['taxes']], p['total'])


S(tax_rates=VAT, tax_mode='in')
check('£120 with VAT in it is £100 and £20', quote('120') == (10000, [2000], 12000))
check('a half penny rounds up: £99.99 has £16.67 in it', quote('99.99') == (8332, [1667], 9999), quote('99.99'))
check('only some of it taxed', quote('120', '60') == (11000, [1000], 12000), quote('120', '60'))
check('none of it taxed', quote('120', '0') == (12000, [], 12000), quote('120', '0'))
S(tax_mode='on')
check('£100 with VAT on top is £120', quote('100') == (10000, [2000], 12000))
check('only some of it taxed, on top', quote('100', '40') == (10000, [800], 10800))
S(tax_rates=[{'name': 'GST', 'rate': '5'}, {'name': 'QST', 'rate': '9.975'}])
check('two taxes, each on the whole amount', quote('100') == (10000, [500, 998], 11498), quote('100'))
S(tax_mode='in')
check('two taxes already in the price', quote('114.98') == (10000, [500, 998], 11498), quote('114.98'))
r = me.ask('create', {'name': 'x', 'quote': '50', 'taxed': '60'})
check('cannot tax more than the price', r[0] == 400, r)
if shutil.which('node'):
    random.seed(4)
    cases = []
    for _ in range(4000):
        rates = [
            {'name': f'T{i}', 'rate': random.choice([20000, 5000, 9975, 8875, 0, random.randrange(100001)])}
            for i in range(random.randint(1, 5))
        ]
        ls = [
            {
                'p': random.choice([-1, 1, 1, 1]) * random.randrange(1, random.choice([100, 20000, 10000000])),
                'q': random.randint(1, 9),
                't': random.random() < 0.8,
            }
            for _ in range(random.randint(1, 6))
        ]
        cases.append({'mode': random.choice(['in', 'on']), 'rates': rates, 'lines': ls})
    f = DATA + '/../sums.json'
    json.dump(cases, open(f, 'w'))
    r = php(
        f"""$o = []; foreach (json_decode(file_get_contents('{f}'), true) as $c) {{ ort_files()->change('settings.json', function (&$s) use ($c) {{ $s['tax_mode'] = $c['mode']; $s['tax_rates'] = $c['rates']; $s['tax_on'] = true; }}); setting(null, true);
        $w = Tax::work($c['lines']); $o[] = [$w['net'], array_column($w['taxes'], 'amount'), $w['tax'], $w['total']]; }} echo json_encode($o);"""
    )
    js = (
        "const fs = require('fs'), src = fs.readFileSync(process.argv[1], 'utf8'); const BOOT = {tax: {on: true}}; const document = {}; "
        "eval(src.replace('\"use strict\";', '').replace('const Invoices =', 'globalThis.Invoices =')); "
        "console.log(JSON.stringify(JSON.parse(fs.readFileSync(process.argv[2])).map(c => { BOOT.tax.mode = c.mode; BOOT.tax.rates = c.rates; const w = Invoices.work(c.lines); return [w.net, w.taxes.map(t => t.amount + 0), w.tax, w.total]; })));"
    )
    n = subprocess.run(['node', '-e', js, f'{REPAIRS}/assets/invoices.js', f], capture_output=True, text=True)
    a, z = json.loads(r.stdout), json.loads(n.stdout)
    check(
        'the browser and the server agree on 4,000 made-up bills',
        a == z,
        [(c, x, y) for c, x, y in zip(cases, a, z) if x != y][:1],
    )
    check('before tax and tax always make the total', all(x[0] + x[2] == x[3] and sum(x[1]) == x[2] for x in a))
else:
    print('note  node is not installed, so the sums in the browser were not compared with the server')

# --- a price keeps the tax it was given
S(tax_rates=VAT, tax_mode='on', invoice_on=True, invoice_from='Alex Example\n12 High Street', invoice_pay='Account 00000000')
Q = new(quote='100')
n = len(mails())
me.ask('move', {'id': Q, 'stage': 'quote_sent', 'email': True})
m = mails()[-1]['text']
check('the quote email has the whole price and the tax in it', 'Your quote: £120' in m and 'Includes VAT 20%: £20' in m, m)
c, v = customer(Q)
check(
    'so does the customer\'s page', v['quote']['amount'] == 12000 and v['quote']['taxes'] == ['Includes VAT 20%: £20'], v['quote']
)
S(tax_rates=[{'name': 'VAT', 'rate': '25'}])
me.ask('save', {'id': Q, 'labour': '10', 'quote': '100', 'taxed': ''})
check('a new rate does not change a price already given', get(Q)['price']['total'] == 12000)
r = c.ask('answer', {'what': 'approved', 'amount': 10000})
check('cannot approve the price before tax', r[0] == 409, r)
r = c.ask('answer', {'what': 'approved', 'amount': 12000})
check('approves the whole price', r[0] == 200 and get(Q)['decision']['amount'] == 12000, r)
r = me.ask('save', {'id': Q, 'labour': '11', 'quote': '100', 'taxed': ''})[1]['ticket']
check('and it stays approved after another save', r['decision'] and r['price']['total'] == 12000)
r = me.ask('save', {'id': Q, 'retax': True})[1]['ticket']
check('working out the tax again changes it, and asks again', r['price']['total'] == 12500 and r['decision'] is None, r['price'])
S(tax_on=False)
check('a price set without tax is kept as it is', get(T)['price'] is None and get(Q)['price']['total'] == 12500)
r = me.ask('save', {'id': Q, 'quote': '90'})[1]['ticket']
check('a new price after tax is switched off has none', r['price'] is None and r['quote'] == 9000)
S(tax_on=True, tax_rates=VAT)
me.ask('move', {'id': T, 'stage': 'quote_sent'})
check('sending a quote works out today\'s tax', get(T)['price']['total'] == 12000)

# --- making an invoice
make = lambda t, lines, total, who=me, **k: who.ask(
    'inv_make', {'id': t, 'pid': pid(), 'name': 'Sam Taylor', 'lines': lines, 'total': total, **k}
)
A = new()
for why, k in [
    ('a total that is not what was shown', {'total': 10000}),
    ('no total', {'total': None}),
    ('nobody to send it to', {'name': ' '}),
    ('no lines', {'lines': [], 'total': 0}),
    ('a line with no amount', {'lines': [line(p=0)], 'total': 0}),
    ('an amount with decimals', {'lines': [line(p=99.5)], 'total': 119}),
    ('none of something', {'lines': [line(q=0)], 'total': 0}),
    ('half of something', {'lines': [line(q=1.5)], 'total': 18000}),
    ('a total below nothing', {'lines': [line(p=-100)], 'total': -120}),
    ('far too much', {'lines': [line(p=9999999, q=999)], 'total': 11987998801}),
    ('41 lines', {'lines': [line(p=100)] * 41, 'total': 4920}),
    ('lines that are not a list', {'lines': 'x', 'total': 0}),
    ('no number for the request', {'pid': 'x'}),
    ('letters the PDF cannot show', {'name': '王小明'}),
]:
    r = me.ask('inv_make', {'id': A, 'pid': pid(), 'name': 'Sam', 'lines': [line()], 'total': 12000, **k})
    check('invoice refused: ' + why, r[0] in (400, 409) and me.ask('inv_show', {'id': A})[1]['items'] == [], r)
check('and no number was used', me.ask('settings', {})[1]['next'] == 1)
n = len(mails())
ls = [line('Screen', 4000, 2), line('Labour', 3000), line('Post', 500, 1, False)]
one = pid()
r = me.ask(
    'inv_make', {'id': A, 'pid': one, 'name': 'Sam Taylor', 'address': '1 Road\nTown', 'lines': ls, 'total': 13700, 'email': True}
)
i = r[1]['items'][0]
check(
    'an invoice, with its number and its sums',
    (i['number'], i['net'], i['tax'], i['total'], i['state']) == ('INV-0001', 11500, 2200, 13700, 'open') and r[1]['emailed'],
    r,
)
r = me.ask('inv_make', {'id': A, 'pid': one, 'name': 'Sam Taylor', 'lines': ls, 'total': 13700, 'email': True})
check('pressing twice makes one, and sends one email', len(r[1]['items']) == 1 and len(mails()) == n + 1, r)
check('a second invoice is refused', make(A, [line()], 12000)[0] == 409)
check('it is in the history once', [x['text'] for x in get(A)['history']].count('Invoice INV-0001 made for £137') == 1)
raw = email.message_from_string(fakes()['mail'][-1]['raw'], policy=email.policy.default)
parts = list(raw.iter_attachments())
check(
    'the email has the words and the PDF',
    'Please pay by' in raw.get_body().get_content()
    and 'Account 00000000' in raw.get_body().get_content()
    and [(p.get_filename(), p.get_content_type()) for p in parts] == [('INV-0001.pdf', 'application/pdf')]
    and parts[0].get_content()[:5] == b'%PDF-',
)


# --- what is in the PDF
def words(pdf):
    """The text of one of our PDFs, by the tables in it that say what each drawing stands for."""
    objects = {int(n): b for n, b in re.findall(rb'(?s)\n(\d+) 0 obj\n(.*?)\nendobj', pdf)}
    stream = lambda n: zlib.decompress(re.search(rb'(?s)stream\n(.*)\nendstream', objects[n])[1])
    fonts = {}
    for name, n in re.findall(rb'/(F\d) (\d+) 0 R', next(b for b in objects.values() if b'/Type/Page/' in b)):
        cmap = stream(int(re.search(rb'/ToUnicode (\d+)', objects[int(n)])[1])).decode()
        fonts[name] = {a: bytes.fromhex(u).decode('utf-16-be') for a, u in re.findall(r'<(\w{4})><(\w+)>', cmap)}
    out = []
    for b in objects.values():
        if b'/Type/Page/' in b:
            page = stream(int(re.search(rb'/Contents (\d+)', b)[1]))
            for t in re.findall(rb'BT (.*?) ET', page):
                s = ''
                for f, runs in re.findall(rb'/(F\d) [\d.]+ Tf \[(.*?)\] TJ', t):
                    for h in re.findall(rb'<(\w+)>', runs):
                        s += ''.join(fonts[f].get(h[k : k + 4].decode(), '?') for k in range(0, len(h), 4))
                out.append(s)
    return out


pdf = lambda t, n, who=me: who.ask('inv_pdf', query=f'&id={t}&n={n}')
r = pdf(A, 1)
w = words(r[1]['bytes'])
need = [
    'Invoice',
    'INV-0001',
    A,
    'Example Repairs',
    'Alex Example',
    '12 High Street',
    'VAT number GB123456789',
    'Sam Taylor',
    '1 Road',
    'Town',
]
need += [
    'Screen',
    '2',
    '£40.00',
    '£80.00',
    'Labour',
    'Post',
    'No tax',
    'Total before tax',
    '£115.00',
    'VAT 20%',
    '£22.00',
    '£137.00',
]
need += ['Account 00000000']
check('the PDF says everything it should', r[0] == 200 and all(x in w for x in need), [x for x in need if x not in w] + w)
check('it is small, with only the letters it uses', len(r[1]['bytes']) < 40000, len(r[1]['bytes']))
if shutil.which('qpdf'):
    open(DIR + '/a.pdf', 'wb').write(r[1]['bytes'])
    q = subprocess.run(['qpdf', '--check', DIR + '/a.pdf'], capture_output=True, text=True)
    check('a PDF checker finds nothing wrong', q.returncode == 0, q.stdout + q.stderr)

# --- it does not change
before = pdf(A, 1)[1]['bytes']
S(
    shop_name='New Name',
    invoice_from='Somewhere else',
    invoice_pay='Account 99999999',
    tax_rates=[{'name': 'GST', 'rate': '5'}],
    tax_id='X',
)
S(currency='eur', accent='#ff0000', paper='letter', invoice_footer='New words', language='fr')
me.ask('save', {'id': A, 'name': 'Somebody Else', 'type': 'Laptop'})
check('new settings and a changed ticket leave it alone', pdf(A, 1)[1]['bytes'] == before)
S(shop_name='Example Repairs', invoice_from='Alex Example\n12 High Street', tax_rates=VAT, tax_id='VAT number GB123456789')
S(currency='gbp', accent='#4aa3ff', paper='a4', invoice_footer='', language='en', invoice_pay='Account 00000000')
r = me.ask('settings_save', {'invoice_pay': 'Account 66666666'})
check('changing where money is sent needs the password', r[0] == 403 and r[1]['kind'] == 'confirm', r)

# --- paid, and not paid
for why, k in [('a way that is not one', {'how': 'beans'}), ('an invoice that is not there', {'how': 'cash', 'n': 99})]:
    r = me.ask('inv_paid', {'id': A, 'n': 1, **k})
    now = me.ask('inv_show', {'id': A})[1]['items'][0]['state']
    check('not marked as paid: ' + why, now == 'open', r)
r = me.ask('inv_paid', {'id': A, 'n': 1, 'how': 'transfer', 'on': '2026-12-25'})[1]['items'][0]
check('paid, on a day before today', r['state'] == 'paid' and r['paid_on'] == '2026-12-25' and r['paid_how'] == 'transfer', r)
r = me.ask('inv_paid', {'id': A, 'n': 1, 'how': 'cash', 'on': '2999-01-01'})[1]['items'][0]
check('not in the future', r['paid_on'] < '2999', r)
w = words(pdf(A, 1)[1]['bytes'])
check(
    'the PDF says so, and no longer says how to pay', any(x.startswith('Paid on') for x in w) and 'Account 00000000' not in w, w
)
tags = lambda t: [x for x in me.ask('list')[1]['tickets'] if x['id'] == t][0]['pay']
check('and so does the board', tags(A) == [['£137 paid', True]], tags(A))
me.ask('inv_paid', {'id': A, 'n': 1, 'how': ''})
check('not paid after all', tags(A) == [['£137 unpaid', False]])

# --- cancelling
r = me.ask('inv_cancel', {'id': A, 'n': 1})[1]
a, z = r['items']
check(
    'cancelling makes a credit note with the next number',
    (a['state'], a['other'], z['kind'], z['number'], z['other'], z['total'])
    == ('cancelled', 'INV-0002', 'credit', 'INV-0002', 'INV-0001', 13700),
    r['items'],
)
check('it cannot be cancelled twice', me.ask('inv_cancel', {'id': A, 'n': 1})[0] == 409)
check('nor can a credit note', me.ask('inv_cancel', {'id': A, 'n': 2})[0] == 409)
check(
    'nor paid',
    me.ask('inv_paid', {'id': A, 'n': 1, 'how': 'cash'})[0] == 409
    and me.ask('inv_paid', {'id': A, 'n': 2, 'how': 'cash'})[0] == 409,
)
w = words(pdf(A, 2)[1]['bytes'])
check(
    'the credit note names the invoice',
    'Credit note' in w and any(x.startswith('INV-0001, ') for x in w) and 'Total credited' in w,
    w,
)
check('the invoice names the credit note', 'Cancelled. See credit note INV-0002.' in words(pdf(A, 1)[1]['bytes']))
check('the board no longer asks for money', tags(A) == [])
r = make(A, [line(p=11000)], 13200, paid='cash')
check(
    'then another can be made, paid at once', r[1]['items'][2]['number'] == 'INV-0003' and r[1]['items'][2]['state'] == 'paid', r
)
me.ask('inv_cancel', {'id': A, 'n': 3})
n = len(mails())
me.ask('inv_email', {'id': A, 'n': 2})
check('a credit note can be emailed', len(mails()) == n + 1 and mails()[-1]['subject'].startswith('Credit note INV-0002'))
F = new()
r = make(F, [line('Repair', 5000), line('Under warranty', -5000)], 0)
check(
    'an invoice for nothing asks for nothing',
    r[0] == 200 and 'Nothing to pay' in words(pdf(F, r[1]['items'][0]['n'])[1]['bytes']),
    r,
)

# --- numbers: none missing, none twice
ts = [new() for _ in range(12)]
with ThreadPoolExecutor(12) as ex:
    rs = list(ex.map(lambda t: make(t, [line()], 12000), ts))
got = sorted(r[1]['items'][0]['n'] for r in rs)
check('12 at once take 12 numbers in a row', got == list(range(got[0], got[0] + 12)), got)
two = new()
with ThreadPoolExecutor(6) as ex:
    rs = list(ex.map(lambda _: make(two, [line()], 12000)[0], range(6)))
check('6 at once for one repair make one', sorted(rs) == [200] + [409] * 5, rs)
nxt = me.ask('settings', {})[1]['next']
json.dump(
    {'last': nxt, 'ticket': A}, open(DATA + '/invoices.json', 'w')
)  # a crash between taking a number and saving the invoice
check('a number that was taken and not used is used next', me.ask('settings', {})[1]['next'] == nxt)
r = make(new(), [line()], 12000)
check('and so there is no gap', r[1]['items'][0]['n'] == nxt, r)
check('numbers cannot go back', me.ask('inv_next', {'next': '3'})[0] == 400 and me.ask('inv_next', {'next': 'x'})[0] == 400)
me.ask('inv_next', {'next': '500'})
S(invoice_prefix='2027/')
G = new()
i = make(G, [line()], 12000)[1]['items'][0]
check('carry on from the shop\'s own numbers', i['number'] == '2027/0500', i)
r = pdf(G, 500)
check('a slash in the number is not in the file name', r[0] == 200)
S(invoice_prefix='INV-')

# --- one or the other, never both
S(fee_amount='20')
k = fake_key('rk', 'live', 'goodgoodgoodgood')
me.ask('pay_key', {'which': 'live', 'key': k, 'now': NOW})
me.ask('pay_mode', {'mode': 'live'})
r = me.ask('pay_ask', {'id': G, 'pid': pid(), 'kind': 'bill', 'lines': [line()], 'total': 12000})
check('no Stripe bill for a repair with an invoice', r[0] >= 400 and 'already has an invoice' in r[1]['error'], r)
B = new()
r = me.ask(
    'pay_ask',
    {'id': B, 'pid': pid(), 'kind': 'bill', 'lines': [line('Screen', 10000), line('Post', 500, 1, False)], 'total': 12500},
)
i = r[1]['items'][0]
inv = fakes()['invoices'][i['invoice']]
check(
    'tax on top is a line of its own on a Stripe bill',
    i['amount'] == 12500 and inv['total'] == 12500 and inv['lines'] == [['Screen', 10000], ['Post', 500], ['VAT 20%', 2000]],
    inv,
)
check(
    'with the tax number',
    {'name': 'Tax number', 'value': 'VAT number GB123456789'} in inv['q']['custom_fields'].values(),
    inv['q'],
)
check('the email says what is tax', 'Includes VAT 20%: £20' in mails()[-1]['text'] and 'Total: £125' in mails()[-1]['text'])
r = make(B, [line()], 12000)
check('no invoice for a repair with a Stripe bill', r[0] == 409 and 'Stripe' in r[1]['error'], r)
check('the page is told', me.ask('inv_show', {'id': B})[1]['billed'] is True)
me.ask('pay_cancel', {'id': B, 'pid': i['id']})
check('once that is cancelled, it can have one', make(B, [line()], 12000)[0] == 200)
for total in [None, 10000]:
    x = new()
    r = me.ask('pay_ask', {'id': x, 'pid': pid(), 'kind': 'bill', 'lines': [line()], **({'total': total} if total else {})})
    check(f'a bill that showed {total} is not sent for £120', r[0] >= 400 and me.ask('pay_list', {'id': x})[1]['items'] == [], r)
both = [new() for _ in range(6)]
with ThreadPoolExecutor(12) as ex:
    rs = list(
        ex.map(
            lambda n: (
                make(both[n // 2], [line()], 12000)
                if n % 2
                else me.ask('pay_ask', {'id': both[n // 2], 'pid': pid(), 'kind': 'bill', 'lines': [line()], 'total': 12000})
            )[0],
            range(12),
        )
    )
ends = [(bool(me.ask('inv_show', {'id': t})[1]['items']), me.ask('inv_show', {'id': t})[1]['billed']) for t in both]
check('both at the same moment: only one is made', all(sorted(e) == [False, True] for e in ends), (rs, ends))
fee = lambda t, total: me.ask('pay_ask', {'id': t, 'pid': pid(), 'kind': 'fee', 'total': total})
H = new()
r = fee(H, 2400)
check('tax goes on the fee', r[0] == 200 and r[1]['items'][0]['amount'] == 2400 and r[1]['items'][0]['net'] == 2000, r)
check('a fee does not stop an invoice', make(H, [line()], 12000)[0] == 200)
S(fee_taxed=False)
check('unless the shop says not', fee(new(), 2000)[1]['items'][0]['amount'] == 2000)
S(fee_taxed=True)
check('or the repair is not taxed', fee(new(quote='50', taxed='0'), 2000)[1]['items'][0]['amount'] == 2000)
S(tax_mode='in', invoice_footer='Thank you')
x = new()
r = me.ask('pay_ask', {'id': x, 'pid': pid(), 'kind': 'bill', 'lines': [line(p=12000)], 'total': 12000})
inv = fakes()['invoices'][r[1]['items'][0]['invoice']]
check(
    'tax already in the price is said at the bottom of a Stripe bill',
    inv['lines'] == [['Repair', 12000]] and inv['q']['footer'] == 'Includes VAT 20%: £20\n\nThank you',
    inv,
)
S(tax_mode='on', invoice_footer='')

# --- the customer
c, v = customer(G)
check(
    'the customer sees their invoice',
    [(x['number'], x['amount'], x['state']) for x in v['invoices']] == [('2027/0500', '£120', 'open')],
    v,
)
check('and nothing private with it', not {'from', 'pid', 'paid_how', 'emailed', 'net'} & set(v['invoices'][0]), v['invoices'])
r = c.ask('invoice', query='&n=500')
check('and can download it', r[0] == 200 and r[1]['bytes'][:5] == b'%PDF-')
check('but not somebody else\'s', c.ask('invoice', query='&n=1')[0] == 404 and c.ask('invoice', query='&n[]=500')[0] == 404)
check('nor any without opening the repair', Browser('/', '203.0.113.51').ask('invoice', query='&n=500')[0] == 404)
me.ask('archive', {'id': G, 'on': True})
check('nor after it is archived', c.ask('invoice', query='&n=500')[0] == 404)

# --- who can do what
me.ask('user_add', {'name': 'bo', 'pass': 'another horse', 'role': 'staff', 'now': NOW})
bo = Browser('/staff/')
bo.login('bo', 'another horse')
check('staff can make one', make(new(), [line()], 12000, bo)[0] == 200)
check(
    'staff cannot see the list or download it',
    bo.ask('inv_list')[0] == 403 and bo.ask('inv_csv')[0] == 403 and not bo.boot()['books'],
)
check('staff cannot change the next number', bo.ask('inv_next', {'next': '9000'})[0] == 403)
out = Browser('/staff/')
for api in ['inv_list', 'inv_csv', 'inv_pdf']:
    check(f'{api} needs a login', out.ask(api, query=f'&id={A}&n=1')[0] == 401)
for api in ['inv_make', 'inv_cancel', 'inv_paid', 'inv_email', 'inv_show', 'inv_next']:
    check(f'{api} needs a login', out.ask(api, {'id': A, 'n': 1})[0] == 401)
    check(f'{api} needs this login\'s code', me.ask(api, {'id': A, 'n': 1}, code='0' * 32)[0] == 403)
    check(f'{api} cannot be done by a link', me.go(f'index.php?api={api}&id={A}&n=1')[0] == 404)
for bad in ['../settings', '..%2Fsettings', 'FIX-AAAAAA', '']:
    check(f'no file for {bad!r}', pdf(bad, 1)[0] == 404)
for f in ['tax.php', 'pdf.php', 'invoices.php', 'fonts/NotoSans-Regular.ttf']:
    r = http(f'{BASE}/lib/{f}')
    check(f'lib/{f} gives nothing away', r[0] in (403, 404) or f.endswith('.ttf'), r[0])

# --- a deleted ticket leaves its invoice
me.ask('destroy', {'id': G})
check('deleting a ticket keeps its invoice', me.ask('get', query='&id=' + G)[0] == 404 and pdf(G, 500)[0] == 200)

# --- the list and the spreadsheet
evil = new(name='=1+1')
make(evil, [line('x', 100)], 120, name='=HYPERLINK("http://example.com","x")')
L = me.ask('inv_list')[1]['items']
check('every number is in the list once', len({x['n'] for x in L if x['n']}) == len([x for x in L if x['n']]))
a = [x for x in L if x['ticket'] == A]
check(
    'a cancelled invoice and its credit note come to nothing',
    sum(x['total'] for x in a) == 0 and sum(x['tax'] for x in a) == 0 and len(a) == 4,
    a,
)
check('Stripe bills are in it too', any(x['kind'] == 'stripe' and x['tax'] == 2000 for x in L))
r = me.ask('inv_csv')
rows = list(csv.DictReader(io.StringIO(r[1]['raw'].lstrip('\ufeff'))))
check('the spreadsheet has the same rows', r[0] == 200 and len(rows) == len(L) and 'VAT 20%' in rows[0], rows[:1])
tot = lambda k: round(sum(float(x[k]) for x in rows) * 100)
check(
    'and the same totals',
    (tot('Before tax'), tot('VAT 20%'), tot('Total')) == tuple(sum(x[k] for x in L) for k in ('net', 'tax', 'total')),
    (tot('Before tax'), tot('VAT 20%'), tot('Total')),
)
x = [x for x in rows if x['Repair'] == evil][0]
check('a name that is a formula is only text', x['Customer'].startswith("'=HYPERLINK"), x)
check('amounts below zero are still numbers', any(x['Total'] == '-137.00' for x in rows))
check('a month with nothing in it is only the headings', me.ask('inv_csv', query='&m=2001-01')[1]['raw'].count('\r\n') == 1)
check('a month that is not one gives everything', len(me.ask('inv_csv', query='&m=../x')[1]['raw']) == len(r[1]['raw']))

# --- month by month, before tax
S(dash_on=True)
base = me.ask('months')[1]['months'][0]
me.ask('move', {'id': new(quote='100', labour='30'), 'stage': 'completed'})
m = me.ask('months')[1]['months'][0]
check(
    'the dashboard keeps tax apart from what was earned',
    (m['price'] - base['price'], m['tax'] - base['tax'], m['cost'] - base['cost']) == (10000, 2000, 3000),
    m,
)

# --- every language, and letters from many
for code in ['en', 'es', 'fr', 'de', 'ar']:
    S(language=code)
    r = make(
        new(),
        [line('Zażółć gęślą', 1234), line('استبدال لوحة (iPhone 13)', 500), line('Ремонт, Επισκευή', 200)],
        2321,
        name='أحمد بن علي',
    )
    check(f'{code}: an invoice can be made', r[0] == 200, r)
    w = words(pdf(r[1]['items'][0] and r[1]['ticket']['id'], r[1]['items'][0]['n'])[1]['bytes'])
    check(
        f'{code}: the letters are all there', 'Zażółć gęślą' in w and 'Ремонт, Επισκευή' in w and not any('?' in x for x in w), w
    )
S(language='en', currency='inr')
r = make(new(), [line()], 12000)
check('a rupee sign', '₹120.00' in words(pdf(r[1]['ticket']['id'], r[1]['items'][0]['n'])[1]['bytes']))
S(currency='gbp')
r = make(new(), [line(f'Part {k} ' + 'x' * (k % 5) * 40, 100) for k in range(40)], 4800, note='n\n' * 60)
w = words(pdf(r[1]['ticket']['id'], r[1]['items'][0]['n'])[1]['bytes'])
check('a long one goes over several pages', 'Page 1 of 5' in w and 'Page 5 of 5' in w, [x for x in w if x.startswith('Page')])

# --- a shop in Spain is warned, as the app does not meet the rules for invoicing software there
check('no warning about Spain elsewhere', me.boot()['spain'] is False)
for zone in ['Europe/Madrid', 'Atlantic/Canary', 'Africa/Ceuta']:
    S(timezone=zone)
    check(f'a shop in {zone} is warned', me.boot()['spain'] is True)
S(timezone='America/Mexico_City', language='es')
check('a Spanish-speaking shop outside Spain is not', me.boot()['spain'] is False)
S(timezone='Europe/London', language='en')

log = open(DIR + '/php.log').read() if os.path.exists(DIR + '/php.log') else ''
check('no PHP errors', not re.search(r'PHP (Fatal|Warning|Deprecated|Notice|Parse)|TypeError|Undefined', log), log[-1500:])
print('\nfailed:', client.failed)
raise SystemExit(client.failed > 0)
