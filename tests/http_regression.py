#!/usr/bin/env python3
"""Run ONLY against a disposable MySQL test installation; creates synthetic records.
Requires Python requests on the developer's machine, never on cPanel.
HTTP_TEST_URL must explicitly point to the test server. No production credentials.
"""
import os,re,json,requests,concurrent.futures
from datetime import datetime,timedelta
from zoneinfo import ZoneInfo
base=os.environ['HTTP_TEST_URL'].rstrip('/')
username=os.environ['HTTP_TEST_USER'];password=os.environ['HTTP_TEST_PASSWORD']
results=[]
def ok(label,condition,details=''):
 results.append({'test':label,'passed':bool(condition)})
 print(('PASS' if condition else 'FAIL')+': '+label,flush=True)
 if not condition:raise AssertionError(str(details)[:1000])
def csrf(text):
 m=re.search(r'name="csrf(?:-token)?" (?:value|content)="([^"]+)"',text);assert m;return m[1]
s=requests.Session();r=s.get(base+'/zpanel/login.php',timeout=15);token=csrf(r.text)
r=s.post(base+'/zpanel/login.php',data={'username':"' OR 1=1 --",'password':'wrong','csrf':token},allow_redirects=False,timeout=15)
ok('SQL injection cannot authenticate',r.status_code==200 and 'نام کاربری یا رمز' in r.text,r.text)
r=s.post(base+'/zpanel/login.php',data={'username':username,'password':password,'csrf':csrf(r.text)},allow_redirects=False,timeout=15)
ok('Login valid owner',r.status_code==302,r.text)
r=s.get(base+'/zpanel/index.php',timeout=15);ok('Dashboard HTML',r.status_code==200,r.text);token=csrf(r.text)
headers={'X-CSRF-Token':token}
def post(path,data,expected=200):
 r=s.post(base+path,json=data,headers=headers,timeout=30);ok(path+' '+str(data.get('action',data.get('type',''))),r.status_code==expected,r.text);return r
pages=['appointments','calendar','customers','payments','catalog','schedule','waiting-list','sms','reports','activity','settings']
for page in pages:
 r=s.get(base+'/zpanel/'+page+'.php',timeout=15);ok('Panel '+page,r.status_code==200 and 'SQLSTATE' not in r.text,r.text)
for path in ['/zpanel/api/dashboard.php?range=30&revenue_group=monthly','/zpanel/api/calendar.php','/zpanel/api/calendar.php?action=filters','/zpanel/api/schedule.php?action=weekly']:
 r=s.get(base+path,timeout=15);ok('GET '+path,r.status_code==200 and r.json().get('success'),r.text)
r=s.post(base+'/zpanel/api/catalog.php',json={'action':'save'},timeout=15);ok('Sensitive API rejects missing CSRF',r.status_code==419,r.text)
post('/zpanel/api/catalog.php',{'action':'save','name':'خدمت فارسی آزمون','pricing_mode':'fixed','price_toman':100000,'deposit_percent':0,'duration_minutes':60,'buffer_minutes':0,'active':True})
post('/zpanel/api/catalog.php',{'action':'save','name':'خدمت نامعتبر','price_toman':-10,'duration_minutes':0,'buffer_minutes':0},422)
r=s.post(base+'/zpanel/customers.php',data={'name':'مشتری فارسی','phone':'09123450001','notes':'یادداشت فارسی 😀','csrf':token},timeout=15);ok('Create customer Persian and emoji',r.status_code==200 and 'مشتری ذخیره شد' in r.text,r.text)
r=s.post(base+'/zpanel/customers.php',data={'name':'مشتری تکراری','phone':'09123450001','csrf':token},timeout=15);ok('Duplicate customer translated error',r.status_code==200 and 'قبلاً ثبت' in r.text and 'SQLSTATE' not in r.text,r.text)
post('/zpanel/api/settings.php',{'type':'general','values':{'brand_name':'برند فارسی آزمون','brand_subtitle':'ی و ک — 😀','admin_display_name':'مدیر آزمون','admin_phone':'','instagram_url':''}})
public=requests.Session();cfg=public.get(base+'/api/config.php',timeout=15).json();ok('Public API Persian settings',cfg['brand']['name']=='برند فارسی آزمون',cfg)
ok('Public API excludes service secrets',all(k not in json.dumps(cfg) for k in ['DB_PASS','password_hash','sms_password','bale_bot_token']),cfg)
date=(datetime.now(ZoneInfo('Asia/Tehran'))+timedelta(days=1)).strftime('%Y-%m-%d');sid=cfg['services'][0]['id'];pc=cfg['csrf_token']
r=public.get(base+'/api/slots.php',params={'date':date,'service_id':sid},timeout=15);ok('Slots API',r.status_code==200,r.text)
def book(session,name,phone,time,csrf_token):
 return session.post(base+'/api/submit.php',data={'name':name,'phone':phone,'date':date,'time':time,'service_id':sid,'payment_method':'card_transfer'},headers={'X-CSRF-Token':csrf_token},timeout=30)
r=book(public,'نام آزمون','invalid','09:00',pc);ok('Public validation rejects invalid phone',r.status_code==422,r.text)
r=public.post(base+'/api/submit.php',data={},timeout=15);ok('Public booking rejects missing CSRF',r.status_code==419,r.text)
r=book(public,'کاربر فارسی','09123450002','09:00',pc);ok('Create appointment via public form',r.status_code==201,r.text);tracking=r.json()['booking_id']
r=s.get(base+'/zpanel/appointments.php',params={'status':'all','q':tracking},timeout=15);ok('Appointment search/list',r.status_code==200 and tracking in r.text,r.text);aid=int(re.search(r'data-appointment-id="(\d+)"',r.text)[1])
post('/zpanel/api/action.php',{'action':'appointment_status','appointment_id':aid,'status':'confirmed'})
post('/zpanel/api/action.php',{'action':'appointment_reschedule','appointment_id':aid,'date':date,'time':'10:00'})
post('/zpanel/api/action.php',{'action':'appointment_status','appointment_id':aid,'status':'cancelled','reason':'لغو آزمایشی'})
# Real simultaneous requests, separate sessions: at most one appointment per slot.
def contender(i):
 c=requests.Session();cf=c.get(base+'/api/config.php',timeout=20).json()['csrf_token'];return book(c,'کاربر همزمان','0912345000'+str(i),'11:00',cf).status_code
with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:codes=list(pool.map(contender,[3,4]))
ok('Concurrent same-slot booking: one success, one conflict',sorted(codes)==[201,409],codes)
for q in ["' OR 1=1 --",'فارسی']:
 for page in ['customers','appointments']:
  r=s.get(base+'/zpanel/'+page+'.php',params={'status':'all','q':q,'sort':'appointment_desc','page':2},timeout=15);ok('Search/filter/pagination '+page+' '+q,r.status_code==200 and 'SQLSTATE' not in r.text,r.text)
for path in ['/zpanel/reports.php','/zpanel/api/dashboard.php?range=7','/zpanel/api/calendar.php?action=day&date='+date]:
 r=s.get(base+path,timeout=15);ok('Reports with populated data '+path,r.status_code==200,r.text)
# Backup download, tamper rejection, owner-password check, restore and session expiration.
r=post('/zpanel/api/settings.php',{'type':'backup'});name=r.json()['file']
r=s.get(base+'/zpanel/backup-file.php',params={'file':name},timeout=15);archive=r.content;ok('Download owner backup',r.status_code==200 and b'booking-data-v1' in archive,r.text)
anon=requests.get(base+'/zpanel/backup-file.php',params={'file':name},allow_redirects=False,timeout=15);ok('Backup requires authentication',anon.status_code in [302,401],anon.text)
post('/zpanel/api/backup.php',{'action':'restore_existing','file':name,'current_password':'wrong'},422)
r=s.post(base+'/zpanel/api/backup.php',data={'action':'upload_restore','current_password':password},files={'backup_file':('corrupt.mbbackup',archive[:-50],'application/octet-stream')},headers=headers,timeout=30);ok('Truncated uploaded backup rejected',r.status_code in [422,500] and not r.json()['success'],r.text)
post('/zpanel/api/settings.php',{'type':'general','values':{'brand_name':'پس از پشتیبان','admin_display_name':'مدیر آزمون'}})
post('/zpanel/api/backup.php',{'action':'restore_existing','file':name,'current_password':password})
r=s.get(base+'/zpanel/api/dashboard.php',timeout=15);ok('Restore invalidates authenticated session',r.status_code==401,r.text)
r=public.get(base+'/api/config.php',timeout=15);ok('Restore recovers saved Persian settings',r.json()['brand']['name']=='برند فارسی آزمون',r.text)
# Login again, delete created backup, logout.
r=s.get(base+'/zpanel/login.php',timeout=15);token=csrf(r.text)
r=s.post(base+'/zpanel/login.php',data={'username':username,'password':password,'csrf':token},timeout=15);token=csrf(r.text);headers={'X-CSRF-Token':token}
post('/zpanel/api/backup.php',{'action':'delete','file':name,'current_password':password})
r=s.post(base+'/zpanel/logout.php',data={'csrf':token},allow_redirects=False,timeout=15);ok('Logout',r.status_code==302,r.text)
r=s.get(base+'/zpanel/api/dashboard.php',timeout=15);ok('Logged-out API denied',r.status_code==401,r.text)
for path in ['/storage/app.sqlite','/storage/.app-key','/migration/source-v16.mbbackup','/BACKUP/'+name,'/database/schema.sql','/config-example/booking-config.example.php','/tools/export_sqlite.py','/scripts/install.php','/tests/mysql-test-bootstrap.php']:
 r=requests.get(base+path,timeout=15);ok('Private path blocked '+path,r.status_code in [403,404],r.status_code)
print(json.dumps({'passed':True,'checks':len(results),'results':results},ensure_ascii=False,indent=2))
