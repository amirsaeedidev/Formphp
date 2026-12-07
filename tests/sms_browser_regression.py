"""ISOLATED SIMULATION ONLY. Needs Playwright on developer machine, not production.
Run against a fresh local runtime with the documented test-only factory replacement.
No real provider account may be configured in this environment.
"""
import os,json,re
from pathlib import Path
from urllib.parse import urlparse
from playwright.sync_api import sync_playwright
base=os.environ['SMS_TEST_URL'].rstrip('/')
assert os.environ.get('SMS_TEST_SIMULATED')=='1' and urlparse(base).hostname in ['localhost','127.0.0.1']
user=os.environ['SMS_TEST_USER'];password=os.environ['SMS_TEST_PASSWORD']
results=[]
def ok(label,condition,detail=''):
 print(('PASS' if condition else 'FAIL')+': '+label,flush=True);results.append({'test':label,'passed':bool(condition)})
 if not condition:raise AssertionError(str(detail)[:1200])
with sync_playwright() as p:
 browser=p.chromium.launch(headless=True,args=['--no-sandbox']);context=browser.new_context(viewport={'width':1440,'height':1000});page=context.new_page();errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
 r=context.request.post(base+'/zpanel/api/sms-test.php',data={});ok('SMS test requires authentication',r.status==401,r.text())
 page.goto(base+'/zpanel/login.php');page.locator('[name=username]').fill(user);page.locator('[name=password]').fill(password)
 with page.expect_navigation():page.locator('button[type=submit]').click()
 page.goto(base+'/zpanel/settings.php');page.wait_for_selector('#smsTestForm');token=page.locator('meta[name=csrf-token]').get_attribute('content')
 ok('SMS settings and test form render',page.locator('#sms-patterns').count()==1 and page.locator('#smsTestForm').count()==1)
 html=page.content();secrets=['PRIVATE_TEST_USERNAME','PRIVATE_TEST_API_KEY','PRIVATE_TEST_LOGIN_PASSWORD','PRIVATE_EXTRA_SECRET']
 ok('No credentials in HTML',all(x not in html for x in secrets))
 ok('Username, APIKey and password inputs empty',all(page.locator('[name='+x+']').input_value()=='' for x in ['sms_username','sms_api_key','sms_password']))
 ok('Secret JSON extras redacted', '[REDACTED]' in page.locator('[name=sms_extra_params]').input_value())
 headers={'X-CSRF-Token':token,'Content-Type':'application/json'}
 def post(path,payload):return context.request.post(base+path,data=json.dumps(payload),headers=headers)
 r=context.request.post(base+'/zpanel/api/sms-test.php',data=json.dumps({'confirm_send':True}),headers={'Content-Type':'application/json'});ok('SMS test rejects missing CSRF',r.status==419,r.text())
 r=post('/zpanel/api/sms-test.php',{'confirm_send':False});ok('SMS test requires explicit cost confirmation',r.status==422,r.text())
 # Preserve original service form and secrets when submitting blank credential inputs.
 form=page.locator('form[data-type=sms]');values=form.evaluate('(f)=>Object.fromEntries(new FormData(f).entries())')
 r=post('/zpanel/api/settings.php',{'type':'sms','values':values});ok('Existing SMS form saves blank credentials safely',r.status==200 and r.json()['success'],r.text())
 r=post('/zpanel/api/settings.php',{'type':'sms_patterns','values':{'sms_mode':'pattern','sms_pattern_transport':'rest','body_id_customer':101,'body_id_admin':102,'body_id_cancel':103,'body_id_reschedule':104,'body_id_reminder':105}});ok('Five independent body IDs save through real API',r.status==200,r.text())
 page.reload();page.wait_for_selector('#sms-patterns');ok('Pattern mode and body IDs persist in UI',page.locator('[name=sms_mode]').input_value()=='pattern' and page.locator('[name=body_id_customer]').input_value()=='101')
 ok('Secrets still not exposed after save',all(x not in page.content() for x in secrets))
 # Advanced JSON path can return mode to normal without stale sms_mode shadowing it.
 form=page.locator('form[data-type=sms]');values=form.evaluate('(f)=>Object.fromEntries(new FormData(f).entries())');extra=json.loads(values['sms_extra_params']);extra.pop('mode',None);values['sms_extra_params']=json.dumps(extra)
 r=post('/zpanel/api/settings.php',{'type':'sms','values':values});ok('JSON mode omission restores normal',r.status==200,r.text())
 page.reload();page.wait_for_selector('#sms-patterns');ok('No stale mode conflict between forms',page.locator('[name=sms_mode]').input_value()=='normal')
 token=page.locator('meta[name=csrf-token]').get_attribute('content');headers['X-CSRF-Token']=token
 # Actual browser submit, fetch, CSRF, provider response and visible outcome.
 tf=page.locator('#smsTestForm');tf.locator('[name=recipient]').fill('09123456789');tf.locator('[name=text]').fill('تست عادی فارسی');tf.locator('[name=confirm_send]').check()
 with page.expect_response('**/zpanel/api/sms-test.php') as response:tf.locator('button[type=submit]').click()
 rr=response.value;data=rr.json();ok('Browser Normal test accepted through queue/provider',rr.status==200 and data['success'],data)
 page.wait_for_function("document.querySelector('#smsTestResult').textContent.includes('پذیرفته')");ok('Test result displayed and confirmation reset',not tf.locator('[name=confirm_send]').is_checked())
 tf.locator('[name=mode]').select_option('pattern');ok('Pattern test reveals body ID and count',tf.locator('[name=body_id]').is_visible() and tf.locator('[name=body_id]').get_attribute('required') is not None)
 tf.locator('[name=body_id]').fill('11111');tf.locator('[name=expected_count]').fill('3');tf.locator('[name=text]').fill('علی رضایی;۱۴۰۵/۰۶/۱۸;۱۴:۳۰');tf.locator('[name=confirm_send]').check()
 with page.expect_response('**/zpanel/api/sms-test.php') as response:tf.locator('button[type=submit]').click()
 rr=response.value;data=rr.json();ok('Browser REST pattern test accepted',rr.status==200 and data['success'],data)
 payload=rr.request.post_data_json;original_id=data['log_id'];r=post('/zpanel/api/sms-test.php',payload);ok('Repeated test nonce cannot send duplicate',r.status==200 and r.json()['duplicate'] and r.json()['log_id']==original_id,r.text())
 # SOAP2 is opt-in and uses same test UI.
 tf.locator('[name=transport]').select_option('soap2');tf.locator('[name=confirm_send]').check()
 with page.expect_response('**/zpanel/api/sms-test.php') as response:tf.locator('button[type=submit]').click()
 rr=response.value;ok('Browser SOAP2 test accepted',rr.status==200 and rr.json()['success'],rr.text())
 bad={'mode':'pattern','recipient':'09123456789','body_id':0,'text':'a;b','nonce':'e'*32,'confirm_send':True}
 r=post('/zpanel/api/sms-test.php',bad);ok('API rejects invalid Body ID before sending',r.status==422 and 'Body ID' in r.json()['message'],r.text())
 r=post('/zpanel/api/sms-test.php',dict(bad,body_id=123));ok('Hard rate limit applies even when general security limits are off',r.status==429,r.text())
 # Screenshot only nonsecret settings, not the entire customer/credentials form.
 artifact=Path(os.environ.get('SMS_TEST_ARTIFACTS','sms-test-artifacts'));artifact.mkdir(parents=True,exist_ok=True)
 page.locator('#sms-patterns').screenshot(path=str(artifact/'sms-patterns-desktop.png'),style='.admin-topbar,.admin-topbar *{visibility:hidden!important}')
 page.set_viewport_size({'width':390,'height':844});page.locator('#sms-patterns').scroll_into_view_if_needed();page.locator('#sms-patterns').screenshot(path=str(artifact/'sms-patterns-mobile.png'),style='.admin-topbar,.admin-topbar *{visibility:hidden!important}')
 ok('Mobile page has no horizontal overflow',page.evaluate('document.documentElement.scrollWidth <= innerWidth+1'))
 ok('No browser JavaScript runtime errors',not errors,errors)
 r=context.request.get(base+'/zpanel/sms.php');ok('SMS log page renders Normal/REST/SOAP2 labels',r.status==200 and 'Body ID' in r.text() and 'SOAP2' in r.text(),r.text()[:500])
 for path in ['/storage/logs/sms-provider-2026-09-08.jsonl','/app/Sms/MelipayamakProvider.php','/tests/fixtures/sms_fake_factory.php']:
  r=context.request.get(base+path);ok('Private SMS file denied '+path,r.status in [403,404],r.status)
 r=context.request.get(base+'/zpanel/api/sms-test.php');ok('Authenticated GET cannot trigger an SMS',r.status==405,r.text())
 if os.environ.get('SMS_TEST_OPERATOR'):
  other=browser.new_context();op=other.new_page();op.goto(base+'/zpanel/login.php');op.locator('[name=username]').fill(os.environ['SMS_TEST_OPERATOR']);op.locator('[name=password]').fill(os.environ['SMS_TEST_OPERATOR_PASSWORD'])
  with op.expect_navigation():op.locator('button[type=submit]').click()
  optoken=op.locator('meta[name=csrf-token]').get_attribute('content');r=other.request.post(base+'/zpanel/api/sms-test.php',data=json.dumps({'confirm_send':True}),headers={'X-CSRF-Token':optoken,'Content-Type':'application/json'});ok('Operator cannot send a charged SMS test',r.status==403,r.text())
  r=other.request.post(base+'/zpanel/api/settings.php',data=json.dumps({'type':'sms_patterns','values':{'sms_mode':'pattern'}}),headers={'X-CSRF-Token':optoken,'Content-Type':'application/json'});ok('Operator cannot edit pattern settings',r.status==403,r.text());other.close()
 browser.close()
print(json.dumps({'checks':len(results),'passed':True,'results':results},ensure_ascii=False,indent=2))
