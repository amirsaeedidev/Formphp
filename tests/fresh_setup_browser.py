"""Browser fresh-install + owner settings verification, local fixture only."""
import os,json,re
from pathlib import Path
from playwright.sync_api import sync_playwright
key=Path(os.environ['FRESH_TEST_KEY_FILE']).read_text().strip();home=Path(os.environ['FRESH_TEST_HOME']).resolve();assert home/'public_html'!=Path(__file__).resolve().parents[1]
art=Path(os.environ['FRESH_TEST_ARTIFACTS']);art.mkdir(exist_ok=True,parents=True);n=0
def ok(label,b):
 global n
 assert b,label;n+=1;print('PASS: '+label,flush=True)
base='https://127.0.0.1:8443/browser'
with sync_playwright() as p:
 b=p.chromium.launch(args=['--no-sandbox']);context=b.new_context(ignore_https_errors=True,viewport={'width':1440,'height':1000});pg=context.new_page();errors=[];pg.on('pageerror',lambda e:errors.append(str(e)))
 pg.goto(base+'/zpanel/login.php');ok('browser reaches setup from panel with no database',pg.url.endswith('/browser/setup.php'))
 pg.screenshot(path=str(art/'fresh-install-desktop.png'),full_page=True);pg.set_viewport_size({'width':390,'height':844});pg.screenshot(path=str(art/'fresh-install-mobile.png'),full_page=True);ok('mobile setup has no horizontal overflow',pg.evaluate('document.documentElement.scrollWidth<=innerWidth+1'));pg.set_viewport_size({'width':1440,'height':1000})
 values={'install_key':key,'DB_NAME':'booking_test_fresh_browser','DB_USER':'booking_test_user','DB_PASS':'TestOnlySql8!','owner_username':'browser_owner','owner_password':'BrowserOwnerPass8!','owner_password_confirm':'BrowserOwnerPass8!','owner_name':'مالک مرورگر','brand_name':'رزرو واقعی مرورگر','service_name':'خدمت آزمون','price_toman':'120000','duration_minutes':'60'}
 for k,v in values.items():pg.locator('[name="'+k+'"]').fill(v)
 pg.locator('[name=confirm_install]').check()
 with pg.expect_navigation():pg.locator('button[type=submit]').click()
 ok('browser submits actual installer and reaches login',pg.url.endswith('/browser/zpanel/login.php'))
 pg.locator('[name=username]').fill('browser_owner');pg.locator('[name=password]').fill('BrowserOwnerPass8!')
 with pg.expect_navigation():pg.locator('button[type=submit]').click()
 ok('newly created owner authenticates in real panel','/login.php' not in pg.url and pg.locator('meta[name=csrf-token]').count()==1)
 pg.goto(base+'/zpanel/settings.php');ok('existing SMS and database settings forms available',pg.locator('#smsTestForm').count()==1 and pg.locator('#databaseSettingsForm').count()==1)
 f=pg.locator('#databaseSettingsForm');ok('auto-generated private config remains editable by owner',not f.locator('fieldset').is_disabled());ok('DB username and password not echoed',f.locator('[name=DB_USER]').input_value()=='' and f.locator('[name=DB_PASS]').input_value()=='')
 f.locator('[name=owner_password]').fill('BrowserOwnerPass8!')
 with pg.expect_response('**/database-settings.php') as reply:f.locator('button[value=test]').click()
 ok('owner tests automatically created connection without manual file config',reply.value.status==200 and reply.value.json()['ready'])
 pg.wait_for_function('!document.getElementById("applyDatabaseSettings").disabled');f.locator('[name=confirm_change]').check();pg.on('dialog',lambda d:d.accept())
 with pg.expect_response('**/database-settings.php') as reply:f.locator('button[value=apply]').click()
 ok('owner saves connection after fresh install',reply.value.status==200);pg.wait_for_url('**/login.php');ok('connection save invalidates browser session',pg.url.endswith('/browser/zpanel/login.php'))
 pg.goto(base+'/');ok('real public booking form renders after installation',pg.locator('body').inner_text()!='' and 'خطای پیش‌بینی‌نشده' not in pg.content());ok('no browser JavaScript errors',not errors)
 b.close()
print(f'All {n} fresh-install browser checks passed.')
