"""Helpers shared by the tests."""

import base64, email, email.policy, hashlib, hmac, json, os, struct, time, urllib.error, urllib.request, uuid

BASE = os.environ.get('ORT_BASE', 'http://127.0.0.1:8095')
FAKES = 'http://127.0.0.1:8096'
DIR = os.environ.get('ORT_TEST', '/tmp/ort-test')
DATA = os.environ.get('ORT_DATA', DIR + '/data')
failed = 0


def check(name, ok, info=''):
    global failed
    failed += not ok
    print(('ok    ' if ok else 'FAIL  ') + name + ('' if ok else '   -> ' + str(info)[:700]))


def fake_key(kind, mode, name):
    """A made-up Stripe key. Put together here so that no file in the project looks as if it holds a real one."""
    return '_'.join([kind, mode, name])


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a):
        return None


opener = urllib.request.build_opener(NoRedirect)


def http(url, data=None, headers=None, method=None):
    try:
        r = opener.open(urllib.request.Request(url, data=data, headers=headers or {}, method=method), timeout=60)
        code = r.status
    except urllib.error.HTTPError as e:
        r, code = e, e.code
    raw = r.read()
    try:
        j = json.loads(raw)
    except Exception:
        j = {'raw': raw.decode('utf-8', 'replace'), 'bytes': raw}
    return code, j, r.headers


class Browser:
    """Somebody's browser: keeps cookies and sends the code their changes need."""

    def __init__(self, page, ip=None):
        self.page, self.jar, self.code, self.ip = page, {}, '1', ip

    def go(self, url='', data=None, headers=None):
        h = dict(headers or {})
        if self.jar:
            h['Cookie'] = '; '.join(f'{k}={v}' for k, v in self.jar.items())
        if self.ip:
            h['CF-Connecting-IP'] = self.ip
        code, j, hd = http(BASE + self.page + url, data, h)
        for c in hd.get_all('Set-Cookie') or []:
            k, v = c.split(';')[0].split('=', 1)
            self.last_cookie = c
            if v and v != 'deleted':
                self.jar[k] = urllib.request.unquote(v) if '%' in v else v
            else:
                self.jar.pop(k, None)
        return code, j, hd

    def ask(self, api, body=None, query='', code=None):
        if body is None:
            return self.go(f'index.php?api={api}{query}')[:2]
        return self.go(
            f'index.php?api={api}{query}',
            json.dumps(body).encode(),
            {'Content-Type': 'application/json', 'X-ORT': code or self.code},
        )[:2]

    def upload(self, api, content, name='photo.jpg', **fields):
        b = uuid.uuid4().hex
        out = b''
        for k, v in fields.items():
            out += f'--{b}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode()
        out += (
            f'--{b}\r\nContent-Disposition: form-data; name="file"; filename="{name}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode()
            + content
            + f'\r\n--{b}--\r\n'.encode()
        )
        return self.go(f'index.php?api={api}', out, {'Content-Type': 'multipart/form-data; boundary=' + b, 'X-ORT': self.code})[
            :2
        ]

    def boot(self):
        import html, re

        return json.loads(html.unescape(re.search(r'data-boot="([^"]*)"', self.go()[1]['raw'])[1]))

    def login(self, name, password, code=''):
        r = self.ask('login', {'name': name, 'pass': password, 'code': code}, code='1')
        if r[0] == 200:
            self.code = self.boot()['csrf']
        return r


def fakes(**c):
    return http(FAKES + '/_', json.dumps(c).encode(), {'Content-Type': 'application/json'}, 'POST')[1]


def mails():
    out = []
    for m in fakes()['mail']:
        if 'raw' in m:
            e = email.message_from_string(m['raw'], policy=email.policy.default)
            out.append(
                {
                    'to': m['to'],
                    'subject': str(e['Subject']),
                    'text': e.get_body().get_content().replace('\r\n', '\n'),
                    'head': e,
                    'raw': m['raw'],
                }
            )
    return out


def read(name):
    return json.load(open(f'{DATA}/{name}.json'))


def pid():
    return uuid.uuid4().hex[:16]


def totp(secret, step=None):
    d = hmac.new(
        base64.b32decode(secret), struct.pack('>Q', int(time.time() // 30) if step is None else step), hashlib.sha1
    ).digest()
    o = d[19] & 15
    return f"{(struct.unpack('>I', d[o:o + 4])[0] & 0x7fffffff) % 1000000:06d}"


def jpeg(w=1200, h=900):
    """A real photo-sized picture, made with whatever is to hand."""
    try:
        from PIL import Image
        import io

        b = io.BytesIO()
        Image.effect_noise((w, h), 60).convert('RGB').save(b, 'JPEG')
        return b.getvalue()
    except ImportError:
        return base64.b64decode(
            '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA='
        )


def notice(invoice='', kind='invoice.paid', live=False, secret=None, when=None, obj=None, tamper=False):
    hooks = [w for w in fakes()['hooks'].values() if w['live'] == live]
    secret = secret or (hooks[0]['secret'] if hooks else 'x')
    raw = json.dumps(
        {
            'id': 'evt_1',
            'type': kind,
            'livemode': live,
            'data': {'object': obj or {'object': 'invoice', 'id': invoice, 'status': 'paid'}},
        }
    )
    t = when or int(time.time())
    sig = hmac.new(secret.encode(), f'{t}.{raw}'.encode(), hashlib.sha256).hexdigest()
    if tamper:
        raw = raw.replace('evt_1', 'evt_2')
    return http(BASE + '/pay/webhook.php', raw.encode(), {'Stripe-Signature': f't={t},v1=00,v1={sig}'})[:2]


def pay_in_stripe(invoice, charge=True):
    v = fakes()['invoices'][invoice]
    p = v['payments']
    p[0]['status'] = 'paid'
    intent = p[0]['payment']['payment_intent']
    fakes(set=['invoices', invoice, {'status': 'paid', 'payments': p, 'status_transitions': {'paid_at': int(time.time())}}])
    if charge:
        fakes(charge={'id': 'ch_' + invoice, 'payment_intent': intent, 'amount_refunded': 0, 'disputed': False})
    return intent
