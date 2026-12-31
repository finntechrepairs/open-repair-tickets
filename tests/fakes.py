"""Stand-ins for the outside services the app talks to, so tests need no accounts:
Stripe on :8096 (strict about what the real one is strict about), Cloudflare
Turnstile on the same port at /turnstile, and a mail server on :8097."""

import base64, json, os, re, secrets, socketserver, ssl, subprocess, threading, time, urllib.parse
from http.server import ThreadingHTTPServer, BaseHTTPRequestHandler

L = threading.Lock()
MIN = {'gbp': 30, 'eur': 50, 'usd': 50, 'sek': 300}
D = dict(mail=[], mailfail='', used=[], customers={}, invoices={}, charges={}, hooks={}, idem={}, log=[], fail=[], n=0)


def fake_key(kind, mode, name):
    """A made-up key. Put together here so that no file in the project looks as if it holds a real one."""
    return '_'.join([kind, mode, name])


PERMS = {
    fake_key('rk', 'test', 'goodgoodgoodgood'): 'all',
    fake_key('rk', 'live', 'goodgoodgoodgood'): 'all',
    fake_key('sk', 'test', 'goodgoodgoodgood'): 'all',
    fake_key('sk', 'live', 'goodgoodgoodgood'): 'all',
    fake_key('rk', 'test', 'nochargesnocharges'): 'nocharges',
}


def nid(p):
    D['n'] += 1
    return f"{p}_{D['n']:06d}{secrets.token_hex(4)}"


def flat(q):
    out = {}
    for k, v in urllib.parse.parse_qsl(q, keep_blank_values=True):
        ks = [k.split('[')[0]] + re.findall(r'\[([^\]]*)\]', k)
        d = out
        for a in ks[:-1]:
            d = d.setdefault(a, {})
        d[ks[-1]] = v
    return out


class H(BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'

    def log_message(s, *a):
        pass

    def send(s, c, o):
        b = json.dumps(o).encode()
        s.send_response(c)
        s.send_header('Content-Length', str(len(b)))
        s.send_header('Content-Type', 'application/json')
        s.end_headers()
        s.wfile.write(b)

    def err(s, c, m, code=''):
        s.send(c, {'error': {'type': 'invalid_request_error', 'code': code, 'message': m}})

    def do_GET(s):
        s.go('GET')

    def do_POST(s):
        s.go('POST')

    def do_DELETE(s):
        s.go('DELETE')

    def go(s, m):
        u = urllib.parse.urlparse(s.path)
        body = s.rfile.read(int(s.headers.get('Content-Length') or 0)).decode()
        p = u.path
        if p == '/_':  # test control
            c = json.loads(body or '{}')
            with L:
                if 'mailfail' in c:
                    D['mailfail'] = c['mailfail']
                if 'fail' in c:
                    D['fail'] = c['fail']
                if 'set' in c:
                    D[c['set'][0]][c['set'][1]].update(c['set'][2])
                if 'charge' in c:
                    D['charges'][c['charge']['id']] = c['charge']
                return s.send(200, json.loads(json.dumps(D)))
        if p == '/turnstile':
            q = flat(body)
            x = re.fullmatch(r'pass-(\w+)-(\w+)', q.get('response', ''))
            ok = bool(x) and q.get('secret') == 'ts-secret' and q['response'] not in D['used']
            D['used'].append(q.get('response'))
            return s.send(200, {'success': ok, 'action': x and x[1]})
        key = (s.headers.get('Authorization') or '')[7:]
        q = flat(body if m == 'POST' else u.query)
        idem = s.headers.get('Idempotency-Key')
        with L:
            D['log'].append([m, p, q, idem, s.headers.get('Stripe-Version'), key[:8]])
        if key not in PERMS:
            return s.err(401, 'Invalid API Key provided: ' + key[:12] + '****')
        if PERMS[key] == 'nocharges' and '/charges' in p:
            return s.err(403, 'The provided key does not have the required permissions')
        live = key[3:7] == 'live'
        with L:
            f = next((x for x in D['fail'] if x[0] == m and re.search(x[1], p)), None)
            if f:
                D['fail'].remove(f)
        if f and f[2] == '500':
            return s.send(500, {'error': {'type': 'api_error', 'message': 'An unknown error occurred'}})
        if f and f[2] == 'card':
            return s.err(400, 'That was refused')
        with L:
            if m == 'POST' and idem:
                sig = json.dumps([p, q], sort_keys=True)
                if idem in D['idem']:
                    o = D['idem'][idem]
                    if o[0] != sig:
                        return s.err(
                            400, 'Keys for idempotent requests can only be used with the same parameters', 'idempotency_error'
                        )
                    return s.send(200, o[1])
            c, o = s.do(m, p, q, live)
            if m == 'POST' and idem and c == 200:
                D['idem'][idem] = [sig, json.loads(json.dumps(o))]
        if f and f[2] == 'drop':
            time.sleep(0.2)
            s.close_connection = True
            s.connection.close()
            return  # it worked, but the answer was lost
        if f and f[2] == 'slow':
            time.sleep(1.5)
        s.send(c, o)

    def do(s, m, p, q, live):
        miss = (404, {'error': {'type': 'invalid_request_error', 'code': 'resource_missing', 'message': 'No such object'}})
        bad = lambda t: (400, {'error': {'type': 'invalid_request_error', 'message': t}})
        x = re.fullmatch(r'/v1/(\w+)(?:/(\w+))?(?:/(\w+))?', p)
        if not x:
            return miss
        r, i, a = x.groups()
        if r == 'customers':
            if i:
                return miss if i not in D['customers'] else (200, D['customers'][i])
            c = dict(id=nid('cus'), object='customer', livemode=live, **q)
            D['customers'][c['id']] = c
            return 200, c
        if r == 'invoices':
            if not i:
                if q.get('auto_advance') not in ('true', 'false') or q.get('customer') not in D['customers']:
                    return bad('bad invoice')
                v = dict(
                    id=nid('in'),
                    object='invoice',
                    livemode=live,
                    status='draft',
                    total=0,
                    currency=q['currency'],
                    lines=[],
                    number=None,
                    hosted_invoice_url=None,
                    metadata=q.get('metadata', {}),
                    status_transitions=dict(paid_at=None),
                    payments=[],
                    q=q,
                )
                D['invoices'][v['id']] = v
                return 200, v
            v = D['invoices'].get(i)
            if not v or v['livemode'] != live:
                return miss
            if m == 'DELETE':
                if v['status'] != 'draft':
                    return bad('only drafts')
                del D['invoices'][i]
                return 200, dict(id=i, deleted=True)
            if a == 'finalize':
                if v['status'] != 'draft':
                    return bad('This invoice is already finalized')
                if v['total'] < MIN.get(v['currency'], 30):
                    v.update(status='paid', number='TINY-1')
                    return 200, v  # what the real one does with tiny invoices
                v.update(
                    status='open',
                    number=f"TEST-{D['n']:04d}",
                    hosted_invoice_url='https://invoice.stripe.com/i/acct_x/' + i,
                    payments=[dict(status='open', payment=dict(type='payment_intent', payment_intent=nid('pi')))],
                )
                return 200, v
            if a == 'void':
                if v['status'] != 'open':
                    return bad('You can only void open invoices')
                v['status'] = 'void'
                return 200, v
            o = dict(v)
            if q.get('expand', {}).get('0') == 'payments':
                o['payments'] = dict(object='list', data=v['payments'])
            else:
                o.pop('payments')
            return 200, o
        if r == 'invoiceitems':
            v = D['invoices'].get(q.get('invoice'))
            if not v or v['status'] != 'draft' or not re.fullmatch(r'-?\d+', q.get('amount', '')):
                return bad('bad item')
            v['lines'].append([q['description'], int(q['amount'])])
            v['total'] += int(q['amount'])
            return 200, dict(id=nid('ii'), object='invoiceitem')
        if r == 'charges':
            return (
                miss
                if i
                else (
                    200,
                    dict(
                        object='list', data=[c for c in D['charges'].values() if c['payment_intent'] == q.get('payment_intent')]
                    ),
                )
            )
        if r == 'webhook_endpoints':
            if m == 'GET' and not i:
                return 200, dict(data=[{k: w[k] for k in ('id', 'url')} for w in D['hooks'].values() if w['live'] == live])
            if i:
                if i not in D['hooks']:
                    return miss
                if m == 'DELETE':
                    del D['hooks'][i]
                    return 200, dict(id=i, deleted=True)
            w = dict(
                id=nid('we'),
                url=q['url'],
                live=live,
                secret='whsec_' + secrets.token_hex(12),
                events=list(q['enabled_events'].values()),
                v=q['api_version'],
            )
            D['hooks'][w['id']] = w
            return 200, w
        return miss


class Mail(socketserver.StreamRequestHandler):
    """A small mail server: needs STARTTLS, then the login user/pass."""

    def handle(s):
        say = lambda t: (s.wfile.write((t + '\r\n').encode()), s.wfile.flush())
        say('220 test ESMTP')
        tls = auth = False
        frm = to = None
        while True:
            l = s.rfile.readline().decode('utf-8', 'replace').rstrip('\r\n')
            if not l:
                return
            c = l.split(' ')[0].upper()
            if c == 'EHLO':
                say('250-test\r\n250-SIZE 1000000\r\n' + ('250 AUTH PLAIN LOGIN' if tls else '250 STARTTLS'))
            elif c == 'STARTTLS':
                say('220 go')
                x = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
                x.load_cert_chain(CERT + '/cert.pem', CERT + '/key.pem')
                try:
                    s.request = x.wrap_socket(s.request, server_side=True)
                except (ssl.SSLError, OSError):
                    D['mail'].append({'tls_refused': True})
                    return
                s.rfile = s.request.makefile('rb')
                s.wfile = s.request.makefile('wb')
                tls = True
            elif c == 'AUTH':
                ok = tls and base64.b64decode(l.split(' ')[2]) == b'\0user\0pass'
                auth = ok
                say('235 ok' if ok else '535 5.7.8 Username and Password not accepted')
            elif not auth:
                say('530 log in first')
            elif c == 'MAIL':
                frm = l
                say('250 ok')
            elif c == 'RCPT':
                to = re.search('<(.*)>', l)[1]
                say('250 ok' if not D['mailfail'] else '550 ' + D['mailfail'])
            elif c == 'DATA':
                say('354 go')
                raw = b''
                while not raw.endswith(b'\r\n.\r\n'):
                    raw += s.rfile.readline()
                D['mail'].append({'to': to, 'from': frm, 'raw': raw[:-5].decode()})
                say('250 ok')
            elif c == 'QUIT':
                say('221 bye')
                return
            else:
                say('500 what')


class MailServer(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True


CERT = os.environ.get('ORT_CERT', '/tmp/ort-test')
if __name__ == '__main__':
    host = os.environ.get('ORT_FAKE_HOST', '127.0.0.1')
    threading.Thread(target=MailServer((host, 8097), Mail).serve_forever, daemon=True).start()
    ThreadingHTTPServer((host, 8096), H).serve_forever()
