"""Attacks that once worked, or were tried in a security review, on a clean install."""

import glob, re, socketserver, ssl, statistics, struct, subprocess, threading, zlib
from concurrent.futures import ThreadPoolExecutor
from client import *
import client

start = {
    'code': 'open-sesame-123',
    'shop': 'S',
    'email': 'shop@example.com',
    'currency': 'gbp',
    'name': 'alex',
    'pass': 'correct horse',
}
# --- guessing the setup code
rs = [Browser('/setup/').ask('go', {**start, 'code': f'guess-number-{i}', 'data': DATA})[0] for i in range(31)]
r = Browser('/setup/').ask('go', {**start, 'data': DATA, 'url': BASE, 'timezone': 'UTC'})
check('30 wrong setup codes an hour, then even the right one must wait', rs == [403] * 30 + [429] and r[0] == 429, rs[-3:])
for f in glob.glob(DIR + '/ort-setup-*'):
    os.remove(f)
Browser('/setup/').ask('go', {**start, 'data': DATA, 'url': BASE, 'timezone': 'UTC'})
time.sleep(2.2)
me = Browser('/staff/')
me.login('alex', 'correct horse')
S = lambda **k: me.ask('settings_save', k)
S(
    mail_how='smtp',
    mail_host='localhost',
    mail_port=8097,
    mail_user='user',
    mail_pass='pass',
    proxy='cloudflare',
    request_on=True,
    returns='',
)


# --- finding login names by how long an answer takes
def timed(name, n):
    b = Browser('/staff/', f'198.51.{n}.1')
    s = time.time()
    b.login(name, 'wrong wrong')
    return time.time() - s


real = statistics.median(timed('alex', i) for i in range(25)) * 1000
fake = statistics.median(timed(f'nobody{i}', i + 100) for i in range(25)) * 1000
check(f'a real login name answers as slowly as a made-up one ({real:.0f} and {fake:.0f} ms)', 0.6 < real / fake < 1.6)

# --- a borrowed login, without the password
key1 = me.ask('totp_new', {})[1]['key']
check('cannot turn on two-step without the password', me.ask('totp_on', {'key': key1, 'code': totp(key1)})[0] == 403)
check('can with it', me.ask('totp_on', {'key': key1, 'code': totp(key1), 'now': 'correct horse'})[0] == 200)
key2 = me.ask('totp_new', {})[1]['key']
check('cannot swap it for another', me.ask('totp_on', {'key': key2, 'code': totp(key2), 'now': 'correct horse'})[0] == 409)
check('cannot turn it off without the password', me.ask('totp_off', {'now': 'x'})[0] == 403)

# --- guessing codes when the password is known
rs = [Browser('/staff/', f'198.18.{i}.1').login('alex', 'correct horse', '000000')[0] for i in range(14)]
check('only ten codes an hour can be guessed, from anywhere', rs == [403] * 10 + [429] * 4, rs)
me.ask('totp_off', {'now': 'correct horse'})

# --- a login that has just been removed
back = 0
for n in range(15):
    me.ask('user_add', {'name': f'bo{n}', 'pass': 'long enough 1', 'now': 'correct horse'})
    bo = Browser('/staff/', f'203.0.113.{n}')
    bo.login(f'bo{n}', 'long enough 1')
    with ThreadPoolExecutor(2) as ex:
        f = ex.submit(bo.ask, 'my_password', {'now': 'long enough 1', 'new': 'i am still here'})
        time.sleep(0.02 + 0.012 * n)
        me.ask('user_remove', {'name': f'bo{n}'})
        f.result()
    back += f'bo{n}' in read('users')
check('cannot come back by changing the password at the same moment', back == 0, back)

# --- a stolen cookie
f = max(glob.glob(DATA + '/sessions/*'), key=os.path.getmtime)
mine = [x for x in glob.glob(DATA + '/sessions/*') if json.load(open(x))['user'] == 'alex']
for x in mine:
    d = json.load(open(x))
    json.dump({**d, 'started': int(time.time()) - 91 * 86400}, open(x, 'w'))
check('stops working after three months, even if used every day', me.ask('list')[0] == 401)
me.login('alex', 'correct horse')

# --- shutting the request form for everybody
S(turnstile_site='site', turnstile_secret='ts-secret')
made = Browser('/request/').boot()['made']
time.sleep(3)
form = {'name': 'x', 'email': 'x@example.com', 'type': 'Phone', 'model': 'x', 'fault': 'x', 'website': '', 'made': made}
junk = [Browser('/request/', f'192.0.2.{i // 5 + 1}').ask('send', {**form, 'check': 'no'})[0] for i in range(102)]
r = Browser('/request/', '203.0.113.200').ask('send', {**form, 'check': 'pass-request-real1'})
check('junk that fails the spam check does not use up the daily limit', set(junk) == {403} and r[0] == 200, (set(junk), r))
S(turnstile_site='')


# --- slowing the site down
def look():
    s = time.time()
    Browser('/', '203.0.113.77').ask('open', {'number': 'x', 'email': 'x'}, code='1')
    return time.time() - s


look()
f = glob.glob(DATA + '/limits/open-*.json')[0]
until = f.rsplit('-', 1)[1]
for shard in range(256):
    codes = {f'{shard:02x}' + hashlib.sha256(f'{shard}-{i}'.encode()).hexdigest()[:18]: 1 for i in range(1200)}
    json.dump(codes, open(f'{DATA}/limits/open-{shard:02x}-{until}', 'w'))
took = statistics.median(look() for _ in range(7)) * 1000
check(f'300,000 addresses at once do not slow the limits down ({took:.0f} ms)', took < 40)
big = b'{"a":[' + b'[],' * 6_000_000 + b'0]}'
r = http(BASE + '/staff/index.php?api=login', big, {'Content-Type': 'application/json', 'X-ORT': '1'})
check('a huge request is turned away', r[0] == 413, r[:2])
r = Browser('/', '2001:db8:5:100::1')
rs = [r.ask('open', {'number': 'x', 'email': 'x'}, code='1')[0] for _ in range(21)]
r.ip = '2001:db8:5:1ff::1'
check(
    'one IPv6 connection counts as one visitor',
    rs[-1] == 429 and r.ask('open', {'number': 'x', 'email': 'x'}, code='1')[0] == 429,
)

# --- a small picture that unpacks to a huge one
chunk = lambda t, d: struct.pack('>I', len(d)) + t + d + struct.pack('>I', zlib.crc32(t + d))
z = zlib.compressobj(9)
rows = b''.join(z.compress(b'\0' + b'\x40' * 42000) for _ in range(14000)) + z.flush()
head = struct.pack('>IIBBBBB', 14000, 14000, 8, 2, 0, 0, 0)
bomb = b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', head) + chunk(b'IDAT', rows) + chunk(b'IEND', b'')
t = me.ask('create', {'name': 'x', 'email': 'pic@example.com'})[1]['ticket']['id']
r = me.upload('upload', bomb, 'bomb.png', id=t)
check(
    f'a {len(bomb) // 1024} KB picture of 14000 x 14000 is stored but never opened',
    r[0] == 200 and not r[1]['ticket']['files'][0]['thumb'],
    r,
)

# --- filling up a repair
cu = Browser('/', '203.0.113.50')
cu.code = cu.ask('open', {'number': t, 'email': 'pic@example.com'}, code='1')[1]['code']
check('messages are limited', [cu.ask('message', {'text': 'x'})[0] for _ in range(21)] == [200] * 20 + [429])


# --- somebody between the app and its mail server, before encryption starts
class Between(socketserver.StreamRequestHandler):
    def handle(self):
        say = lambda s: (self.wfile.write(s.encode()), self.wfile.flush())
        say('220 x\r\n')
        self.rfile.readline()
        say('250-x\r\n250 STARTTLS\r\n')
        self.rfile.readline()
        say('220 go\r\n250 added by somebody else\r\n')
        time.sleep(0.5)


socketserver.TCPServer.allow_reuse_address = True
v = socketserver.ThreadingTCPServer(('127.0.0.1', 8101), Between)
threading.Thread(target=v.serve_forever, daemon=True).start()
S(mail_port=8101)
r = me.ask('mail_test', {})
check('answers slipped in before encryption are noticed', r[0] == 502 and 'interfered' in r[1]['error'], r)
v.shutdown()


# --- an email address that carries commands for the mail server
evil = '"a\\\nRSET\\\nNOOP\\\n"@example.com'
made = Browser('/request/').boot()['made']
time.sleep(3)
r = Browser('/request/', '203.0.113.201').ask('send', {**form, 'email': evil, 'made': made})
check('an address with line breaks hidden in it is refused on the request form', r[0] == 400, r)
check('and on a ticket', me.ask('save', {'id': t, 'email': evil})[0] == 400)
check("ordinary odd addresses still work", me.ask('save', {'id': t, 'email': "o'neil+fix@example.co.uk"})[0] == 200)

# --- a borrowed login again: things that would outlast it
r = me.ask('settings_save', {'mail_host': '127.0.0.1'})
check('cannot point the saved email password at another server', r[0] == 403 and read('settings')['mail_host'] == 'localhost', r)
check('cannot change where links in emails go', S(url='https://evil.example')[0] == 403 and read('settings')['url'] == BASE)
check('cannot change where alerts go', S(shop_email='evil@example.com')[0] == 403)
check('can with the password', me.ask('settings_save', {'shop_email': 'shop2@example.com', 'now': 'correct horse'})[0] == 200)
r = me.ask('pay_key', {'which': 'test', 'key': fake_key('rk', 'test', 'goodgoodgoodgood')})
check('cannot swap in a Stripe key', r[0] == 403 and not os.path.exists(DATA + '/stripe.json'), r)

# --- a picture just over the size that is opened
z = zlib.compressobj(1)
rows = b''.join(z.compress(b'\0' + b'\x40' * 19500) for _ in range(6500)) + z.flush()
head = struct.pack('>IIBBBBB', 6500, 6500, 8, 2, 0, 0, 0)
r = me.upload('upload', b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', head) + chunk(b'IDAT', rows) + chunk(b'IEND', b''), 'big.png', id=t)
check('a 42-megapixel picture is stored but not opened', r[0] == 200 and not r[1]['ticket']['files'][-1]['thumb'], r[0])

# --- locking the owner out by guessing at their name
rs = [Browser('/staff/', f'198.19.{i // 18}.1').login('alex', 'guess guess')[0] for i in range(108)]
check(
    'strangers are stopped after 100 guesses at one name',
    Browser('/staff/', '198.19.99.1').login('alex', 'correct horse')[0] == 429,
    rs[-3:],
)
check('but a browser that has logged in before still gets in', me.login('alex', 'correct horse')[0] == 200)


# ============ from the independent review ============
# --- a character PHP will not hash must not show which names exist
me.ask('user_add', {'name': 'nul', 'pass': 'long enough 1', 'now': 'correct horse'})
r1 = Browser('/staff/', '198.21.0.1').login('nobody-here', 'a\0b')
r2 = Browser('/staff/', '198.21.0.2').login('nul', 'a\0b')
check(
    'an odd password gets the same answer for a real name and a made-up one', r1[0] == r2[0] == 403 and r1[1] == r2[1], (r1, r2)
)

# --- who the visitor is
php = """require '%s/repairs/lib/boot.php';
foreach ([['::ffff:1.2.3.4', ''], ['::ffff:9.9.9.9', ''], ['8.8.8.8', '5.5.5.5'], ['173.245.48.5', '5.5.5.5'], ['2606:4700::1', '5.5.5.5'],
          ['127.0.0.1', '5.5.5.5'], ['104.32.0.1', '5.5.5.5'], ['2a06:98c8::1', '5.5.5.5']] as [$from, $says]) {
    $_SERVER['REMOTE_ADDR'] = $from; $_SERVER['HTTP_CF_CONNECTING_IP'] = $says; echo visitor(), ' ';
}""" % os.path.realpath('..')
out = subprocess.run(['php', '-r', php], env={**os.environ, 'ORT_CONFIG': DIR + '/config.php'}, capture_output=True, text=True)
check(
    'IPv4 visitors written the IPv6 way are told apart, and only Cloudflare is believed about who is visiting',
    out.stdout.split() == ['1.2.3.4', '9.9.9.9', '8.8.8.8', '5.5.5.5', '5.5.5.5', '5.5.5.5', '104.32.0.1', '2a0698c8000000'],
    out.stdout + out.stderr,
)

# --- a login made with the old password, finishing just after the password changed
me.ask('user_add', {'name': 'vic', 'pass': 'old password 1', 'now': 'correct horse'})
v1, v2 = Browser('/staff/', '198.21.1.1'), Browser('/staff/', '198.21.1.2')
v1.login('vic', 'old password 1')
v2.login('vic', 'old password 1')
was = read('users')['vic'].get('v', 0)
check(
    'changing the password keeps this device in',
    v1.ask('my_password', {'now': 'old password 1', 'new': 'new password 2'})[0] == 200 and v1.ask('list')[0] == 200,
)
late = 'ab' * 32
json.dump(
    {'user': 'vic', 'started': int(time.time()), 'v': was},
    open(f"{DATA}/sessions/{hashlib.sha256(late.encode()).hexdigest()}.json", 'w'),
)
for f in glob.glob(DATA + '/sessions/*.json'):
    os.chmod(f, 0o666)
v3 = Browser('/staff/', '198.21.1.3')
v3.jar['ort_staff'] = late
check('a login checked against the old password does not work', v3.ask('list')[0] == 401 and v2.ask('list')[0] == 401)

# --- the "known browser" pass must not outlive the password it was earned with
rs = [Browser('/staff/', f'198.22.{i // 18}.1').login('vic', 'guess guess')[0] for i in range(108)]
check(
    'after a password change the old pass no longer skips the limit on guesses',
    v2.login('vic', 'new password 2')[0] == 429,
    rs[-2:],
)
check('the browser that changed it still does', v1.login('vic', 'new password 2')[0] == 200)

# --- closing a repair ends every copy of the visit
cu = Browser('/', '203.0.113.60')
cu.code = cu.ask('open', {'number': t, 'email': "o'neil+fix@example.co.uk"}, code='1')[1]['code']
copy = dict(cu.jar)
check('the visit works', cu.ask('me')[1]['view'] is not None and cu.ask('leave', {})[0] == 200)
thief = Browser('/', '203.0.113.61')
thief.jar = copy
check('a copy of the cookie stops working when the customer presses Close', thief.ask('me')[1]['view'] is None)

# --- a stranger who knows a repair number cannot lock its owner out
rs = [
    Browser('/', f'203.0.114.{i // 13}').ask('open', {'number': t, 'email': 'wrong@example.com'}, code='1')[0] for i in range(39)
]
r = Browser('/', '203.0.113.62').ask('open', {'number': t, 'email': "o'neil+fix@example.co.uk"}, code='1')
check(
    '39 wrong guesses at one repair from three places, and its owner still gets in',
    set(rs) == {404} and r[0] == 200,
    (set(rs), r[0]),
)

# --- many photos at once
cu = Browser('/', '203.0.113.63')
cu.code = cu.ask('open', {'number': t, 'email': "o'neil+fix@example.co.uk"}, code='1')[1]['code']
small = jpeg(200, 150)
with ThreadPoolExecutor(8) as ex:
    rs = list(ex.map(lambda _: cu.upload('upload', small)[0], range(30)))
n = len([f for f in me.ask('get', query='&id=' + t)[1]['ticket']['files'] if f['from'] == 'customer'])
check(f'30 photos sent at once: {n} kept, the limit is 20', n == 20 and rs.count(200) == 20, rs)
check(
    'and no stray files are left behind',
    len([f for f in glob.glob(f'{DATA}/files/{t}/*') if not f.endswith('.thumb')])
    == len(me.ask('get', query='&id=' + t)[1]['ticket']['files']),
)

# --- the owner's way back in cannot be held shut
me.ask('user_add', {'name': 'res', 'pass': 'long enough 1', 'now': 'correct horse'})
rs = [
    Browser('/staff/', f'198.23.{i // 9}.1').ask('reset', {'code': 'x', 'name': 'res', 'pass': 'brand new pass'}, code='1')[0]
    for i in range(72)
]
open(DATA + '/reset-login.txt', 'w').write('a-long-reset-code-1')
os.chmod(DATA + '/reset-login.txt', 0o666)
r = Browser('/staff/', '198.23.99.1').ask(
    'reset', {'code': 'a-long-reset-code-1', 'name': 'res', 'pass': 'brand new pass'}, code='1'
)
check('72 junk reset attempts from eight places do not block the real one', set(rs) == {403} and r[0] == 200, (set(rs), r))

log = open(DIR + '/php.log').read() if os.path.exists(DIR + '/php.log') else ''
check('no PHP errors', not re.search(r'PHP (Fatal|Warning|Deprecated|Notice|Parse)|TypeError', log), log[-1200:])
print('\nfailed:', client.failed)
raise SystemExit(client.failed > 0)
