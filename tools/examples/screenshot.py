"""Ingelogd (cookies van tools/browser.sh) een scherm van de app openen. python3 screenshot.py [route] [uit.png] [page_id]"""
import asyncio, json, os, sys
from playwright.async_api import async_playwright

ROUTE = sys.argv[1] if len(sys.argv) > 1 else 'oefeningen'
OUT = sys.argv[2] if len(sys.argv) > 2 else 'scherm.png'
PAGE = sys.argv[3] if len(sys.argv) > 3 else '5'


async def main():
    async with async_playwright() as p:
        b = await p.chromium.launch()
        c = await b.new_context(viewport={'width': 1400, 'height': 950})
        ck = json.load(open(os.environ['OBC_COOKIES']))
        await c.add_cookies([dict(name=x['name'], value=x['value'], domain='127.0.0.1', path='/') for x in ck])
        pg = await c.new_page()
        errs = []
        pg.on('pageerror', lambda e: errs.append(str(e)))
        await pg.goto(f'http://127.0.0.1:8081/?page_id={PAGE}#/{ROUTE}')
        await pg.wait_for_timeout(3000)
        await pg.screenshot(path=OUT, full_page=True)
        print('fouten:', errs)
        await b.close()

asyncio.run(main())
