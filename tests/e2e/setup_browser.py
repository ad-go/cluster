# Parcurge scriptul de instalare ca un om. Utilizare: setup_browser.py <url n1> <url n2> <cheie> <dir capturi>
import sys
from playwright.sync_api import sync_playwright

n1, n2, key, out = sys.argv[1:5]
script = n1 + '/cluster-setup.php'
errors = []


def check(name, ok):
    print(('ok   ' if ok else 'FAIL ') + name)


with sync_playwright() as p:
    browser = p.chromium.launch()
    page = browser.new_context(locale='ro-RO', viewport={'width': 1200, 'height': 900}).new_page()
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.goto(script)
    check('pagina e in romana si arata formularul primului nod', page.locator('h2', has_text='Primul nod').count() == 1)
    check('contul FTP nu se cere pentru nodul de pe acest server', not page.locator('[data-ftp]').is_visible())
    page.check('#node [name=join]')
    joins = page.locator('#node [name=peer]').is_visible() and page.input_value('#node [name=key]') == '' and not page.locator('[data-ftp]').is_visible()
    page.screenshot(path=out + '/setup-join.png', full_page=True)
    page.uncheck('#node [name=join]')
    check('intrarea intr-un cluster existent cere adresa unui nod si cheia lui', joins and not page.locator('#node [name=peer]').is_visible() and page.input_value('#node [name=key]') != '')
    page.select_option('#node [name=dbDriver]', 'SQLite3')
    check('campurile MySQL dispar la SQLite', not page.locator('[data-mysql]').is_visible())
    page.fill('#node [name=dbName]', 'node.db')
    page.fill('#node [name=key]', key)
    page.fill('#node [name=code]', open(out + '/n1/writable/cluster-setup-code.txt').read())
    page.screenshot(path=out + '/setup-1.png', full_page=True)
    page.click('#node button')
    page.wait_for_selector('#nodes [data-row]', timeout=30000)
    check('dupa instalare apare monitorizarea, cu nodul primar', page.locator('#nodes [data-row]').count() == 1 and 'primary' in page.inner_text('#nodes tbody'))

    page.fill('#node [name=name]', 'n2')
    page.fill('#node [name=url]', n2 + '/')
    page.select_option('#node [name=dbDriver]', 'SQLite3')
    page.fill('#node [name=dbName]', 'node.db')
    for field, value in {'ftpHost': '127.0.0.1', 'ftpPort': '2121', 'ftpUser': 'ftpuser', 'ftpPass': 'p@ss w0rd#1', 'ftpPath': 'n2'}.items():
        page.fill('#node [name=%s]' % field, value)
    page.select_option('#node [name=ftpTls]', 'never')
    page.click('#node button')
    page.wait_for_selector('#status:has-text("Copiez")', timeout=30000)
    page.screenshot(path=out + '/setup-2.png', full_page=True)
    page.wait_for_selector('#nodes [data-row=n2]', timeout=120000)
    check('nodul nou apare in monitorizare imediat dupa instalare', 'n2' in page.inner_text('#nodes tbody'))
    # pagina deschisă rulează tick-urile: nodul nou își primește copia fără cron
    state = page.locator('#nodes [data-row=n2] td:nth-child(3)')
    synced = False
    for _ in range(90):
        if state.inner_text() == 'ok':
            synced = True
            break
        page.wait_for_timeout(1000)
    check('pagina deschisa aduce nodul nou la zi', synced)
    page.screenshot(path=out + '/setup-3.png', full_page=True)

    page.click('#check')
    working = page.inner_text('#checkState')
    page.wait_for_selector('#checks tbody tr', timeout=60000)
    check('verificarea: text cat lucreaza, apoi rezultatele', working not in ('', 'undefined'))

    # scoaterea nodului: numai de la replici, cu intrebare
    asked = []
    row2 = page.locator('#nodes [data-row=n2]')
    page.once('dialog', lambda d: d.accept())
    page.click('[data-act=stop][data-node=n2]')
    page.wait_for_selector('[data-act=start][data-node=n2]', timeout=30000)
    check('oprit din pagina: apare oprit, cu buton de pornire', 'oprit' in row2.inner_text() and 'n2' in page.inner_text('#actState') and 'Oprite: n2' in page.inner_text('#warnings'))
    page.screenshot(path=out + '/setup-5.png', full_page=True)
    page.click('[data-act=start][data-node=n2]')
    page.wait_for_selector('[data-act=primary][data-node=n2]', timeout=60000)
    check('pornit din pagina: ajunge din nou la zi', page.locator('[data-act=stop]').count() == 2)
    page.click('[data-act=edit][data-node=n2]')
    check('editarea: formularul are datele nodului', page.input_value('#edit [name=url]') == n2 + '/' and page.input_value('#edit [name=dbName]') == 'node.db' and not page.locator('#edit [data-mysql]').is_visible())
    page.screenshot(path=out + '/setup-6.png', full_page=True)
    page.fill('#edit [name=url]', n1 + '/')
    page.click('#edit fieldset ~ p button >> nth=0')
    page.wait_for_selector('#actState.bad', timeout=30000)
    check('o adresa a altui nod e refuzata, formularul ramane', page.locator('#edit').is_visible())
    page.fill('#edit [name=url]', n2.replace('127.0.0.1', 'localhost') + '/')
    page.click('#edit fieldset ~ p button >> nth=0')
    page.wait_for_selector('#actState.ok', timeout=60000)
    page.wait_for_selector('#nodes [data-row=n2]:has-text("localhost")', timeout=30000)
    check('adresa salvata, formularul se inchide', not page.locator('#edit').is_visible())
    page.wait_for_selector('[data-act=primary][data-node=n2]', timeout=60000)

    page.on('dialog', lambda d: (asked.append(d.message), d.dismiss() if len(asked) == 1 else d.accept()))
    check('butonul de scoatere lipseste la primar', page.locator('#nodes [data-act=remove]').count() == 1)
    page.click('[data-act=remove][data-node=n2]')
    check('la "nu" nodul ramane', page.locator('#nodes [data-row]').count() == 2 and 'scos' not in page.inner_text('#actState') and 'n2' in asked[0])
    page.click('[data-act=remove][data-node=n2]')
    page.wait_for_selector('#actState.ok', timeout=30000)
    page.wait_for_selector('#nodes [data-row=n2]', state='detached', timeout=30000)
    check('la "da" nodul dispare din monitorizare', 'n2' in page.inner_text('#actState'))
    page.screenshot(path=out + '/setup-4.png', full_page=True)

    phone = browser.new_context(locale='ro-RO', viewport={'width': 390, 'height': 800}).new_page()
    phone.goto(script)
    check('pe telefon pagina nu iese din ecran', phone.evaluate('document.documentElement.scrollWidth') <= 390)
    check('fara erori JavaScript', errors == [])
    browser.close()
