"""Server tests: a clean install, then everything a shop, a customer, Stripe and a stranger can do."""

import glob, re, stat, subprocess
from concurrent.futures import ThreadPoolExecutor
from client import *
import client

# --- setting up ------------------------------------------------------------
setup = Browser('/setup/')
good = {
    'code': 'open-sesame-123',
    'shop': "Tés't & <b>Repairs</b>",
    'email': 'shop@example.com',
    'currency': 'gbp',
    'name': 'Alex',
    'pass': 'correct horse',
    'data': DATA,
    'url': BASE,
    'timezone': 'Europe/Paris',
}
check(
    'front page and staff page go to setup first',
    http(BASE + '/')[2]['Location'] == 'setup/' and http(BASE + '/staff/')[2]['Location'] == '../setup/',
)
b = setup.boot()
previews = b['photos']
check('the server\'s folders are not shown before the setup code is given', 'data' not in b and '/tmp' not in json.dumps(b), b)
for why, change in [
    ('wrong code', {'code': 'nope'}),
    ('no code', {'code': ''}),
    ('inside the website', {'data': os.path.realpath('../repairs') + '/data'}),
    ('public_html', {'data': '/home/x/public_html/data'}),
    ('climbing back in', {'data': '/tmp/../' + os.path.realpath('../repairs').lstrip('/') + '/x'}),
    ('not a whole path', {'data': 'data'}),
    ('short password', {'pass': 'short'}),
    ('bad email', {'email': 'nope'}),
    ('full folder', {'data': '/etc'}),
]:
    r = setup.ask('go', {**good, **change})
    check('setup refused: ' + why, r[0] >= 400 and not os.path.exists(DATA + '/settings.json'), r)
r = setup.ask('go', good)
check('setup works', r[0] == 200 and r[1]['saved'], r)
time.sleep(2.2)
check('setup code is forgotten', 'open-sesame' not in open(os.environ['ORT_CONFIG']).read())
check('setup closes', setup.ask('go', good)[0] == 302)
check(
    'data files are private',
    all(stat.S_IMODE(os.stat(f).st_mode) == 0o600 for f in glob.glob(DATA + '/*.json'))
    and stat.S_IMODE(os.stat(DATA).st_mode) == 0o700,
)
for f in [
    'lib/boot.php',
    'lib/pay.php',
    'lib/guard.php',
    'lib/staff-api.php',
    'lib/customer.php',
    'lib/mail.php',
    'lib/files.php',
    'lib/tickets.php',
    'lib/stock.php',
    'lib/dash.php',
    'lib/tax.php',
    'lib/pdf.php',
    'lib/invoices.php',
]:
    r = http(f'{BASE}/{f}')
    check(f'{f} shows nothing', r[0] in (403, 404) and '<?php' not in r[1]['raw'] and 'function' not in r[1]['raw'], r)
check('config shows nothing', http(BASE + '/config.sample.php')[1]['raw'] == '')

# --- logging in ------------------------------------------------------------
me = Browser('/staff/')
for api in ['list', 'get', 'file']:
    check(f'{api} needs a login', me.ask(api)[0] in (401, 404))
for api in [
    'create',
    'save',
    'move',
    'seen',
    'note',
    'part',
    'upload',
    'archive',
    'destroy',
    'settings',
    'settings_save',
    'user_add',
    'pay_key',
    'pay_ask',
    'pay_mode',
]:
    check(f'{api} needs a login', me.ask(api, {'id': 'FIX-AAAAAA'})[0] == 401)
check('wrong password refused', me.login('alex', 'wrong wrong')[0] == 403)
a, b = me.login('nobody', 'x')[1]['error'], me.login('alex', 'x')[1]['error']
check('same answer for a name that does not exist', a == b)
check(
    'login needs the page\'s own header',
    me.go('index.php?api=login', json.dumps({'name': 'alex', 'pass': 'correct horse'}).encode(), {'Content-Type': 'text/plain'})[
        0
    ]
    == 404,
)
check('logs in, any case', me.login('ALEX', 'correct horse')[0] == 200)
check('cookie is HttpOnly and SameSite', 'HttpOnly' in me.last_cookie and 'SameSite=Lax' in me.last_cookie, me.last_cookie)
check(
    'login cookie is not stored', me.jar['ort_staff'] not in ''.join(open(f).read() + f for f in glob.glob(DATA + '/sessions/*'))
)
check(
    'a change without the code is refused',
    me.ask('create', {}, code='1')[0] == 403 and me.ask('create', {}, code='0' * 32)[0] == 403,
)
check('a change by link is refused', me.go('index.php?api=create')[0] == 404)

# --- email -----------------------------------------------------------------
S = lambda **k: me.ask('settings_save', k)
r = S(mail_how='smtp', mail_host='localhost', mail_port=8097, mail_secure='starttls', mail_user='user', mail_pass='wrong')
check(
    'email password never comes back',
    r[0] == 200 and r[1]['settings']['mail_pass'] is True and 'secret' not in r[1]['settings'],
    r[1].get('settings'),
)
r = me.ask('mail_test', {})
check('wrong email password explained', r[0] == 502 and 'login' in r[1]['error'], r)
S(mail_pass='pass')
r = me.ask('mail_test', {})
check('test email sent over TLS', r[0] == 200 and len(mails()) == 1, r)
m = mails()[0]
check(
    'email headers are right',
    m['head']['From'].addresses[0].display_name == good['shop']
    and m['head']['From'].addresses[0].addr_spec == 'shop@example.com'
    and m['head']['Message-ID']
    and m['subject'] == 'Test email from ' + good['shop'],
    dict(m['head']),
)
S(mail_host='127.0.0.1', now='correct horse')
r = me.ask('mail_test', {})
check('a certificate for another name is refused, nothing sent', r[0] == 502 and len(mails()) == 1, r)
S(mail_secure='none', mail_host='mail.example.com', now='correct horse')
check('password never sent unencrypted', me.ask('mail_test', {})[0] == 502)
S(mail_secure='starttls', mail_host='localhost', now='correct horse')
S(mail_from='', mail_pass='')
check('empty password box keeps the saved one', me.ask('mail_test', {})[0] == 200)

S(mail_how='php')
r = me.ask('mail_test', {})
raw = open(DIR + '/sendmail.txt').read().replace('\r\n', '\n')
m = email.message_from_string(raw.split('\n', 1)[1], policy=email.policy.default)
check(
    "the web server's own mail works too",
    r[0] == 200
    and 'args: -fshop@example.com' in raw
    and m['To'] == 'shop@example.com'
    and good['shop'] in m['Subject']
    and 'email is working' in m.get_content()
    and raw.count('To: shop@') == 2,
    raw,
)
S(mail_from="odd'name@example.com")
me.ask('mail_test', {})
check('an odd sender never reaches the command line', 'args: \n' in open(DIR + '/sendmail.txt').read())
S(mail_how='smtp', mail_from='')

# --- settings --------------------------------------------------------------
for k, v in [
    ('currency', 'xxx'),
    ('currency', 'jpy'),
    ('theme', 'x'),
    ('url', 'javascript:alert(1)'),
    ('home_url', 'javascript:alert(1)'),
    ('url', ''),
    ('shop_email', ''),
    ('shop_name', ' '),
    ('prefix', 'A'),
    ('prefix', '../X'),
    ('accent', 'red;}'),
    ('mail_port', 0),
    ('timezone', 'Mars'),
    ('fee_amount', '0.20'),
    ('fee_amount', 'lots'),
    ('devices', ' \n '),
]:
    r = S(**{k: v})
    check(f'setting refused: {k}={v!r}', r[0] == 400, r)
S(shop_name='Fix It')
check('secret cannot be set', 'x' * 40 != (S(secret='x' * 40), read('settings')['secret'])[1])
r = S(labels={'ready': 'Ready to collect', 'bogus': 'x'})
check(
    'stage names change',
    r[1]['settings']['labels']['ready'] == 'Ready to collect'
    and 'bogus' not in r[1]['settings']['labels']
    and len(r[1]['settings']['labels']) == 8,
)
S(labels={})
S(accent='#ffdd00')
css = http(BASE + '/assets/look.php')
check(
    'accent colour, with text that can be read on it',
    '--accent:#ffdd00;--on-accent:#0b1218' in css[1]['raw'] and 'text/css' in css[2]['Content-Type'],
)
S(accent='#4aa3ff')


# --- tickets ---------------------------------------------------------------
def new(name='Sam', mail='sam@example.com', **k):
    return me.ask(
        'create', {'name': name, 'email': mail, 'type': 'Graphics card', 'model': 'RTX 3080', 'fault': 'No picture', **k}
    )[1]['ticket']['id']


n = len(mails())
r = me.ask(
    'create',
    {
        'name': 'Jo',
        'email': 'jo@example.com',
        'type': 'Phone',
        'model': 'Pixel',
        'value': '£1,200.50',
        'due': '2020-01-01',
        'welcome': True,
    },
)
t = r[1]['ticket']
T = t['id']
check('ticket made', r[0] == 200 and re.fullmatch(r'FIX-[A-HJKMNP-Z2-9]{6}', T) and t['value'] == 120050, r)
check(
    'customer told their number',
    r[1]['emailed'] and len(mails()) == n + 1 and T in mails()[-1]['text'] and f'{BASE}/?r={T}' in mails()[-1]['text'],
)
row = [x for x in me.ask('list')[1]['tickets'] if x['id'] == T][0]
check('late shows', row['late'])
check('bad email refused', me.ask('save', {'id': T, 'email': 'nope'})[0] == 400)
check(
    'bad amount refused',
    me.ask('save', {'id': T, 'quote': 'abc'})[0] == 400 and me.ask('save', {'id': T, 'labour': '-5'})[0] == 400,
)
for typed, want in [('12', 1200), ('12.5', 1250), ('12,50', 1250), ('1,200', 120000), ('£1,200.99', 120099), ('', None)]:
    check(f'amount {typed!r}', me.ask('save', {'id': T, 'labour': typed})[1]['ticket']['labour'] == want)
r = me.ask('part', {'id': T, 'name': 'Screen', 'cost': '31.50', 'qty': 2})
P = r[1]['ticket']['parts'][0]
me.ask('part', {'id': T, 'part': P['id'], 'state': 'ordered'})
r = me.ask('get', query='&id=' + T)
check(
    'part added and changed',
    r[1]['ticket']['parts'][0] | {'id': 0} == {'id': 0, 'name': 'Screen', 'cost': 3150, 'qty': 2, 'state': 'ordered'},
    r[1]['ticket']['parts'],
)
check('board total', [x['cost'] for x in me.ask('list')[1]['tickets'] if x['id'] == T] == [6300])
check(
    'part without a name refused',
    me.ask('part', {'id': T, 'cost': '1'})[0] == 400 and len(me.ask('get', query='&id=' + T)[1]['ticket']['parts']) == 1,
)
for bad in ['', 'FIX-AAAAAI', '../settings', 'FIX-AAAAAA\n', '../../etc/passwd', '%00']:
    check(f'odd ticket number {bad!r}', me.ask('get', query='&id=' + urllib.request.quote(bad))[0] == 404)
# many people at once
ids = [new() for _ in range(3)]
with ThreadPoolExecutor(8) as ex:
    list(ex.map(lambda i: me.ask('note', {'id': T, 'text': f'n{i}'}), range(40)))
check(
    '40 notes at once, none lost',
    len([x for x in me.ask('get', query='&id=' + T)[1]['ticket']['history'] if x['kind'] == 'note']) == 40,
)
with ThreadPoolExecutor(8) as ex:
    got = list(ex.map(lambda i: new(), range(24)))
check('24 tickets at once, all different', len(set(got)) == 24)

# --- the customer's page ---------------------------------------------------
cu = Browser('/')


def opened(b, number, mail, **k):
    r = b.ask('open', {'number': number, 'email': mail, **k}, code='1')
    b.code = r[1].get('code', '1')
    return r


check('nothing without a visit', cu.ask('me') == (200, {'view': None, 'ok': True}))
no = [opened(cu, *x) for x in [(T, 'other@example.com'), ('FIX-ZZZZZZ', 'jo@example.com'), ('', ''), (T, '')]]
check('wrong details all get the same answer', len({json.dumps(x) for x in no}) == 1 and no[0][0] == 404, no)
r = opened(cu, T[4:].lower(), 'JO@example.com')
check('opens with the short number, any case', r[0] == 200 and r[1]['view']['id'] == T, r)
me.ask(
    'save', {'id': T, 'private_note': 'PRIVATE1', 'serial': 'PRIVATE2', 'phone': 'PRIVATE3', 'fault': 'PRIVATE4', 'quote': '150'}
)
me.ask('note', {'id': T, 'text': 'PRIVATE5'})
r = cu.ask('me')
check(
    'customer sees nothing private',
    'PRIVATE' not in json.dumps(r)
    and 'jo@example.com' not in json.dumps(r)
    and 'Screen' not in json.dumps(r)
    and '3150' not in json.dumps(r)
    and 'alex' not in json.dumps(r).lower(),
    r,
)
check('a price not sent yet is not shown', r[1]['view']['quote'] is None)
sig = cu.jar['ort_repair']
cu.jar['ort_repair'] = sig.replace(T, ids[0])
check('a changed cookie is refused', cu.ask('me')[1]['view'] is None)
cu.jar['ort_repair'] = sig
check('message without the code refused', cu.ask('message', {'text': 'x'}, code='1')[0] == 403)
n = len(mails())
r = cu.ask('message', {'text': 'Any <b>news</b>?'})
check('message arrives', r[0] == 200 and mails()[-1]['to'] == 'shop@example.com' and 'Any <b>news</b>?' in mails()[-1]['text'])
flag = lambda: [x['waiting'] for x in me.ask('list')[1]['tickets'] if x['id'] == T]
check('board flags it until the ticket is opened', (flag(), me.ask('seen', {'id': T})[0], flag()) == ([True], 200, [False]))
check('cannot answer before a quote', cu.ask('answer', {'what': 'approved', 'amount': 15000})[0] == 409)
check('quote stage needs a price', me.ask('move', {'id': ids[0], 'stage': 'quote_sent'})[0] == 400)
r = me.ask('move', {'id': T, 'stage': 'quote_sent', 'note': 'New screen needed', 'email': True})
check(
    'quote emailed with its price',
    r[1]['ticket']['history'][-1]['emailed']
    and mails()[-1]['to'] == 'jo@example.com'
    and '£150' in mails()[-1]['text']
    and 'New screen needed' in mails()[-1]['text'],
)
q = cu.ask('me')[1]['view']['quote']
check('customer sees the quote', q == {'amount': 15000, 'taxes': [], 'open': True, 'decision': '', 'shown': '£150'}, q)
check('an answer to an old price is refused', cu.ask('answer', {'what': 'approved', 'amount': 9900})[0] == 409)
r = cu.ask('answer', {'what': 'approved', 'amount': 15000, 'note': 'Go ahead'})
check(
    'approved, shop told',
    r[1]['view']['quote']['decision'] == 'approved'
    and 'approved' in mails()[-1]['subject']
    and 'Go ahead' in mails()[-1]['text'],
)
check('cannot answer twice', cu.ask('answer', {'what': 'declined', 'amount': 15000})[0] == 409)
check(
    'a new price needs a new answer',
    me.ask('save', {'id': T, 'quote': '175'})[1]['ticket']['decision'] is None and cu.ask('me')[1]['view']['quote']['open'],
)
pic = jpeg()
r = cu.upload('upload', pic, 'my "phone"/../x.php')
f = r[1]['view']['photos'][0]
check('photo sent, name made safe', r[0] == 200 and '/' not in f['name'], f)
x = cu.go(f"index.php?api=photo&f={f['id']}")
check(
    'photo comes back whole, locked down',
    x[1]['bytes'] == pic and x[2]['Content-Type'] == 'image/jpeg' and 'sandbox' in x[2]['Content-Security-Policy'],
)
x = cu.go(f"index.php?api=photo&f={f['id']}&thumb=1")
check(
    'small preview, or none on a server without gd',
    f['thumb'] == previews and (len(x[1]['bytes']) < len(pic) or not f['thumb']),
    (len(x[1]['bytes']), f),
)
stored = glob.glob(f'{DATA}/files/{T}/*')
check(
    'stored under a made-up name',
    stored and all(re.fullmatch(r'[0-9a-f]{24}\.jpg(\.thumb)?', os.path.basename(s)) for s in stored),
    stored,
)
for nm, c in [
    ('a.jpg', b'<?php system($_GET[0]);'),
    ('a.svg', b'<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'),
    ('a.html', b'<html><script>1</script>'),
    ('a.pdf', b'%PDF-1.4 x'),
]:
    check(f'not a photo: {nm}', cu.upload('upload', c, nm)[0] == 415)
check('photo too big explained', cu.upload('upload', pic[:2] + pic[2:] + b'\0' * (16 * 1048576))[0] == 413)
check(
    'another customer cannot see it',
    (lambda o: (opened(o, ids[0], 'sam@example.com'), o.go(f"index.php?api=photo&f={f['id']}")[0])[1])(Browser('/')) == 404,
)
r = me.upload('upload', b'%PDF-1.4 hello', 'inv.pdf', id=T)
f2 = r[1]['ticket']['files'][-1]
x = me.go(f"index.php?api=file&id={T}&f={f2['id']}")
check(
    'staff files download, not open',
    r[0] == 200 and x[2]['Content-Disposition'].startswith('attachment') and x[2]['Content-Type'] == 'application/octet-stream',
)
check(
    'staff files stay private', f2['id'] not in json.dumps(cu.ask('me')) and cu.go(f"index.php?api=photo&f={f2['id']}")[0] == 404
)
check(
    'staff upload over the server\'s limit explained',
    me.upload('upload', b'\xff\xd8\xff' + b'\0' * (23 * 1048576), id=T)[0] == 413,
)
me.ask('unfile', {'id': T, 'file': f['id']})
check('deleting a file removes both copies', len(glob.glob(f'{DATA}/files/{T}/*')) == 1)
S(photos_on=False)
check('photos can be switched off', cu.upload('upload', pic)[0] == 403)
S(photos_on=True)
me.ask('save', {'id': T, 'email': 'new@example.com'})
check('changing the email ends the visit', cu.ask('me')[1]['view'] is None)
opened(cu, T, 'new@example.com')
me.ask('archive', {'id': T, 'on': True})
check('archiving closes the customer page', cu.ask('me')[1]['view'] is None and opened(cu, T, 'new@example.com')[0] == 404)

# --- the request form ------------------------------------------------------
rq = Browser('/request/')
check('form is off to begin with', rq.go()[0] == 404 and rq.ask('send', {})[0] == 404)
S(request_on=True, request_intro='Hello <script>', returns='Collect\nPost')
made = rq.boot()['made']
form = {
    'name': 'Kim http://spam.example',
    'email': 'kim@example.com',
    'type': 'Laptop',
    'model': 'X1',
    'fault': 'Dead',
    'return': 'Post',
    'value': '300',
    'website': '',
    'made': made,
}
check('too quick refused', rq.ask('send', form)[0] == 400)
time.sleep(3)
for why, c in [
    ('hidden box filled', {'website': 'x'}),
    ('made-up start time', {'made': '1.abc'}),
    ('no email', {'email': ''}),
    ('made-up device', {'type': 'Boat'}),
    ('no way back', {'return': ''}),
    ('odd value', {'value': 'lots'}),
]:
    check('request refused: ' + why, rq.ask('send', {**form, **c})[0] == 400)
n = len(mails())
r = rq.ask('send', form)
R = r[1]['id']
new2 = mails()[n:]
check('request makes a ticket', r[0] == 200 and me.ask('get', query='&id=' + R)[1]['ticket']['source'] == 'form')
check(
    'customer email has only the number, nothing they typed',
    new2[0]['to'] == 'kim@example.com'
    and R in new2[0]['text']
    and 'spam' not in new2[0]['raw'] + new2[0]['text']
    and 'Dead' not in new2[0]['text'],
    new2[0]['text'],
)
check('shop told', new2[1]['to'] == 'shop@example.com' and 'Dead' in new2[1]['text'])
cu2 = Browser('/')
cu2.jar = rq.jar
check('goes straight to their repair', cu2.ask('me')[1]['view']['id'] == R)
check('page text is safe', '<script>Hello' not in rq.go()[1]['raw'] and 'Hello <script>' not in rq.go()[1]['raw'])
rs = [rq.ask('send', {**form, 'email': f'k{i}@example.com'})[0] for i in range(6)]
check('five requests an hour from one place', rs.count(200) == 4 and rs[-1] == 429, rs)
r = S(turnstile_site='site', turnstile_secret='ts-secret', proxy='cloudflare')
check('spam check key never comes back', 'ts-secret' not in json.dumps(r))
b2 = Browser('/', '2001:db8:1::1')
check(
    'spam check needed',
    opened(b2, R, 'kim@example.com')[0] == 403
    and opened(b2, R, 'kim@example.com', check='pass-request-a1')[0] == 403
    and opened(b2, R, 'kim@example.com', check='pass-open-a2')[0] == 200
    and opened(b2, R, 'kim@example.com', check='pass-open-a2')[0] == 403,
)
check('page allows Cloudflare only when used', 'challenges.cloudflare.com' in b2.go()[2]['Content-Security-Policy'])
S(turnstile_site='')
check(
    'turning it off forgets the key',
    read('settings')['turnstile_secret'] == '' and 'cloudflare' not in b2.go()[2]['Content-Security-Policy'],
)

# --- limits ----------------------------------------------------------------
x = Browser('/', '2001:db8:2::1')
rs = [opened(x, 'FIX-ZZZZZZ', f'a{i}@example.com')[0] for i in range(22)]
check('guessing repairs is stopped', rs[-1] == 429 and 429 not in rs[:15], rs)
x.ip = '2001:db8:2::ffff'
check('same home, other address, still stopped', opened(x, 'FIX-ZZZZZZ', 'a@example.com')[0] == 429)
x = Browser('/staff/', '203.0.113.9')
rs = [x.login('alex', f'guess{i}')[0] for i in range(22)]
check('guessing passwords is stopped', rs[-1] == 429, rs)
check('even with the right one', x.login('alex', 'correct horse')[0] == 429)
check('others can still log in', Browser('/staff/', '203.0.113.10').login('alex', 'correct horse')[0] == 200)
check(
    'limits hold no addresses',
    not re.search(r'203\.0|2001|20010db8|example', ''.join(open(f).read() for f in glob.glob(DATA + '/limits/*'))),
)
S(proxy='none')

# --- people ----------------------------------------------------------------
check('short password refused', me.ask('user_add', {'name': 'bo', 'pass': 'short', 'now': 'correct horse'})[0] == 400)
check('odd name refused', me.ask('user_add', {'name': '../x', 'pass': 'long enough 1', 'now': 'correct horse'})[0] == 400)
r = me.ask('user_add', {'name': 'bo', 'pass': 'long enough 1', 'role': 'staff', 'now': 'correct horse'})
check(
    'adding a login needs your own password',
    me.ask('user_add', {'name': 'eve', 'pass': 'long enough 1', 'role': 'owner'})[0] == 403
    and me.ask('user_add', {'name': 'eve', 'pass': 'long enough 1', 'now': 'wrong'})[0] == 403,
)
check('staff added, no hashes shown', r[0] == 200 and '$2y$' not in json.dumps(r))
check('cannot add twice', me.ask('user_add', {'name': 'BO', 'pass': 'long enough 1', 'now': 'correct horse'})[0] == 409)
bo = Browser('/staff/')
bo.login('bo', 'long enough 1')
check('staff can work', bo.ask('note', {'id': R, 'text': 'hi'})[0] == 200)
for api in [
    'settings',
    'settings_save',
    'user_add',
    'user_remove',
    'destroy',
    'pay_key',
    'pay_mode',
    'pay_key_remove',
    'pay_move',
    'mail_test',
]:
    check(f'staff cannot use {api}', bo.ask(api, {'id': R, 'which': 'test', 'mode': 'off', 'name': 'alex'})[0] == 403)
bo2 = Browser('/staff/')
bo2.login('bo', 'long enough 1')
check('own password needs the old one', bo.ask('my_password', {'now': 'x', 'new': 'even longer 22'})[0] == 403)
check(
    'password changed',
    bo.ask('my_password', {'now': 'long enough 1', 'new': 'even longer 22'})[0] == 200
    and bo.ask('list')[0] == 200
    and bo2.ask('list')[0] == 401
    and Browser('/staff/').login('bo', 'long enough 1')[0] == 403,
)
k = bo.ask('totp_new', {})[1]['key']
check(
    'two-step needs a right code to turn on', bo.ask('totp_on', {'key': k, 'code': '000000', 'now': 'even longer 22'})[0] == 400
)
c = totp(k)
check(
    'two-step on, but only with the password',
    bo.ask('totp_on', {'key': k, 'code': c})[0] == 403
    and bo.ask('totp_on', {'key': k, 'code': c, 'now': 'even longer 22'})[0] == 200,
)
b3 = Browser('/staff/')
r = b3.login('bo', 'even longer 22')
check('then asks for a code', r[0] == 403 and r[1]['kind'] == 'code')
check('a used code does not work again', b3.login('bo', 'even longer 22', c)[0] == 403)
check('the next one does', b3.login('bo', 'even longer 22', totp(k, int(time.time() // 30) + 1))[0] == 200)
check('RFC 6238 test value', totp('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1) == '287082')
r = me.ask('user_remove', {'name': 'bo'})
check('removed and logged out', bo.ask('list')[0] == 401 and len(r[1]['users']) == 1)
check('cannot remove yourself', me.ask('user_remove', {'name': 'alex'})[0] == 409)
w = Browser('/staff/')
check('reset needs the file', w.ask('reset', {'code': '', 'name': 'alex', 'pass': 'brand new pass'}, code='1')[0] == 403)
open(DATA + '/reset-login.txt', 'w').write('short')
check('and a long enough code', w.ask('reset', {'code': 'short', 'name': 'alex', 'pass': 'brand new pass'}, code='1')[0] == 403)
open(DATA + '/reset-login.txt', 'w').write('my-reset-code-2026\n')
os.chmod(DATA + '/reset-login.txt', 0o644)
check(
    'wrong reset code refused',
    w.ask('reset', {'code': 'my-reset-code-2027', 'name': 'alex', 'pass': 'brand new pass'}, code='1')[0] == 403,
)
r = w.ask('reset', {'code': 'my-reset-code-2026', 'name': 'alex', 'pass': 'brand new pass'}, code='1')
check(
    'reset works once and logs others out',
    r[0] == 200 and not os.path.exists(DATA + '/reset-login.txt') and me.ask('list')[0] == 401,
    r,
)
me.login('alex', 'brand new pass')

# --- deleting --------------------------------------------------------------
check('only an archived ticket can be deleted', me.ask('destroy', {'id': R})[0] == 409)
check(
    'deleted with its files',
    me.ask('destroy', {'id': T})[0] == 200 and not glob.glob(f'{DATA}/*/{T}*'),
    glob.glob(f'{DATA}/*/{T}*'),
)

# --- Stripe: keys ----------------------------------------------------------
A = lambda api, **k: me.ask(api, k)
t = new(mail='pay@example.com')
check(
    'off to begin with',
    A('pay_list', id=t)[1]['mode'] == 'off'
    and A('pay_ask', id=t, kind='bill', pid=pid(), lines=[{'d': 'x', 'p': 500}])[0] == 409,
)
for w, key, why in [
    ('test', 'hello', 'look like'),
    ('test', fake_key('pk', 'test', 'goodgoodgoodgood'), 'look like'),
    ('test', fake_key('rk', 'live', 'goodgoodgoodgood'), 'is a live key'),
    ('live', fake_key('rk', 'test', 'goodgoodgoodgood'), 'is a test key'),
    ('live', fake_key('sk', 'live', 'goodgoodgoodgood'), 'everything'),
    ('test', fake_key('rk', 'test', 'unknownunknownunkn'), 'does not recognise'),
    ('test', fake_key('rk', 'test', 'nochargesnocharges'), 'Charges: Read'),
]:
    r = A('pay_key', which=w, key=key, now='brand new pass')
    check(f'key refused: {key[:16]} as {w}', r[0] == 409 and why in r[1]['error'] and key not in json.dumps(r), r)
check('live needs a key', A('pay_mode', mode='live')[0] == 409)
r = A('pay_key', now='brand new pass', which='test', key=' ' + fake_key('rk', 'test', 'goodgoodgoodgood') + '\n')
d = fakes()
H = list(d['hooks'].values())
check(
    'key saved, test mode on', r[0] == 200 and r[1]['stripe']['mode'] == 'test' and r[1]['stripe']['test']['last4'] == 'good', r
)
check('notices set up once', len(H) == 1 and H[0]['url'] == BASE + '/pay/webhook.php')
check(
    'key and secret never shown',
    'goodgood' not in json.dumps(r) and H[0]['secret'] not in json.dumps(r) and 'goodgood' not in json.dumps(A('settings')),
)
check('checking made nothing', not d['customers'] and not d['invoices'])
S(url=BASE + '/moved', now='brand new pass')
check('moving the site is noticed', A('settings')[1]['stripe']['test']['moved'])
S(url=BASE, now='brand new pass')
check('and put right', not A('settings')[1]['stripe']['test']['moved'])
# --- the fee
check('no fee set, no fee asked', A('pay_ask', id=t, kind='fee', pid=pid())[0] == 409)
S(fee_amount='25', fee_label='Bench fee', fee_note='Covers the first hour.', invoice_footer='Alex Example trading as Fix It')
p = pid()
n = len(mails())
r = A('pay_ask', id=t, kind='fee', pid=p, lines=[{'d': 'x', 'p': 100}])
i = r[1]['items'][0]
inv = i['invoice']
v = fakes()['invoices'][inv]
check('fee asked for, page cannot change it', r[0] == 200 and i['amount'] == 2500 and i['state'] == 'open' and r[1]['emailed'], r)
check(
    'invoice is right',
    v['total'] == 2500
    and v['q']['currency'] == 'gbp'
    and v['q']['footer'] == 'Alex Example trading as Fix It'
    and v['q']['metadata'] == {'ort_ticket': t, 'ort_payment': p}
    and 'automatic_tax' not in v['q']
    and v['q']['days_until_due'] == '14',
    v['q'],
)
rec = lambda t: read('payments/' + t)['items']
link = lambda t, p: f"{BASE}/pay/?r={t}.{rec(t)[p]['token']}"
m = mails()[-1]
check(
    'test email goes only to the shop',
    len(mails()) == n + 1
    and m['to'] == 'shop@example.com'
    and m['subject'].startswith('[TEST]')
    and link(t, p) in m['text']
    and 'Covers the first hour.' in m['text'],
    m['text'],
)
check('link code not in the list', rec(t)[p]['token'] not in json.dumps(r))
check('customer details not kept with the payment', 'pay@example.com' not in json.dumps(read('payments/' + t)))
A('pay_ask', id=t, kind='fee', pid=p)
check('double tap makes one', len(fakes()['invoices']) == 1 and len(mails()) == n + 1)
check('a second fee refused', A('pay_ask', id=t, kind='fee', pid=pid())[0] == 409)
x = http(link(t, p))
check('link opens Stripe', x[0] == 303 and x[2]['Location'].startswith('https://invoice.stripe.com/'))
for bad in ['', t, t + '.' + '0' * 32, '../../x.' + 'a' * 32]:
    check(f'bad link {bad[:14]!r}', http(BASE + '/pay/?r=' + bad)[0] == 404)
# --- notices
check('forged notice refused', notice(inv, secret='whsec_no')[0] == 400)
check('changed notice refused', notice(inv, tamper=True)[0] == 400)
check('old notice refused', notice(inv, when=int(time.time()) - 400)[0] == 400)
check('live notice signed with the test secret refused', notice(inv, live=True, secret=H[0]['secret'])[0] == 400)
check('no signature refused', http(BASE + '/pay/webhook.php', b'{}')[0] == 400 and http(BASE + '/pay/webhook.php')[0] == 405)
notice(inv)
check('"paid" is not believed on its word', rec(t)[p]['state'] == 'open')
pi = pay_in_stripe(inv)
n = len(mails())
with ThreadPoolExecutor(6) as ex:
    rs = list(ex.map(lambda _: notice(inv)[0], range(6)))
check(
    'paid, shop told once though six notices came together',
    rs == [200] * 6 and rec(t)[p]['state'] == 'paid' and len(mails()) == n + 1 and '£25' in mails()[-1]['subject'],
    (rs, len(mails()) - n),
)
check('link says paid', 'has been paid' in http(link(t, p))[1]['raw'])
check('board shows it', [x['pay'] for x in A('list')[1]['tickets'] if x['id'] == t] == [[['£25 paid', True]]])
check(
    'cannot charge it again or cancel it',
    A('pay_ask', id=t, kind='fee', pid=pid())[0] == 409 and A('pay_cancel', id=t, pid=p)[1]['items'][0]['state'] == 'paid',
)
check('someone else\'s invoice ignored', notice('in_other')[1]['raw'] == 'not one of ours')
fakes(charge={'id': 'ch_' + inv, 'payment_intent': pi, 'amount_refunded': 2500, 'disputed': False})
notice(kind='charge.refunded', obj={'object': 'charge', 'payment_intent': pi})
check('refund shows', A('pay_list', id=t)[1]['items'][0]['refunded'] == 2500 and 'refunded' in http(link(t, p))[1]['raw'])
fakes(charge={'id': 'ch_' + inv, 'payment_intent': pi, 'amount_refunded': 0, 'disputed': True})
n = len(mails())
[notice(kind='charge.dispute.created', obj={'object': 'dispute', 'payment_intent': pi}) for _ in range(2)]
check('dispute told once', len(mails()) == n + 1 and 'disputed' in mails()[-1]['subject'])
# --- bills
L = [{'d': 'Labour', 'p': 9000}, {'d': 'Chip x2', 'p': 3150}, {'d': 'Less fee', 'p': -2500}]
t2 = new('Jo <b>', 'jo2@example.com')
for l in [
    [],
    [{'d': '', 'p': 500}],
    [{'d': 'a', 'p': '5'}],
    [{'d': 'a', 'p': 150.5}],
    [{'d': 'a', 'p': 50}],
    [{'d': 'a', 'p': -500}],
    [{'d': 'a', 'p': 9999999}, {'d': 'b', 'p': 9999999}],
    [{'d': 'a', 'p': 100}] * 21,
    ['x'],
]:
    check(f'bill refused: {str(l)[:30]}', A('pay_ask', id=t2, kind='bill', pid=pid(), lines=l)[0] == 409)
p = pid()
r = A('pay_ask', id=t2, kind='bill', pid=p, lines=L)
v = fakes()['invoices'][rec(t2)[p]['invoice']]
check('bill has every line', r[0] == 200 and v['total'] == 9650 and v['lines'] == [[x['d'], x['p']] for x in L])
check('one at a time', A('pay_ask', id=t2, kind='bill', pid=pid(), lines=L)[0] == 409)
A('archive', id=t2, on=True)
check('a ticket with a payment waiting cannot be deleted', A('destroy', id=t2)[0] == 409)
r = A('pay_cancel', id=t2, pid=p)
check(
    'cancelled in Stripe too',
    r[1]['items'][0]['state'] == 'void' and fakes()['invoices'][v['id']]['status'] == 'void' and http(link(t2, p))[0] == 410,
)
for what, f in [
    ('error on the invoice', ['POST', '/v1/invoices$', '500']),
    ('answer lost on the customer', ['POST', '/customers$', 'drop']),
    ('answer lost on the invoice', ['POST', '/v1/invoices$', 'drop']),
    ('answer lost on a line', ['POST', '/invoiceitems$', 'drop']),
    ('line refused', ['POST', '/invoiceitems$', 'card']),
    ('answer lost at the end', ['POST', '/finalize$', 'drop']),
    ('refused at the end', ['POST', '/finalize$', 'card']),
]:
    t3 = new('Al', 'al@example.com')
    p = pid()
    before = fakes()
    n = len(mails())
    fakes(fail=[f])
    r = A('pay_ask', id=t3, kind='bill', pid=p, lines=L)
    st = A('pay_list', id=t3)[1]['items'][0]
    a = r[0] == 409 and st['state'] == 'making' and st['error'] and len(mails()) == n
    r2 = A('pay_retry', id=t3, pid=p)
    d = fakes()
    made = [v for k, v in d['invoices'].items() if k not in before['invoices'] and v['status'] == 'open']
    check(
        f'{what}: nothing sent, then finished once',
        a
        and r2[0] == 200
        and len(made) == 1
        and made[0]['total'] == 9650
        and len(made[0]['lines']) == 3
        and len(mails()) == n + 1
        and len(d['customers']) == len(before['customers']) + 1,
        (a, r2),
    )
S(currency='sek')
t4 = new(mail='s@example.com')
check(
    'each currency has its own least amount', A('pay_ask', id=t4, kind='bill', pid=pid(), lines=[{'d': 'x', 'p': 300}])[0] == 409
)
p = pid()
r = A('pay_ask', id=t4, kind='bill', pid=p, lines=[{'d': 'x', 'p': 50000}])
check(
    'another currency works',
    r[0] == 200 and fakes()['invoices'][rec(t4)[p]['invoice']]['currency'] == 'sek' and 'SEK 500' in mails()[-1]['text'],
)
S(currency='dzd')
t7 = new(name='Dina', mail='dina@example.com')
me.ask('save', {'id': t7, 'quote': '15000'})
r = me.ask('move', {'id': t7, 'stage': 'quote_sent', 'email': True})
q = opened(Browser('/', '203.0.113.78'), t7, 'dina@example.com')[1]['view']['quote']
low = A('pay_ask', id=t7, kind='bill', pid=pid(), lines=[{'d': 'x', 'p': 19900}])
p7 = pid()
ok = A('pay_ask', id=t7, kind='bill', pid=p7, lines=[{'d': 'x', 'p': 1500000}])
check(
    'a card payment in dinars: DZD 199 is too little, DZD 15,000 goes to Stripe as dzd',
    low[0] == 409
    and 'DZD 200' in low[1]['error']
    and ok[0] == 200
    and fakes()['invoices'][rec(t7)[p7]['invoice']]['currency'] == 'dzd'
    and 'DZD 15,000' in mails()[-1]['text'],
    (low, ok[0]),
)
me.ask('move', {'id': t7, 'stage': 'diagnosing'})
r = me.ask('move', {'id': t7, 'stage': 'quote_sent', 'email': True})
check(
    'a shop in Algerian dinars: the quote email, the customer page and the staff page all say DZD',
    r[0] == 200
    and 'DZD 15,000' in mails()[-1]['text']
    and '£' not in mails()[-1]['text']
    and q['shown'] == 'DZD 15,000'
    and me.boot()['symbol'].strip() == 'DZD',
    (r[0], mails()[-1]['text'][-300:], q, me.boot()['symbol']),
)
S(currency='usd')
t5 = new(name='Uma', mail='uma@example.com')
me.ask('save', {'id': t5, 'quote': '150'})
r = me.ask('move', {'id': t5, 'stage': 'quote_sent', 'email': True})
us = Browser('/', '203.0.113.77')
q = opened(us, t5, 'uma@example.com')[1]['view']['quote']
check(
    'a shop in dollars: the quote email, the customer page and the staff page all say $',
    r[0] == 200
    and '$150' in mails()[-1]['text']
    and '£' not in mails()[-1]['text']
    and q['shown'] == '$150'
    and me.boot()['symbol'] == '$',
    (r[0], mails()[-1]['text'][-300:], q),
)
S(currency='gbp')
check('and old requests keep it', A('pay_list', id=t4)[1]['items'][0]['symbol'] == 'SEK ')
src = open('../repairs/lib/pay.php').read()
fakes(set=['invoices', rec(t4)[p]['invoice'], {}])
# --- the safety net
t5 = new(mail='net@example.com')
p5 = pid()
A('pay_ask', id=t5, kind='fee', pid=p5)
pay_in_stripe(rec(t5)[p5]['invoice'])
n = len(mails())
http(link(t5, p5))
check('customer re-opening the link does not swallow the news', rec(t5)[p5]['state'] == 'paid' and len(mails()) == n)
j = read('payments/' + t5)
j['items'][p5].update(checked=0, state='open')
json.dump(j, open(f'{DATA}/payments/{t5}.json', 'w'))
json.dump({'ts': 0}, open(DATA + '/sweep.json', 'w'))
A('pay_sweep')
check('payment found with no notice, told once', rec(t5)[p5]['told'] and len(mails()) == n + 1)
A('pay_sweep')
check('checks at most once a minute', len(mails()) == n + 1)
fakes(fail=[['GET', '/v1/invoices/', '500']])
check('Stripe down: asks for the notice again', notice(rec(t5)[p5]['invoice'])[0] == 500)
t6 = new(mail='d@example.com')
p6 = pid()
A('pay_ask', id=t6, kind='fee', pid=p6)
fakes(fail=[['GET', '/v1/invoices/', '500']])
x = http(link(t6, p6))
check('Stripe down: says nothing was charged', x[0] == 503 and 'Nothing has been charged' in x[1]['raw'])
fakes(mailfail='mailbox gone')
t7 = new(mail='m@example.com')
p7 = pid()
r = A('pay_ask', id=t7, kind='fee', pid=p7)
check('failed email is owned up to', r[0] == 200 and r[1]['emailed'] is False and r[1]['items'][0]['emailed'] == 0)
r = A('note', id=t7, text='hi', reply=True)
check(
    'on messages too', r[1]['ticket']['history'][-1]['emailed'] is False and 'mailbox gone' in A('settings')[1]['mail']['error']
)
fakes(mailfail='')
check('and can be sent again', A('pay_email', id=t7, pid=p7)[1]['emailed'])
# --- paid some other way, and marked as paid in Stripe by hand
t9 = new(mail='cash@example.com')
p9 = pid()
A('pay_ask', id=t9, kind='fee', pid=p9)
fakes(set=['invoices', rec(t9)[p9]['invoice'], {'status': 'paid', 'payments': []}])
notice(rec(t9)[p9]['invoice'])
check('marked as paid by hand in Stripe', A('pay_list', id=t9)[1]['items'][0]['state'] == 'paid')
# --- live
cu = Browser('/')
opened(cu, t6, 'd@example.com')
check('customers never see tests', cu.ask('me')[1]['view']['payments'] == [])
A('pay_key', now='brand new pass', which='live', key=fake_key('rk', 'live', 'goodgoodgoodgood'))
check('saving a live key does not switch it on', A('settings')[1]['stripe']['mode'] == 'test')
A('pay_mode', mode='live')
check('tests vanish once live', A('pay_list', id=t6)[1]['items'] == [])
p = pid()
A('pay_ask', id=t6, kind='fee', pid=p)
m = mails()[-1]
check(
    'live email goes to the customer',
    m['to'] == 'd@example.com'
    and 'TEST' not in m['raw'] + m['subject'] + m['text']
    and m['head']['Reply-To'] == 'shop@example.com',
)
P = cu.ask('me')[1]['view']['payments']
check('customer can pay', P[0]['state'] == 'open' and http(BASE + '/' + P[0]['url'])[0] == 303, P)
pay_in_stripe(rec(t6)[p]['invoice'])
notice(rec(t6)[p]['invoice'], live=True)
check('live payment recorded', cu.ask('me')[1]['view']['payments'][0]['state'] == 'paid')
A('pay_key_remove', which='live')
s = A('settings')[1]['stripe']
check(
    'removing the key switches off and stops notices',
    s['mode'] == 'off' and not [w for w in fakes()['hooks'].values() if w['live']],
)
g = fakes()['log']
check(
    'every write is safe to repeat',
    all(l[3] for l in g if l[0] == 'POST' and 'webhook_endpoints' not in l[1] and 'ortcheck' not in l[1]),
)
check('API version fixed', all(l[4] == '2026-12-16.endive' for l in g))

# --- lots of tickets, and the log ------------------------------------------
big = read('tickets/' + t)
N = 2000
for k in range(N):
    i = 'BIG-' + ''.join('ABCDEFGHJKMNPQRSTUVWXYZ23456789'[(k // 31**e) % 31] for e in range(6))
    json.dump({**big, 'id': i}, open(f'{DATA}/tickets/{i}.json', 'w'))
s = time.time()
r = me.ask('list')
s = time.time() - s
check(f'{len(r[1]["tickets"])} tickets listed in {s:.2f}s', len(r[1]['tickets']) > N and s < 3)
me.ask('logout', {})
check('logged out', me.ask('list')[0] == 401)
# ============ languages ============
page = lambda path, **h: Browser(path, '203.0.113.90').go(headers=h)[1]['raw']
check('pages say they are in English', '<html lang="en" dir="ltr"' in page('/') and 'assets/lang/' not in page('/'))
me = Browser('/staff/', '203.0.113.92')
me.login('alex', 'brand new pass')
S = lambda **k: me.ask('settings_save', k)
names = me.ask('settings', {})[1]['languages']
check(
    'Settings offers the languages',
    names == {'en': 'English', 'ar': 'العربية', 'de': 'Deutsch', 'es': 'Español', 'fr': 'Français'},
    names,
)
check('a language the app does not have is refused', S(language='xx')[0] == 400 and S(language='../x')[0] == 400)
was = read('settings')
r = S(language='es')
now = read('settings')
english = {
    'labels': {
        'received': 'Received',
        'diagnosing': 'Diagnosing',
        'quote_sent': 'Quote sent',
        'awaiting_parts': 'Awaiting parts',
        'in_progress': 'In progress',
        'ready': 'Ready',
        'completed': 'Completed',
        'cancelled': 'Cancelled',
    },
    'devices': ['Phone', 'Tablet', 'Laptop', 'Desktop PC', 'Graphics card', 'Games console', 'Something else'],
    'returns': ['I will collect it', 'Send it back to me'],
    'fee_label': 'Diagnostic fee',
}
spanish = {
    'labels': {
        'received': 'Recibido',
        'diagnosing': 'En diagnóstico',
        'quote_sent': 'Presupuesto enviado',
        'awaiting_parts': 'Esperando piezas',
        'in_progress': 'En curso',
        'ready': 'Listo',
        'completed': 'Completado',
        'cancelled': 'Cancelado',
    },
    'devices': ['Teléfono', 'Tableta', 'Portátil', 'PC de sobremesa', 'Tarjeta gráfica', 'Videoconsola', 'Otra cosa'],
    'returns': ['Lo recogeré yo', 'Enviádmelo de vuelta'],
    'fee_label': 'Tarifa de diagnóstico',
}
untouched = [k for k in english if was.get(k, english[k]) == english[k]]
check(
    'changing to Spanish turns the lists the shop never changed Spanish too',
    r[0] == 200 and untouched and all(now[k] == spanish[k] for k in untouched),
    (untouched, {k: now.get(k) for k in untouched}),
)
check(
    'and leaves a list the shop had changed',
    all(now.get(k) == was.get(k) for k in english if k not in untouched),
    [k for k in english if k not in untouched],
)
h = page('/')
check(
    'the customer page is Spanish and loads the Spanish wording',
    '<html lang="es" dir="ltr"' in h and 'assets/lang/es.js?v=' in h and 'Mi reparación |' in h,
)
r = Browser('/', '203.0.113.91').ask('open', {'number': 'FIX-AAAAAA', 'email': 'nobody@example.com'}, code='1')
check('errors come in Spanish', r[0] == 404 and r[1]['error'].startswith('Esos datos no coinciden'), r)
t6 = new(name='Eva', mail='eva@example.com')
me.ask('save', {'id': t6, 'quote': '80'})
n = len(mails())
me.ask('move', {'id': t6, 'stage': 'quote_sent', 'email': True})
m = mails()[-1]
check(
    'and so do emails to the customer',
    len(mails()) == n + 1
    and 'Hola Eva:' in m['text']
    and 'está ahora en: ' + now['labels']['quote_sent'] in m['text']
    and 'Tu presupuesto: £80' in m['text']
    and m['subject'].startswith('Tu reparación '),
    m,
)
check('the history is written in Spanish', me.ask('get', query='&id=' + t6)[1]['ticket']['history'][0]['text'] == 'Ticket creado')
S(language='ar')
h = page('/')
check('Arabic pages read right to left', '<html lang="ar" dir="rtl"' in h and 'assets/lang/ar.js?v=' in h)
S(language='en')
now = read('settings')
check('back to English, lists and all', all(now[k] == english[k] for k in untouched) and '<html lang="en"' in page('/'))
exec(open('test_languages.py').read().replace('failed', 'lang_failed'))
check('every language file is complete', lang_failed == 0)

log = re.sub(r'.*POST Content-Length of.*\n', '', open(DIR + '/php.log').read()) if os.path.exists(DIR + '/php.log') else ''
check(
    'no PHP errors, and no keys in the log',
    not re.search(r'PHP (Fatal|Warning|Deprecated|Notice|Parse)|TypeError|[rs]k_(test|live)|whsec|Undefined', log),
    log[-1500:],
)
print('\nfailed:', client.failed)
raise SystemExit(client.failed > 0)
