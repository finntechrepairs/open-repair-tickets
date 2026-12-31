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

log = open(DIR + '/php.log').read() if os.path.exists(DIR + '/php.log') else ''
check('no PHP errors', not re.search(r'PHP (Fatal|Warning|Deprecated|Notice|Parse)|TypeError', log), log[-1200:])
print('\nfailed:', client.failed)
raise SystemExit(client.failed > 0)
