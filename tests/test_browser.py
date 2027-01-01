"""Drives a clean install in a real browser, at phone and desktop sizes. Set ORT_SHOTS to a folder to keep pictures."""

from client import *
import datetime, glob, re, zoneinfo
import client, tempfile
from playwright.sync_api import sync_playwright

SHOTS = os.environ.get('ORT_SHOTS') or tempfile.mkdtemp()
problems = []
said = []


def fits(p, name):
    check(
        name + ': nothing runs off the screen',
        p.evaluate(
            "document.documentElement.scrollWidth <= innerWidth && [...document.querySelectorAll('.drawer *, .wrap *:not(.trap):not(.trap *), .center *')].every(e => { const r = e.getBoundingClientRect(); return !r.width || (r.right <= innerWidth + 1 && r.left >= -1) || e.closest('.days'); })"
        ),
        p.evaluate(
            "[...document.querySelectorAll('.drawer *, .wrap *, .center *')].filter(e => e.getBoundingClientRect().right > innerWidth + 1 && !e.closest('.days')).map(e => e.outerHTML.slice(0, 90)).slice(0, 4)"
        ),
    )


def shot(p, name):
    p.wait_for_timeout(250)
    p.screenshot(path=f'{SHOTS}/{name}.png')


def watch(p):
    p.on('pageerror', lambda e: problems.append(str(e)))
    p.on(
        'console',
        lambda m: (
            problems.append(m.text) if m.type == 'error' and 'status of 4' not in m.text and 'status of 5' not in m.text else None
        ),
    )
    p.on('dialog', lambda d: (said.append(d.message), d.accept()))


def fill(p, label, value, inside=''):
    p.locator(f'{inside} label.field', has=p.locator('span', has_text=label)).first.locator('input,textarea').fill(value)


def choose(p, label, value):
    p.locator('label.field', has=p.locator('span', has_text=label)).first.locator('select').select_option(value)


with sync_playwright() as pw:
    b = pw.chromium.launch()
    phone = dict(viewport={'width': 390, 'height': 844}, device_scale_factor=2, is_mobile=True, has_touch=True)
    desk = dict(viewport={'width': 1360, 'height': 860})
    c = b.new_context(**phone, timezone_id='Europe/Paris')
    p = c.new_page()
    watch(p)
    # --- setting up on a phone
    p.goto(BASE + '/')
    p.wait_for_selector('form')
    check('front page leads to setup', p.url.endswith('/setup/'))
    lang = p.locator('label.field', has=p.locator('span', has_text='Language')).first.locator('select')
    check(
        'setup offers five languages, starting in the browser\'s',
        lang.locator('option').count() == 5 and lang.input_value() == 'en',
    )
    lang.select_option('ar')
    p.wait_for_function('() => document.documentElement.lang === "ar" && document.documentElement.dir === "rtl"')
    p.wait_for_selector('form')
    check('choosing Arabic shows the setup page in Arabic, right to left', p.locator('h1').inner_text() == 'إعداد تذاكر الإصلاح')
    fits(p, 'setup in Arabic')
    shot(p, 'ar-setup')
    p.locator('select').first.select_option('en')
    p.wait_for_function('() => document.documentElement.lang === "en"')
    p.wait_for_selector('form')
    fits(p, 'setup')
    shot(p, 'setup')
    fill(p, 'Setup code', 'wrong')
    fill(p, 'Shop name', 'Example Repairs')
    fill(p, 'Shop email address', 'shop@example.com')
    fill(p, 'Your login name', 'alex')
    fill(p, 'Your password', 'correct horse')
    cur = p.locator('label.field', has=p.locator('span', has_text='Currency')).first.locator('select')
    check(
        'no currency is chosen to begin with, and there are 22', cur.input_value() == '' and cur.locator('option').count() == 23
    )
    p.click('text=Set up >> nth=-1')
    check(
        'setup waits until a currency is chosen',
        cur.evaluate('e => !e.validity.valid') and not os.path.exists(DATA + '/settings.json'),
    )
    choose(p, 'Currency', 'gbp')
    fill(p, 'Data folder', DATA)
    p.click('text=Set up >> nth=-1')
    p.wait_for_selector('.error:has-text("not the setup code")')
    check('wrong setup code explained', True)
    fill(p, 'Setup code', 'open-sesame-123')
    p.click('button:has-text("Set up")')
    p.wait_for_selector('text=Log in >> nth=0', timeout=15000)
    p.wait_for_url('**/staff/')
    check('time zone picked up', read('settings')['timezone'] == 'Europe/Paris')
    fits(p, 'log in')
    fill(p, 'Login name', 'alex')
    fill(p, 'Password', 'nope nope nope')
    p.click('button:has-text("Log in")')
    p.wait_for_selector('.error:has-text("not right")')
    fill(p, 'Password', 'correct horse')
    p.click('button:has-text("Log in")')
    p.wait_for_selector('text=No tickets yet')
    check('logged in, empty board explained', True)
    fits(p, 'empty board')
    api = Browser('/staff/')
    api.jar = {x['name']: x['value'] for x in c.cookies()}
    api.code = api.boot()['csrf']
    api.ask(
        'settings_save',
        {
            'mail_how': 'smtp',
            'mail_host': 'localhost',
            'mail_port': 8097,
            'mail_user': 'user',
            'mail_pass': 'pass',
            'request_on': True,
            'request_intro': 'We repair graphics cards, consoles and laptops. Most repairs take 5 to 10 working days.',
            'fee_amount': '20',
            'home_url': 'https://example.com',
            'privacy_url': 'https://example.com/privacy',
        },
    )
    p.reload()
    p.wait_for_selector('text=No tickets yet')
    # --- a ticket on a phone
    p.click('text=New ticket')
    p.wait_for_selector('.drawer')
    fill(p, 'Customer name', 'Sam Taylor')
    fill(p, 'Email', 'sam@example.com')
    choose(p, 'Device', 'Graphics card')
    fill(p, 'Make and model', 'RTX 3080 Founders Edition')
    fill(p, "What's wrong", 'No picture. Fans spin up, then the PC restarts.')
    fits(p, 'new ticket')
    p.click('text=Create ticket')
    p.wait_for_selector('legend:has-text("Messages and history")')
    T = p.evaluate("location.hash.slice(1)")
    check('made, and customer emailed', T.startswith('FIX-') and mails()[-1]['to'] == 'sam@example.com')
    fits(p, 'ticket')
    pp = '.add-part '
    p.fill(pp + 'input >> nth=0', 'Memory chip')
    p.fill(pp + 'input >> nth=1', '15.75')
    p.fill(pp + 'input >> nth=2', '2')
    p.click(pp + 'button')
    p.wait_for_selector('.part')
    check('part shows its total', '£31.50' in p.inner_text('.part'))
    fill(p, 'Labour', '90')
    fill(p, 'Price quoted', '150')
    p.click('text=Save amounts')
    p.wait_for_selector('text=Quoted £150')
    check('totals', '£121.50' in p.inner_text('.total >> nth=0') and 'Left over £28.50' in p.inner_text('.total >> nth=1'))
    check('panel keeps its place after a save', p.evaluate("document.querySelector('.panel-body').scrollTop") > 100)
    p.locator('.box', has_text='Parts and cost').scroll_into_view_if_needed()
    shot(p, 'phone-costs')
    p.evaluate("document.querySelector('.panel-body').scrollTop = 0")
    p.select_option('select[aria-label=Stage]', 'quote_sent')
    p.wait_for_selector('.ask')
    check('asks before telling the customer', 'price of £150' in p.inner_text('.ask'))
    p.fill('.ask textarea', 'One memory chip has failed and needs replacing.')
    fits(p, 'moving')
    shot(p, 'phone-move')
    p.click('text=Move and email them')
    p.wait_for_selector('.toast:has-text("Moved")')
    check('emailed with the price', '£150' in mails()[-1]['text'])
    with p.expect_file_chooser() as fc:
        p.click('.dropzone')
    fc.value.set_files([{'name': 'board.jpg', 'mimeType': 'image/jpeg', 'buffer': jpeg()}])
    p.wait_for_selector('.files img')
    p.wait_for_timeout(300)
    check('photo shows', p.evaluate("document.querySelector('.files img').naturalWidth") > 0)
    fits(p, 'ticket with photo')
    p.click('.x')
    p.wait_for_selector('.drawer', state='detached')
    fits(p, 'board')
    shot(p, 'phone-board')
    # --- the customer, on a phone
    cc = b.new_context(**phone)
    q = cc.new_page()
    watch(q)
    q.goto(BASE + '/?r=' + T)
    q.wait_for_selector('form')
    check('number filled in from the email link', q.input_value('input >> nth=0') == T)
    fits(q, 'customer log in')
    shot(q, 'customer-find')
    q.fill('input[type=email]', 'wrong@example.com')
    q.click('text=See my repair')
    q.wait_for_selector(".error:has-text(\"didn't match\")")
    q.fill('input[type=email]', 'Sam@example.com')
    q.click('text=See my repair')
    q.wait_for_selector('.steps')
    fits(q, 'customer repair')
    shot(q, 'customer-repair')
    check('stage marked for screen readers', q.inner_text('[aria-current=step]') == 'Quote sent')
    q.click('text=Approve')
    q.wait_for_selector('text=You approved the quote of £150')
    check('asks before approving', any('Approve this repair for £150' in s for s in said))
    q.fill('textarea[aria-label="Your message"]', 'Thanks!\n<img src=x onerror=alert(1)>')
    q.click('text=Send message')
    q.wait_for_selector('.said:has-text("onerror")')
    check('a customer\'s code is only text', q.locator('.said img').count() == 0)
    with q.expect_file_chooser() as fc:
        q.click('.dropzone')
    fc.value.set_files(
        [
            {'name': 'a.jpg', 'mimeType': 'image/jpeg', 'buffer': jpeg()},
            {'name': 'b.jpg', 'mimeType': 'image/jpeg', 'buffer': jpeg(800, 1100)},
        ]
    )
    q.wait_for_selector('.files figure >> nth=1')
    q.wait_for_selector('text=2 photos sent')
    fits(q, 'customer photos')
    q.reload()
    q.wait_for_selector('.steps')
    check('still open after a reload', True)
    q.click('text=Close')
    q.wait_for_selector('form')
    q.reload()
    q.wait_for_selector('form')
    check('closed for good', q.locator('.steps').count() == 0)
    q.goto(BASE + '/request/')
    q.wait_for_selector('form')
    fits(q, 'request form')
    shot(q, 'request')
    fill(q, 'Your name', 'Jo Patel')
    fill(q, 'Email address', 'jo@example.com')
    q.locator('select').first.select_option('Games console')
    fill(q, 'Make and model', 'PlayStation 5')
    fill(q, "What's wrong", 'HDMI port is loose and there is no picture.')
    q.locator('select').nth(1).select_option('Send it back to me')
    q.wait_for_timeout(3500)
    q.click('text=Send my request')
    q.wait_for_selector('text=Your repair number is')
    fits(q, 'request sent')
    q.click('text=See my repair')
    q.wait_for_selector('.steps')
    check('straight to the new repair', 'PlayStation 5' in q.inner_text('h1'))
    cc.close()
    # --- settings on a phone, every page of it
    p.click('text=Settings')
    p.wait_for_selector('.tabs')
    for tab in ['Shop', 'Customers', 'Email', 'Payments', 'Logins']:
        p.click(f'.tabs >> text={tab}')
        p.wait_for_timeout(120)
        fits(p, 'settings, ' + tab)
    p.click('.tabs >> text=Email')
    p.click('text=Send a test email')
    p.wait_for_selector('.toast:has-text("Sent to shop@example.com")')
    check('email test says where it went', True)
    p.click('.tabs >> text=Logins')
    p.click('text=Set it up')
    p.wait_for_selector('.key')
    key = p.inner_text('.key').replace(' ', '')
    p.fill('input[autocomplete=one-time-code]', totp(key))
    fill(p, 'And your current password', 'correct horse')
    p.click('button:has-text("Turn on")')
    p.wait_for_selector('text=Logging in needs a code')
    check('two-step login turned on', True)
    p.click('.x')
    p.wait_for_selector('.drawer', state='detached')
    p.click('text=Settings')
    p.click('.tabs >> text=Logins')
    p.click('.drawer >> text=Log out')
    p.wait_for_selector('.center form')
    fill(p, 'Login name', 'alex')
    fill(p, 'Password', 'correct horse')
    p.click('button:has-text("Log in")')
    p.wait_for_selector('label:has-text("6-digit code")')
    p.locator('input[autocomplete=one-time-code]').fill(totp(key, int(time.time() // 30) + 1))
    p.click('button:has-text("Log in")')
    p.wait_for_selector('.board')
    check('logged in with the code', True)
    api.jar = {x['name']: x['value'] for x in c.cookies()}
    api.code = api.boot()['csrf']
    api.ask('totp_off', {'now': 'correct horse'})
    # --- Stripe, on a phone
    p.reload()
    p.wait_for_selector('.card')
    p.click(f'.card[data-id="{T}"]')
    p.wait_for_selector('legend:has-text("Shop only")')
    p.wait_for_timeout(300)
    check('no payments box until Stripe is set up', p.locator('legend:has-text("Card payments")').count() == 0)
    p.click('.x')
    p.click('text=Settings')
    p.click('.tabs >> text=Payments')
    shot(p, 'phone-stripe')
    k = p.locator('form input[type=password]').first
    k.fill(fake_key('sk', 'live', 'goodgoodgoodgood'))
    p.locator('form input[type=password]').nth(1).fill('correct horse')
    p.locator('form button').first.click()
    p.wait_for_selector('.error:has-text("live key")')
    check('wrong key explained and cleared', k.input_value() == '')
    k.fill(fake_key('rk', 'test', 'goodgoodgoodgood'))
    p.locator('form button').first.click()
    p.wait_for_selector('text=Saved, ending good')
    check('key nowhere in the page', 'goodgood' not in p.content())
    p.click('.x')
    p.click(f'.card[data-id="{T}"]')
    p.wait_for_selector('legend:has-text("Card payments")')
    pay = p.locator('.box', has=p.locator('legend:has-text("Card payments")'))
    pay.scroll_into_view_if_needed()
    p.click('text=Ask for the diagnostic fee (£20)')
    p.wait_for_selector('.payment')
    check('says it is a test first', any('yourself a test' in s for s in said))
    inv = list(read('payments/' + T)['items'].values())[0]['invoice']
    pay_in_stripe(inv)
    p.click('text=Check with Stripe')
    p.wait_for_selector('.payment .tag.good')
    check('turns to paid', p.inner_text('.payment .tag') == 'Paid')
    p.click('text=Make the bill')
    p.wait_for_selector('.bill-line')
    vals = [x.input_value() for x in p.locator('.bill-line input').all()]
    check('bill starts from the ticket', vals == ['Labour', '90', 'Memory chip x2', '31.50'], vals)
    check('warns it differs from the quote', '£28.50 less' in pay.inner_text())
    p.click('text=Add a line')
    p.locator('.bill-line input').nth(4).fill('Testing')
    p.locator('.bill-line input').nth(5).fill('28,50')
    check('then matches', 'less' not in pay.locator('.warn-text').inner_text())
    p.click('text=Take off the £20 already paid')
    pay.scroll_into_view_if_needed()
    fits(p, 'bill')
    shot(p, 'phone-bill')
    p.click('text=Send this bill')
    p.wait_for_selector('.payment ul')
    check('bill sent for the right amount', any('bill for £130' in s for s in said), said[-3:])
    fits(p, 'payments')
    c.close()
    # --- a desktop, with a fuller board
    for n, (nm, ty, mo, st, pr, due, q_) in enumerate(
        [
            ('Priya Shah', 'Laptop', 'ThinkPad X1 Carbon', 'diagnosing', 'normal', 6, None),
            ('Chris Evans', 'Phone', 'Pixel 8a', 'in_progress', 'high', 1, '60'),
            ('Dana Fox', 'Games console', 'Xbox Series X', 'awaiting_parts', 'normal', -2, '85'),
            ('Lee Wong', 'Graphics card', 'RX 6800 XT', 'ready', 'normal', 3, '115'),
            ('Morgan Hill', 'Tablet', 'Galaxy Tab S9', 'received', 'low', None, None),
            ('Robin Clarke', 'Graphics card', 'RTX 4070 Ti', 'diagnosing', 'urgent', 0, None),
        ]
    ):
        t = api.ask(
            'create',
            {
                'name': nm,
                'email': f'c{n}@example.com',
                'type': ty,
                'model': mo,
                'priority': pr,
                'fault': 'x',
                'quote': q_ or '',
                # in the shop's time zone, as the app counts days there (this machine's clock may be on another day)
                'due': (
                    (datetime.datetime.now(zoneinfo.ZoneInfo('Europe/Paris')) + datetime.timedelta(days=due)).strftime('%Y-%m-%d')
                    if due is not None
                    else ''
                ),
            },
        )[1]['ticket']['id']
        api.ask('move', {'id': t, 'stage': st})
    c = b.new_context(**desk, permissions=['clipboard-read', 'clipboard-write'])
    c.add_cookies([{'name': k, 'value': v, 'url': BASE + '/staff/'} for k, v in api.jar.items()])
    p = c.new_page()
    watch(p)
    p.goto(BASE + '/staff/')
    p.wait_for_selector('.card')
    check('seven columns fit or scroll', p.locator('.col').count() == 6)
    shot(p, 'board')
    a = p.locator('.card', has_text='Morgan Hill').bounding_box()
    z = p.locator('.col[data-stage=diagnosing]').bounding_box()
    p.mouse.move(a['x'] + 20, a['y'] + 20)
    p.mouse.down()
    p.mouse.move(a['x'] + 80, a['y'] + 40, steps=4)
    p.mouse.move(z['x'] + 80, z['y'] + 200, steps=8)
    check('column lights up', p.locator('.col.drop').get_attribute('data-stage') == 'diagnosing')
    p.mouse.up()
    p.wait_for_selector('.ask')
    p.click('text=Move only')
    p.wait_for_selector('.toast:has-text("Moved to Diagnosing")')
    p.click('.x')
    check('dragged to a new stage', p.locator('.col[data-stage=diagnosing] .card', has_text='Morgan Hill').count() == 1)
    p.fill('input[type=search]', 'pixel')
    check('search', p.locator('.card').count() == 1)
    p.fill('input[type=search]', '')
    p.click('#late')
    check('late ones only', p.locator('.card').count() == 1)
    p.click('#late')
    p.click('text=List')
    p.wait_for_selector('table')
    check('list view, late first', 'Dana Fox' in p.inner_text('tbody tr >> nth=0'))
    shot(p, 'list')
    p.keyboard.press('Tab')
    p.click('text=Board')
    p.click(f'.card[data-id="{T}"]')
    p.wait_for_selector('legend:has-text("Card payments")')
    fits(p, 'ticket on a desktop')
    shot(p, 'ticket')
    p.click('text=Copy link')
    p.wait_for_selector('.toast:has-text("Link copied")')
    check('link copied', f'/pay/?r={T}.' in p.evaluate('navigator.clipboard.readText()'))
    p.keyboard.press('Escape')
    check('Escape closes', p.locator('.drawer').count() == 0)
    p.locator('.card', has_text='Lee Wong').focus()
    p.keyboard.press('Enter')
    p.wait_for_selector('.drawer')
    p.click('.drawer button:text-is("Archive")')
    p.wait_for_selector('text=Delete for good')
    p.click('.x')
    p.click('#arc')
    p.wait_for_selector('td:has-text("Lee Wong")')
    check('archived tickets can be found again', True)
    p.click('td:has-text("Lee Wong")')
    p.click('text=Delete for good')
    p.wait_for_selector('.toast:has-text("Deleted")')
    check('and deleted after asking', any('cannot be undone' in s for s in said))
    p.click('#arc')
    p.click('text=Settings')
    p.wait_for_selector('.tabs')
    fits(p, 'settings on a desktop')
    shot(p, 'settings')
    fill(p, 'Shop email', 'shop3@example.com')
    p.locator('.box', has_text='Shop email').locator('button:text-is("Save")').click()
    p.wait_for_selector('.toast:has-text("Type your password")')
    fill(p, 'Your password, to make this change', 'correct horse')
    p.locator('.box', has_text='Shop email').locator('button:text-is("Save")').click()
    p.wait_for_selector('.toast:has-text("Saved")')
    check('changing where alerts go asks for the password', read('settings')['shop_email'] == 'shop3@example.com')
    p.select_option('label.field:has-text("Theme") select', 'light')
    p.locator('.box', has_text='Theme').locator('text=Save').click()
    p.wait_for_selector('.toast:has-text("Saved")')
    p.reload()
    p.wait_for_selector('.card')
    shot(p, 'board-light')
    p.click(f'.card[data-id="{T}"]')
    p.wait_for_selector('legend:has-text("Card payments")')
    shot(p, 'ticket-light')
    q = b.new_context(**desk).new_page()
    watch(q)
    q.goto(BASE + '/?r=' + T)
    q.fill('input[type=email]', 'sam@example.com')
    q.click('text=See my repair')
    q.wait_for_selector('.steps')
    fits(q, 'customer on a desktop')
    shot(q, 'customer-light')
    # --- contrast of every piece of text on the busiest screens, both themes
    js = """() => { const L = c => { const [r,g,b] = c.map(v => (v/=255) <= .04045 ? v/12.92 : ((v+.055)/1.055)**2.4); return .2126*r+.7152*g+.0722*b; }, cv = document.createElement('canvas').getContext('2d', {willReadFrequently: true}), P = s => { cv.clearRect(0,0,1,1); cv.fillStyle = s; cv.fillRect(0,0,1,1); return [...cv.getImageData(0,0,1,1).data]; }, out = [];
      for (const e of document.querySelectorAll('body *')) { if (!e.offsetParent || ![...e.childNodes].some(n => n.nodeType === 3 && n.textContent.trim())) continue; let b = e, bg; do { bg = P(getComputedStyle(b).backgroundColor); b = b.parentElement; } while (bg[3] < 250 && b); const a = L(P(getComputedStyle(e).color)), z = L(bg), r = (Math.max(a,z)+.05)/(Math.min(a,z)+.05); if (r < 4.5 && !e.closest(':disabled')) out.push(e.textContent.slice(0,30)+' '+r.toFixed(2)); } return out; }"""
    for theme in ['light', 'dark']:
        api.ask('settings_save', {'theme': theme})
        p.goto(BASE + '/staff/')
        p.wait_for_selector('.card')
        bad = p.evaluate(js)
        p.click(f'.card[data-id="{T}"]')
        p.wait_for_selector('legend:has-text("Card payments")')
        bad += p.evaluate(js)
        p.click('.x')
        p.click('text=Settings')
        p.click('.tabs >> text=Payments')
        bad += p.evaluate(js)
        q.reload()
        q.wait_for_selector('.steps')
        bad += q.evaluate(js)
        check(f'all text is easy to read, {theme}', not bad, bad)

    # --- the dashboard, people and stock
    check('no dashboard or stock until they are switched on', p.locator('[data-view]').count() == 2)
    p.goto(BASE + '/staff/')
    p.wait_for_selector('.card')
    p.click('text=Settings')
    p.click('.tabs >> text=Extras')
    for name in ['Dashboard', 'Assign repairs to people', 'Stock']:
        p.locator('label.tick', has_text=name).first.locator('input').check()
    p.locator('.box', has_text='Assign repairs to people').locator('button:text-is("Save")').click()
    p.wait_for_selector('[data-view=dash]')
    check('switching them on brings their buttons', p.locator('[data-view]').count() == 4)
    p.click('[data-view=stock]')
    p.wait_for_selector('text=No stock yet')
    p.click('text=Add an item')
    fill(p, 'Name', 'Pixel 8a screen')
    fill(p, 'Cost each', '45')
    fill(p, 'Warn me at this many', '2')
    fill(p, 'How many you have', '3')
    p.click('.drawer button:text-is("Add")')
    p.wait_for_selector('.history >> text=First count')
    check('an item shows its count', p.inner_text('.drawer .amount') == '3')
    fill(p, 'More have arrived', '1')
    p.click('text=Add to stock')
    p.wait_for_function('() => document.querySelector(".drawer .amount").textContent === "4"')
    p.click('.x')
    p.click('text=Repair types')
    p.click('text=Add a repair type')
    fill(p, 'Name', 'Screen swap')
    p.fill('.finder input', 'pix')
    p.click('.hits button')
    p.fill('.bill-line input', '2')
    p.click('.drawer button:text-is("Save")')
    p.wait_for_selector('.drawer legend:has-text("Screen swap")')
    p.click('.x')
    p.click('[data-view=board]')
    p.click(f'.card[data-id="{T}"]')
    p.wait_for_selector('.finder')
    p.select_option('select[aria-label="Assigned to"]', 'alex')
    p.wait_for_selector('.said:has-text("Assigned to alex")')
    p.fill('.finder input', 'screen sw')
    p.click('.hits button')
    p.wait_for_selector('text=2 of 2 taken from stock')
    check('a repair type puts its parts on the ticket', 'Pixel 8a screen x2' in p.inner_text('.drawer'))
    p.fill('.finder input', 'pixel')
    p.wait_for_selector('.hits >> text=2 in stock')
    p.click('.hits button')
    p.wait_for_selector('text=1 of 1 taken from stock')
    p.locator('.part', has_text='1 of 1 taken').locator('text=Remove').click()
    p.click('text=Put back in stock')
    p.wait_for_selector('text=1 of 1 taken from stock', state='detached')
    check('a part can go back in stock', list(read('stock')['items'].values())[0]['qty'] == 2)
    p.click('.x')
    check('the card says whose it is', 'alex' in p.inner_text(f'.card[data-id="{T}"]'))
    p.select_option('select[aria-label="Show by person"]', 'alex')
    check('show one person\'s repairs', p.locator('.card').count() == 1)
    p.select_option('select[aria-label="Show by person"]', '*')
    api.ask('settings_save', {'stuck': {'diagnosing': 1}})
    for f in glob.glob(DATA + '/tickets/*.json'):
        t = json.load(open(f))
        if t['customer']['name'] == 'Priya Shah':
            t['history'] = [{**x, 'ts': x['ts'] - 3 * 86400} for x in t['history']]
            json.dump(t, open(f, 'w'))
    done = api.ask('create', {'name': 'Kit Moss', 'type': 'Phone', 'quote': '60', 'labour': '25'})[1]['ticket']['id']
    api.ask('move', {'id': done, 'stage': 'completed'})
    p.click('[data-view=dash]')
    p.wait_for_selector('.months')
    p.wait_for_selector('.look li:has-text("Priya Shah")')
    look = p.locator('.look li', has_text='Priya Shah').inner_text()
    check('the dashboard says what is stuck, and for how long', 'Stuck' in look and 'Diagnosing for 3 days' in look, look)
    check('and what is late', 'Late' in p.locator('.look li', has_text='Dana Fox').inner_text())
    row = p.inner_text('.months tbody tr >> nth=0')
    check('this month\'s figures', all(x in row for x in ['£60', '£25', '£35']), row)
    check('it says that payments are only tests', 'Test card payments' in p.inner_text('.months'))
    shot(p, 'dashboard')
    bad = p.evaluate(js)
    p.click('[data-view=stock]')
    p.wait_for_selector('tr[data-item]')
    shot(p, 'stock')
    bad += p.evaluate(js)
    api.ask('settings_save', {'theme': 'light'})
    p.reload()
    p.click('[data-view=dash]')
    p.wait_for_selector('.months')
    bad += p.evaluate(js)
    shot(p, 'dashboard-light')
    p.click('[data-view=stock]')
    p.wait_for_selector('tr[data-item]')
    bad += p.evaluate(js)
    api.ask('settings_save', {'theme': 'dark'})
    check('the new screens are easy to read in both themes', not bad, bad)
    p.click('[data-view=dash]')
    p.fill('input[type=search]', 'priya')
    p.wait_for_selector('tbody tr:has-text("Priya Shah")')
    check('searching from the dashboard shows the repairs found', p.locator('tbody tr').count() == 1)
    p.fill('input[type=search]', '')
    small = b.new_context(**phone)
    small.add_cookies([{'name': k, 'value': v, 'url': BASE + '/staff/'} for k, v in api.jar.items()])
    q2 = small.new_page()
    watch(q2)
    q2.goto(BASE + '/staff/')
    q2.click('[data-view=dash]')
    q2.wait_for_selector('.months')
    wide = "document.documentElement.scrollWidth <= innerWidth && [...document.querySelectorAll('.listing, .listing *')].every(e => e.closest('.scroll') || e.getBoundingClientRect().right <= innerWidth + 1)"
    check('dashboard on a phone: nothing runs off the screen', q2.evaluate(wide))
    shot(q2, 'phone-dashboard')
    q2.click('[data-view=stock]')
    q2.wait_for_selector('tr[data-item]')
    check('stock on a phone: nothing runs off the screen', q2.evaluate(wide))
    q2.click('tr[data-item]')
    q2.wait_for_selector('.drawer')
    fits(q2, 'stock item')
    q2.click('.x')
    q2.click('[data-view=board]')
    q2.click(f'.card[data-id="{T}"]')
    q2.wait_for_selector('.finder')
    q2.fill('.finder input', 'screen')
    q2.wait_for_selector('.hits button')
    fits(q2, 'ticket with stock')
    q2.click('.x')
    q2.click('text=Settings')
    q2.click('.tabs >> text=Extras')
    fits(q2, 'settings, Extras')
    small.close()

    # --- tax and the app's own invoices
    check('no invoices until they are switched on', p.locator('[data-view=books]').count() == 0)
    V = api.ask(
        'create', {'name': 'Ada Byron', 'email': 'ada@example.com', 'type': 'Phone', 'model': 'Pixel 8a', 'labour': '40'}
    )[1]
    V = V['ticket']['id']
    api.ask('part', {'id': V, 'name': 'Battery', 'cost': '12.50', 'qty': 2})
    p.goto(BASE + '/staff/')
    p.wait_for_selector('.card')
    p.click('text=Settings')
    p.click('.tabs >> text=Invoices')
    p.check('label.tick:has-text("Work out tax") input')
    p.select_option('label.field:has-text("The prices you type") select', 'on')
    p.fill('input[aria-label="Name of the tax"]', 'VAT')
    p.fill('input[aria-label="Rate, as a percentage"]', '20')
    fill(p, 'Your tax number', 'VAT number GB123456789')
    p.locator('.box', has_text='Work out tax').locator('button:text-is("Save")').click()
    p.wait_for_selector('[data-view=books]')
    check('switching tax on brings the list of invoices', read('settings')['tax_rates'] == [{'name': 'VAT', 'rate': 20000}])
    p.click('text=Settings')
    p.click('.tabs >> text=Invoices')
    check('the rate is shown as it was typed', p.input_value('input[aria-label="Rate, as a percentage"]') == '20')
    own = p.locator('.box', has_text='Make PDF invoices')
    own.locator('label.tick input').check()
    fill(p, 'Business name and address', 'Alex Example\n12 High Street')
    fill(p, 'How to pay you', 'Account 00000000')
    own.locator('button:text-is("Save")').click()
    p.wait_for_selector('.toast:has-text("Type your password")')
    own.locator('input[type=password]').fill('correct horse')
    own.locator('button:text-is("Save")').click()
    p.wait_for_selector('.toast:has-text("Saved")')
    p.reload()
    p.wait_for_selector('.card')
    p.click(f'.card[data-id="{V}"]')
    p.wait_for_selector('text=Make an invoice')
    fill(p, 'Price quoted to the customer', '100')
    live = p.locator('.box', has_text='Parts and cost')
    check('the whole price shows as it is typed', 'Includes VAT 20%: £20. The customer pays £120' in live.inner_text())
    fill(p, 'How much of it is taxed', '50')
    check('and when only some of it is taxed', 'The customer pays £110' in live.inner_text())
    fill(p, 'How much of it is taxed', '')
    p.click('text=Save amounts')
    p.wait_for_selector('text=Quoted £100 before tax')
    check('what is left over is before tax', 'Left over £35' in live.inner_text(), live.inner_text())
    p.click('text=Make an invoice')
    inv = p.locator('#inv-box')
    vals = [x.input_value() for x in inv.locator('.bill-line input:not([type=checkbox])').all()]
    check('the invoice starts from the ticket', vals == ['Labour', '1', '40', 'Battery', '2', '12.50'], vals)
    check('and says how it differs from the quote', 'You quoted £120, so this is £42 less.' in inv.inner_text(), inv.inner_text())
    inv.locator('text=Use the quoted price instead').click()
    check(
        'or can be the quoted price', 'Total\n£120' in inv.inner_text() and 'You quoted' not in inv.inner_text(), inv.inner_text()
    )
    inv.scroll_into_view_if_needed()
    fits(p, 'invoice form')
    shot(p, 'invoice-form')
    sent = len(mails())
    inv.locator('text=Make the invoice').click()
    p.wait_for_selector('#inv-box >> text=Invoice INV-0001')
    check('asked first, then made and emailed', any('invoice for £120' in s for s in said) and len(mails()) == sent + 1)
    with p.expect_download() as d:
        inv.locator('text=Download PDF').click()
    check(
        'the PDF downloads',
        d.value.suggested_filename == 'INV-0001.pdf' and open(d.value.path(), 'rb').read(5) == b'%PDF-',
        d.value.suggested_filename,
    )
    inv.locator('button:text-is("Mark as paid")').click()
    inv.locator('select').select_option('transfer')
    inv.locator('.ask >> text=Mark as paid').click()
    p.wait_for_selector('#inv-box .tag.good')
    check(
        'marked as paid',
        'paid by bank transfer' in inv.inner_text() and 'marked as paid' in p.inner_text('#updates'),
        inv.inner_text(),
    )
    inv.locator('button:text-is("Cancel")').click()
    p.wait_for_selector('#inv-box >> text=Credit note INV-0002')
    check('cancelled with a credit note, and another can be made', inv.locator('text=Make an invoice').count() == 1)
    fits(p, 'invoices on a ticket')
    p.click('.x')
    api.ask(
        'inv_make',
        {'id': V, 'pid': pid(), 'name': 'Ada Byron', 'lines': [{'d': 'Repair', 'p': 10000, 'q': 1, 't': True}], 'total': 12000},
    )
    p.click('[data-view=books]')
    p.wait_for_selector('.books')
    check('the list adds up', [x.inner_text() for x in p.locator('.tiles b').all()] == ['£100', '£20', '£120', '£120'])
    bad = p.evaluate(js)
    with p.expect_download() as d:
        p.click('text=Download as a spreadsheet')
    check('the spreadsheet downloads', open(d.value.path(), encoding='utf-8-sig').read().count('\n') == 4)
    shot(p, 'invoices')
    p.fill('input[type=search]', 'INV-0002')
    check('searching the list', p.locator('.books li').count() == 1)
    p.fill('input[type=search]', '')
    api.ask('settings_save', {'theme': 'light'})
    p.reload()
    p.click('[data-view=books]')
    p.wait_for_selector('.books')
    bad += p.evaluate(js)
    api.ask('settings_save', {'theme': 'dark'})
    check('the list is easy to read in both themes', not bad, bad)
    small = b.new_context(**phone)
    small.add_cookies([{'name': k, 'value': v, 'url': BASE + '/staff/'} for k, v in api.jar.items()])
    q2 = small.new_page()
    watch(q2)
    q2.goto(BASE + '/staff/')
    q2.click('[data-view=books]')
    q2.wait_for_selector('.books')
    check('invoices on a phone: nothing runs off the screen', q2.evaluate(wide))
    shot(q2, 'phone-invoices')
    q2.click('.books li >> text=Ticket >> nth=0')
    q2.wait_for_selector('#inv-box >> text=INV-0003')
    fits(q2, 'ticket with invoices')
    q2.locator('#inv-box button:text-is("Cancel")').click()
    q2.click('#inv-box >> text=Make an invoice')
    fits(q2, 'invoice form')
    q2.locator('#inv-box').scroll_into_view_if_needed()
    shot(q2, 'phone-invoice-form')
    q2.click('.x')
    q2.click('text=Settings')
    q2.click('.tabs >> text=Invoices')
    fits(q2, 'settings, Invoices')
    small.close()
    api.ask(
        'inv_make',
        {'id': V, 'pid': pid(), 'name': 'Ada Byron', 'lines': [{'d': 'Repair', 'p': 10000, 'q': 1, 't': True}], 'total': 12000},
    )
    q2 = b.new_context(**phone).new_page()
    watch(q2)
    q2.goto(BASE + '/?r=' + V)
    q2.fill('input[type=email]', 'ada@example.com')
    q2.click('text=See my repair')
    q2.wait_for_selector('h2:has-text("Invoices")')
    with q2.expect_download() as d:
        q2.locator('text=Download PDF').first.click()
    check('the customer can download it, newest first', d.value.suggested_filename == 'INV-0005.pdf', d.value.suggested_filename)
    fits(q2, 'customer with invoices')
    q2.context.close()

    # --- bookings
    p.goto(BASE + '/staff/')
    p.wait_for_selector('.card')
    check('no calendar until it is switched on', p.locator('[data-view=cal]').count() == 0)
    p.click('text=Settings')
    p.click('.tabs >> text=Bookings')
    p.get_by_label('Let customers book a time').check()
    p.locator('.drawer button:text-is("Save")').first.click()
    p.wait_for_selector('[data-view=cal]')
    p.wait_for_selector('.card')
    p.click('text=Settings')
    p.click('.tabs >> text=Bookings')
    when = p.locator('.box', has=p.locator('legend:has-text("When you are open")'))
    for d in ['Saturday', 'Sunday']:
        when.locator('label.field', has=p.locator('span', has_text=d)).locator('input').fill('10am to 4pm')
    when.locator('text=Add days').click()
    when.locator('input[type=date]').first.fill('2099-12-25')
    when.locator('button:text-is("Save")').click()
    p.wait_for_selector('.toast:has-text("Saved")')
    s = read('settings')
    check(
        'opening hours and holidays saved',
        s['book_hours']['sun'] == [['10:00', '16:00']] and s['book_closed'] == [['2099-12-25', '2099-12-25']],
        s['book_hours'],
    )
    check('shown again as they were read', when.locator('input').nth(6).input_value() == '10:00-16:00')
    api.ask('pay_key', {'which': 'live', 'key': fake_key('rk', 'live', 'goodgoodgoodgood'), 'now': 'correct horse'})
    api.ask('pay_mode', {'mode': 'live'})
    r = api.ask(
        'settings_save',
        {
            'book_fee': True,
            'book_terms': 'We give it back if you cancel the day before.',
            'book_note': 'Ring the bell.',
            'request_on': True,
        },
    )
    check('a fee up front', r[0] == 200, r)
    far = b.new_context(**phone, timezone_id='America/New_York')
    q = far.new_page()
    watch(q)
    q.goto(BASE + '/request/')
    q.wait_for_selector('.slots button')
    fits(q, 'request form with times')
    check('a visitor far away is told whose clock it is', q.locator('text=Times are in the time zone of the shop.').count() == 1)
    q.locator('.days button').nth(2).click()
    at = q.locator('.slots button').nth(1)
    check('and sees times at the shop', re.match(r'(9:45|10:45)\s?AM$', at.inner_text()) is not None, at.inner_text())
    at.click()
    go = q.locator('button.wide')
    check(
        'the button says what it costs',
        re.fullmatch(r'Send my request and pay £\d+', go.inner_text()) is not None,
        go.inner_text(),
    )
    at.click()
    check('pressing the time again lets go of it', go.inner_text() == 'Send my request')
    at.click()
    fill(q, 'Your name', 'Lena Ito')
    fill(q, 'Email address', 'lena@example.com')
    q.locator('select').first.select_option('Laptop')
    fill(q, 'Make and model', 'ThinkPad X1')
    fill(q, "What's wrong", 'No charge light.')
    q.locator('select').nth(1).select_option(index=1)
    q.wait_for_timeout(3500)
    q.locator('.times').scroll_into_view_if_needed()
    shot(q, 'phone-times')
    go.click()
    q.wait_for_selector('text=We are holding this time for you:')
    fits(q, 'time held')
    shot(q, 'phone-held')
    L = q.inner_text('.amount')
    check('with a link to pay', q.locator('a.primary').get_attribute('href').startswith('../pay/?r=' + L))
    q.click('text=See my repair')
    q.wait_for_selector('text=to keep it.')
    fits(q, 'customer page, time held')
    check('one button to pay with, not two', q.locator('a[href^="pay/"]').count() == 1)
    inv = list(read('payments/' + L)['items'].values())[0]['invoice']
    pay_in_stripe(inv)
    notice(inv, live=True)
    q.evaluate('document.dispatchEvent(new Event("visibilitychange"))')
    q.wait_for_selector('text=Add to my calendar')
    fits(q, 'customer page, booked')
    shot(q, 'phone-booked')
    check('back from paying, it is booked', q.locator('text=Ring the bell.').count() == 1)
    with q.expect_download() as d:
        q.click('text=Add to my calendar')
    check('a file for their calendar', d.value.suggested_filename == L + '.ics')
    before = read('bookings')['items'][L]['start']
    q.click('text=Change time')
    q.wait_for_selector('.slots button')
    fits(q, 'changing the time')
    q.locator('.days button').nth(3).click()
    q.locator('.slots button').first.click()
    q.click('text=Book this time')
    q.wait_for_selector('.toast:has-text("Booked")')
    check('moved by the customer', read('bookings')['items'][L]['start'] > before)
    q.click('text=Cancel booking')
    q.wait_for_selector('text=You have not booked a time.')
    check('cancelled by the customer, after asking', L not in read('bookings')['items'] and 'Cancel this booking?' in said)
    far.close()
    p.goto(BASE + '/staff/')
    p.wait_for_selector(f'.card[data-id="{L}"]')
    p.click(f'.card[data-id="{L}"]')
    bk = p.locator('#book-box')
    bk.locator('text=Book a time').click()
    bk.locator('.days button').nth(1).click()
    bk.locator('.slots button').first.click()
    bk.locator('text=Book it').click()
    p.wait_for_selector('#book-box .booked')
    check('booked by staff', L in read('bookings')['items'])
    mine = read('bookings')['items'][L]['start']
    shop = datetime.datetime.fromtimestamp(mine, zoneinfo.ZoneInfo('Europe/Paris'))
    p.click('.x')
    p.click(f'.card[data-id="{V}"]')
    bk.locator('text=Book a time').click()
    bk.locator('summary').click()
    bk.locator('input[type=date]').fill(shop.strftime('%Y-%m-%d'))
    bk.locator('input[type=time]').fill(shop.strftime('%H:%M'))
    bk.locator('text=Book it').click()
    p.wait_for_selector('#book-box .booked')
    check(
        'an overlap is asked about first',
        any('overlaps another booking' in x for x in said) and read('bookings')['items'][V]['start'] == mine,
    )
    shot(p, 'ticket-booking')
    p.click('.x')
    check('on the card too', 'Booked' in p.inner_text(f'.card[data-id="{V}"]'))
    p.click('[data-view=dash]')
    p.wait_for_selector('legend:has-text("Coming up")')
    check('on the dashboard', p.locator('.box', has=p.locator('legend:has-text("Coming up")')).locator('li').count() == 2)
    p.click('[data-view=cal]')
    p.wait_for_selector('.week')
    monday = datetime.date.today() - datetime.timedelta(datetime.date.today().weekday())
    for _ in range((shop.date() - monday).days // 7):
        at = p.locator('.week section').first.get_attribute('data-day')
        p.click('text=Next week')
        p.wait_for_function(f'() => document.querySelector(".week section").dataset.day !== "{at}"')
    d = p.locator(f'.week section[data-day="{shop.date()}"]')
    check('both in the calendar', d.locator('.slot').count() == 2 and 'Clearing up until' in d.inner_text(), d.inner_text())
    p.click('text=Block out time')
    p.locator('.drawer input[type=date]').fill(str(shop.date()))
    p.locator('.drawer input[type=time]').first.fill('13:00')
    p.locator('.drawer input[type=time]').nth(1).fill('14:00')
    fill(p, 'What for', 'Lunch <b>')
    p.click('.drawer >> text=Block out >> nth=-1')
    p.wait_for_selector('.slot.block')
    check('blocked time shown as typed', 'Lunch <b>' in p.inner_text('.slot.block'))
    shot(p, 'calendar')
    p.click('.slot.block')
    p.wait_for_selector('.drawer >> text=Remove')
    p.click('.x')
    p.locator('.slot', has_text=L).click()
    p.wait_for_selector('#book-box .booked')
    check('a booking opens its ticket', L in p.inner_text('.drawer header'))
    p.click('.x')
    p.set_viewport_size(phone['viewport'])
    check('the calendar fits a phone', p.evaluate('document.documentElement.scrollWidth <= innerWidth'))
    shot(p, 'phone-calendar')
    p.click('text=Settings')
    p.click('.tabs >> text=Bookings')
    fits(p, 'settings, Bookings')
    shot(p, 'phone-settings-bookings')
    p.click('.x')
    p.set_viewport_size(desk['viewport'])

    # --- other languages
    def wording(code):
        src = open(f'../repairs/assets/lang/{code}.js', encoding='utf-8').read()
        return json.loads(src[src.index('{') : src.rindex('}') + 1])

    def english_left(p, code):
        """Text on the page that is still exactly the English wording, where this language has its own.
        Messages and history (.said) are left out: they stay in the language they were written in."""
        w = wording(code)
        return p.evaluate(
            """w => { const out = new Set(), see = s => { s = (s || '').trim(); if (w[s] && w[s] !== s) out.add(s); };
              const walk = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
              for (let n; (n = walk.nextNode()); ) if (n.parentElement.closest('script,style,noscript,.said') === null && n.parentElement.getClientRects().length) see(n.nodeValue);
              for (const e of document.querySelectorAll('[placeholder],[aria-label],[title]')) ['placeholder', 'aria-label', 'title'].forEach(a => see(e.getAttribute(a)));
              return [...out]; }""",
            {k: v for k, v in w.items() if not k.startswith('@')},
        )

    def sides(p, name):
        check(
            name + ': nothing runs off either side',
            p.evaluate(
                "document.documentElement.scrollWidth <= innerWidth && [...document.querySelectorAll('.drawer *, .wrap *:not(.trap):not(.trap *), .center *')].every(e => { const r = e.getBoundingClientRect(); return !r.width || (r.left >= -1 && r.right <= innerWidth + 1) || e.closest('.board, .tabs, pre, .scroll, .days') })"
            ),
            p.evaluate(
                "[...document.querySelectorAll('.drawer *, .wrap *, .center *')].filter(e => { const r = e.getBoundingClientRect(); return r.width && (r.left < -1 || r.right > innerWidth + 1) && !e.closest('.board, .tabs, pre, .scroll, .days') }).map(e => e.outerHTML.slice(0, 90)).slice(0, 4)"
            ),
        )

    p.goto(BASE + '/staff/')
    p.wait_for_selector('.card')
    p.click('text=Settings')
    p.wait_for_selector('.tabs')
    choose(p, 'Language', 'es')
    p.locator('.drawer button:has-text("Save")').first.click()
    p.wait_for_function('() => document.documentElement.lang === "es"', timeout=15000)
    p.wait_for_selector('.card')
    check(
        'choosing Spanish in Settings reloads the page in Spanish',
        p.locator('text=Nuevo ticket').count() == 1 and read('settings')['language'] == 'es',
    )
    for code, new_ticket, settings, rtl in [
        ('es', 'Nuevo ticket', 'Ajustes', False),
        ('de', 'Neues Ticket', 'Einstellungen', False),
        ('fr', 'Nouveau ticket', 'Réglages', False),
        ('ar', 'تذكرة جديدة', 'الإعدادات', True),
    ]:
        api.ask('settings_save', {'language': code})
        p.goto(BASE + '/staff/')
        p.wait_for_selector('.card')
        html = p.locator('html')
        check(
            f'{code}: the board is in that language',
            html.get_attribute('lang') == code
            and html.get_attribute('dir') == ('rtl' if rtl else 'ltr')
            and p.locator(f'text={new_ticket}').count() == 1,
        )
        left = english_left(p, code)
        sides(p, f'{code}: board')
        shot(p, f'{code}-board')
        for view, ready in [('dash', '.months'), ('books', '.books'), ('cal', '.week'), ('stock', 'tr[data-item]')]:
            p.click(f'[data-view={view}]')
            p.wait_for_selector(ready)
            left += english_left(p, code)
            check(f'{code}: {view} fits', p.evaluate('document.documentElement.scrollWidth <= innerWidth'))
            shot(p, f'{code}-{view}')
        p.click('tr[data-item]')
        p.wait_for_selector('.drawer .history li')
        left += english_left(p, code)
        sides(p, f'{code}: stock item')
        p.keyboard.press('Escape')
        p.click('[data-view=board]')
        p.wait_for_selector('.card')
        p.locator('.card').first.click()
        p.wait_for_selector('.drawer .said, .drawer textarea')
        left += english_left(p, code)
        sides(p, f'{code}: ticket')
        p.keyboard.press('Escape')
        p.locator(f'.card[data-id="{V}"]').click()
        p.wait_for_selector('#inv-box .payment')
        left += english_left(p, code)
        sides(p, f'{code}: ticket with invoices')
        p.wait_for_selector('#book-box .booked')
        left += english_left(p, code)
        p.locator('#book-box .row .btn').first.click()
        p.locator('#book-box summary').click()
        left += english_left(p, code)
        sides(p, f'{code}: choosing a time')
        shot(p, f'{code}-invoices')
        p.locator('#inv-box .danger').click()
        p.locator('#inv-box .box > div > .row > .btn').last.click()
        p.wait_for_selector('#inv-box .bill-line')
        left += english_left(p, code)
        sides(p, f'{code}: invoice form')
        api.ask(
            'inv_make',
            {'id': V, 'pid': pid(), 'name': 'Ada', 'lines': [{'d': 'x', 'p': 10000, 'q': 1, 't': True}], 'total': 12000},
        )
        shot(p, f'{code}-ticket')
        p.keyboard.press('Escape')
        p.click(f'button:text-is("{settings}"), a:text-is("{settings}")')
        p.wait_for_selector('.tabs')
        for i in range(p.locator('.tabs button').count()):
            p.locator('.tabs button').nth(i).click()
            p.wait_for_timeout(150)
            left += english_left(p, code)
            sides(p, f'{code}: settings page {i + 1}')
        shot(p, f'{code}-settings')
        q = b.new_context(**phone).new_page()
        watch(q)
        q.goto(BASE + '/')
        q.wait_for_selector('form')
        left += english_left(q, code)
        sides(q, f'{code}: customer page on a phone')
        shot(q, f'{code}-customer')
        q.goto(BASE + '/?r=' + V)
        q.fill('input[type=email]', 'ada@example.com')
        q.click('.btn.primary')
        q.wait_for_selector('.booked')
        left += english_left(q, code)
        q.locator('.panel:has(.booked) .row button').first.click()
        q.wait_for_selector('.slots button')
        left += english_left(q, code)
        sides(q, f'{code}: customer changing a booking')
        shot(q, f'{code}-booking')
        q.goto(BASE + '/request/')
        q.wait_for_selector('form, .panel')
        q.locator('.slots button').first.click()
        left += english_left(q, code)
        sides(q, f'{code}: request form on a phone')
        shot(q, f'{code}-request')
        q.context.close()
        check(f'{code}: no English wording left on these screens', not left, sorted(set(left))[:12])
    api.ask('settings_save', {'language': 'en'})
    p.goto(BASE + '/staff/')
    p.wait_for_selector('.card')
    check('and back to English', p.locator('html').get_attribute('lang') == 'en' and p.locator('text=New ticket').count() == 1)

    # --- a very full board
    one = read('tickets/' + T)
    for n in range(2000):
        i = 'BIG-' + ''.join('ABCDEFGHJKMNPQRSTUVWXYZ23456789'[(n // 31**e) % 31] for e in range(6))
        stage = ['received', 'diagnosing', 'awaiting_parts', 'in_progress', 'ready', 'completed'][n % 6]
        json.dump({**one, 'id': i, 'status': stage}, open(f'{DATA}/tickets/{i}.json', 'w'))
    start = time.time()
    p.goto(BASE + '/staff/')
    p.wait_for_selector('.card[data-id^=BIG]')
    p.wait_for_function('document.querySelectorAll(".card").length > 1600')
    took = time.time() - start
    check(f'2,000 tickets on the board in {took:.1f}s', took < 6)
    b.close()
check('no errors in any page', not problems, problems)
log = open(DIR + '/php.log').read() if os.path.exists(DIR + '/php.log') else ''
check('no PHP errors', 'PHP ' not in log, log[-600:])
print('\nfailed:', client.failed)
raise SystemExit(client.failed > 0)
