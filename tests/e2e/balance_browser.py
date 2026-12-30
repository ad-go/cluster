# Deschide o pagină într-un Chromium care își păstrează datele între rulări (service
# worker, alegerea nodului) și afișează adresa la care a ajuns și dacă vede produsul "b1".
# Utilizare: balance_browser.py <dir profil> <adresă>
import sys
from playwright.sync_api import sync_playwright

profile, url = sys.argv[1], sys.argv[2]

with sync_playwright() as p:
    context = p.chromium.launch_persistent_context(profile, headless=True)
    page = context.new_page()
    try:
        page.goto(url, wait_until='commit')
    except Exception:
        pass  # nodul e oprit și nimic nu ține locul paginii
    try:
        page.wait_for_url('**_cn=1*', timeout=15000)
        page.wait_for_load_state('load')
    except Exception:
        pass
    try:
        seen = 'b1' if 'b1' in page.content() else 'fara-date'
    except Exception:
        seen = 'fara-pagina'
    print(page.url, seen)
    page.wait_for_timeout(500)
    context.close()
