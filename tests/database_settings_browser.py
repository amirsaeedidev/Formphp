"""Real browser on the dedicated local HTTPS fixture only; synthetic credentials."""
from playwright.sync_api import sync_playwright
import os,json
from pathlib import Path
r=Path(os.environ['DB_SETTINGS_TEST_RUNTIME']).resolve();assert (r/'site').resolve()!=Path(__file__).resolve().parents[1]
for f in (r/'site/storage').glob('.db-settings-rate-*.json'):f.unlink()
art=Path(os.environ.get('DB_SETTINGS_TEST_ARTIFACTS',str(r/'screenshots')));art.mkdir(exist_ok=True,parents=True);n=0
def ok(label,b):
 global n
 assert b,label;n+=1;print('PASS: '+label,flush=True)
with sync_playwright() as p:
 b=p.chromium.launch(args=['--no-sandbox']);ctx=b.new_context(ignore_https_errors=True,viewport={'width':1440,'height':1000});page=ctx.new_page();errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
 page.goto('https://127.0.0.1:8443/zpanel/login.php');page.locator('[name=username]').fill('test_owner');page.locator('[name=password]').fill('TestOwnerPassword8!')
 with page.expect_navigation():page.locator('button[type=submit]').click()
 page.goto('https://127.0.0.1:8443/zpanel/settings.php');f=page.locator('#databaseSettingsForm');ok('owner UI visible',f.is_visible());ok('stored username/password not prefilled',f.locator('[name=DB_USER]').input_value()=='' and f.locator('[name=DB_PASS]').input_value()=='')
 ok('apply disabled before a successful test',f.locator('#applyDatabaseSettings').is_disabled());f.locator('[name=owner_password]').fill('TestOwnerPassword8!')
 with page.expect_response('**/api/database-settings.php') as reply:f.locator('button[value=test]').click()
 ok('browser test connects successfully',reply.value.status==200 and reply.value.json()['ready']);page.wait_for_function('!document.getElementById("applyDatabaseSettings").disabled');ok('ready test enables save',not f.locator('#applyDatabaseSettings').is_disabled())
 f.locator('[name=DB_NAME]').fill('booking_test_db_admin');ok('editing connection invalidates prior browser test',f.locator('#applyDatabaseSettings').is_disabled());f.locator('[name=DB_NAME]').fill('booking_test_db_clone')
 with page.expect_response('**/api/database-settings.php') as reply:f.locator('button[value=test]').click()
 page.wait_for_function('!document.getElementById("applyDatabaseSettings").disabled');f.locator('[name=confirm_change]').check();page.on('dialog',lambda d:d.accept())
 with page.expect_response('**/api/database-settings.php') as reply:f.locator('button[value=apply]').click()
 ok('browser apply commits matching database',reply.value.status==200);page.wait_for_url('**/login.php');ok('browser redirected to login after save',page.locator('[name=username]').is_visible())
 page.locator('[name=username]').fill('test_owner');page.locator('[name=password]').fill('TestOwnerPassword8!')
 with page.expect_navigation():page.locator('button[type=submit]').click()
 page.goto('https://127.0.0.1:8443/zpanel/settings.php');page.locator('#database-connection').screenshot(path=str(art/'database-settings-desktop.png'),style='.admin-topbar,.admin-topbar *{visibility:hidden!important}')
 page.set_viewport_size({'width':390,'height':844});page.locator('#database-connection').screenshot(path=str(art/'database-settings-mobile.png'),style='.admin-topbar,.admin-topbar *{visibility:hidden!important}');ok('mobile settings do not overflow horizontally',page.evaluate('document.documentElement.scrollWidth<=innerWidth+1'));ok('no JavaScript runtime errors',not errors);b.close()
print(f'All {n} browser checks passed.')
