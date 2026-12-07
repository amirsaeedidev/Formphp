"""Local Apache HTTPS + MySQL fixture only. Does not call live SMS/payment services."""
import os,re,json,subprocess,hashlib,concurrent.futures
from pathlib import Path
import requests,urllib3
urllib3.disable_warnings(urllib3.exceptions.InsecureRequestWarning)
home=Path(os.environ['FRESH_TEST_HOME']).resolve();public=home/'public_html';key=Path(os.environ['FRESH_TEST_KEY_FILE']).read_text().strip();base='https://127.0.0.1:8443';n=0
assert public!=Path(__file__).resolve().parents[1] and (public/'storage/.setup-access.json').is_file()
def ok(label,value,detail=''):
 global n
 print(('PASS' if value else 'FAIL')+': '+label,flush=True)
 if not value:raise AssertionError(str(detail)[:1000])
 n+=1
def sql(query):return subprocess.run(['sudo','mariadb','-NBe',query],check=True,capture_output=True,text=True).stdout.strip()
def count(db):
 assert db.startswith('booking_test_');return int(sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='"+db+"'"))
def page(prefix='',http=False):
 s=requests.Session();s.verify=False;url=('http://127.0.0.1:8081' if http else base)+prefix;r=s.get(url+'/setup.php');m=re.search('name="csrf" value="([a-f0-9]+)"',r.text);assert m,r.text[:500];return s,url,m[1]
def payload(csrf,db='booking_test_fresh_root'):
 return {'csrf':csrf,'install_key':key,'DB_HOST':'localhost','DB_NAME':db,'DB_USER':'booking_test_user','DB_PASS':'TestOnlySql8!','owner_username':'test_owner','owner_password':'TestOwnerPassword8!','owner_password_confirm':'TestOwnerPassword8!','owner_name':'مدیر آزمون','brand_name':'نصب واقعی فارسی','service_name':'خدمت اولیه فارسی','price_toman':'300000','duration_minutes':'60','shift_start':'09:00','shift_end':'22:00','days[]':['0','1','2','3','4','5','6'],'confirm_install':'1'}
s,url,csrf=page();r=s.get(url+'/zpanel/login.php',allow_redirects=False);ok('panel before database redirects to setup',r.status_code==302 and r.headers['Location']=='/setup.php',r.headers)
r=s.get(url+'/',allow_redirects=False);ok('public entry before installation has no database crash',r.status_code==302)
r=s.get(url+'/api/config.php');ok('public API before setup returns safe 503',r.status_code==503 and not r.json()['success'])
for path in ['/storage/.setup-access.json','/app/FreshSetup.php','/database/schema.sql','/docs/SMS_PATTERN_NORMAL_SPEC.md']:
 r=s.get(url+path);ok('Apache actually blocks private installer path '+path,r.status_code in [403,404])
r=s.get(url+'/setup.php');ok('setup never exposes private key, database or owner passwords',all(secret not in r.text for secret in [key,'TestOnlySql8!','TestOwnerPassword8!']))
r=s.post(url+'/setup.php',data=payload('wrong'),allow_redirects=False);ok('setup requires CSRF before any database work',r.status_code==419 and count('booking_test_fresh_root')==0)
plain=requests.Session();purl='http://127.0.0.1:8081';pc=csrf;r=plain.get(purl+'/setup.php');ok('plaintext setup never displays credential inputs',r.status_code==403 and 'name="DB_PASS"' not in r.text);r=plain.post(purl+'/setup.php',data=payload(pc),allow_redirects=False);ok('plaintext installation blocked even with correct key',r.status_code==403 and count('booking_test_fresh_root')==0)
for label,change in [('wrong setup key',{'install_key':'not-the-key'}),('SSRF host',{'DB_HOST':'169.254.169.254'}),('DSN injection',{'DB_NAME':'booking_test_x;charset=latin1'}),('wrong DB password',{'DB_PASS':'WrongPassword8!'}),('weak owner password',{'owner_password':'short','owner_password_confirm':'short'}),('mismatched owner confirmation',{'owner_password_confirm':'NotMatching8!'}),('missing consent',{'confirm_install':'0'})]:
 r=s.post(url+'/setup.php',data=payload(csrf)|change,allow_redirects=False);ok(label+' rejected before schema creation',r.status_code==422 and count('booking_test_fresh_root')==0,r.text[:500]);ok(label+' never echoed sensitive input',all(x not in r.text for x in [key,'TestOnlySql8!','TestOwnerPassword8!']))
r=s.post(url+'/setup.php',data=payload(csrf)|{'install_key':'bad'},allow_redirects=False);r=s.post(url+'/setup.php',data=payload(csrf),allow_redirects=False);ok('mandatory pre-database rate limit',r.status_code==429 and count('booking_test_fresh_root')==0)
(public/'storage/.setup-rate.json').unlink()
r=s.post(url+'/setup.php',data=payload(csrf)|{'DB_USER':'booking_test_ro','DB_PASS':'TestOnlyRead8!'},allow_redirects=False);ok('insufficient grants blocked before DDL',r.status_code==422 and count('booking_test_fresh_root')==0)
r=s.post(url+'/setup.php',data=payload(csrf,'booking_test_fresh_collision'),allow_redirects=False);ok('nonempty database refused and its data retained',r.status_code==422 and sql('SELECT id FROM booking_test_fresh_collision.preserve_me')=='42')
# Failure to create a private directory must never fall back to a public credential file.
mode=home.stat().st_mode&0o777
try:
 home.chmod(0o500);r=s.post(url+'/setup.php',data=payload(csrf),allow_redirects=False)
 ok('unwritable private parent blocks install without public config fallback',r.status_code==422 and count('booking_test_fresh_root')==0 and not (public/'booking-config.php').exists())
finally:home.chmod(mode)
# Cross-web-root MySQL lock: independent connection holds the same server-side lock.
lock_name='booking_fresh_'+hashlib.sha256(b'booking_test_fresh_root').hexdigest()[:48]
code="$p=new PDO('mysql:host=localhost;dbname=booking_test_fresh_root','booking_test_user','TestOnlySql8!');$q=$p->prepare('SELECT GET_LOCK(?,0)');$q->execute(["+json.dumps(lock_name)+"]);echo $q->fetchColumn().PHP_EOL;flush();fgets(STDIN);"
proc=subprocess.Popen(['php','-r',code],stdin=subprocess.PIPE,stdout=subprocess.PIPE,text=True)
try:
 assert proc.stdout.readline().strip()=='1'
 r=s.post(url+'/setup.php',data=payload(csrf),allow_redirects=False)
 ok('server-side lock prevents another web root installing the same database',r.status_code==422 and count('booking_test_fresh_root')==0)
finally:proc.communicate('release\n',timeout=10)
# Finish root install entirely over HTTPS: no APP_CONFIG_FILE or DB environment is configured.
r=s.post(url+'/setup.php',data=payload(csrf),allow_redirects=False);ok('root fresh installation completes over HTTPS',r.status_code==303 and r.headers['Location']=='/zpanel/login.php',r.text)
ok('real schema contains all 19 application tables',count('booking_test_fresh_root')==19)
ok('only the chosen owner exists',sql("SELECT username FROM booking_test_fresh_root.admins")=='test_owner')
ok('initial hours and real service populated',sql('SELECT COUNT(*) FROM booking_test_fresh_root.business_hours')=='7' and sql('SELECT price_toman FROM booking_test_fresh_root.services')=='300000')
pointer=json.loads((public/'storage/.config-location.json').read_text());cfg=Path(pointer['path']);ok('config created automatically outside entire public_html',cfg.is_file() and not cfg.is_relative_to(public) and cfg.stat().st_mode&0o777==0o600)
ok('application key generated freshly and privately',(public/'storage/.app-key').is_file() and (public/'storage/.app-key').stat().st_mode&0o777==0o600)
ok('no active SQLite dependency or delivered SQLite file',not (public/'storage/app.sqlite').exists())
for suffix in ['/setup.php','/zpanel/login.php']:
 r=s.get(url+suffix,allow_redirects=False);ok('post-install '+suffix+' has expected state',r.status_code==(404 if suffix=='/setup.php' else 200))
r=s.post(url+'/setup.php',data=payload(csrf),allow_redirects=False);ok('replay cannot create another owner or overwrite installation',r.status_code==404 and sql('SELECT COUNT(*) FROM booking_test_fresh_root.admins')=='1')
# Missing marker must never reopen setup once the private config pointer is committed.
marker=public/'storage/.fresh-installed';value=marker.read_bytes();marker.unlink();r=s.get(url+'/setup.php');ok('deleting marker alone does not reopen setup',r.status_code==404);marker.write_bytes(value);marker.chmod(0o600)
r=s.get(url+'/api/config.php');j=r.json();ok('public API reads fresh brand and service from MySQL',r.status_code==200 and j['brand']['name']=='نصب واقعی فارسی' and j['services'][0]['name']=='خدمت اولیه فارسی',r.text)
ok('public configuration contains no MySQL credentials',all(x not in r.text for x in ['booking_test_user','TestOnlySql8!',key]))
# Subdirectory discovery and two racing installers; each has its own session.
a,sub,ca=page('/booking');b,_,cb=page('/booking')
r=a.get(sub+'/zpanel/login.php',allow_redirects=False);ok('subfolder panel finds its own setup URL',r.status_code==302 and r.headers['Location']=='/booking/setup.php',r.headers)
def send(args):
 sess,token=args;return sess.post(sub+'/setup.php',data=payload(token,'booking_test_fresh_sub'),allow_redirects=False).status_code
with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:codes=list(pool.map(send,[(a,ca),(b,cb)]))
ok('concurrent setup has one winner and no second installation',codes.count(303)==1 and all(c in [303,404,422] for c in codes),codes)
ok('subfolder installation creates one owner and complete schema',count('booking_test_fresh_sub')==19 and sql('SELECT COUNT(*) FROM booking_test_fresh_sub.admins')=='1')
subcfg=Path(json.loads((public/'booking/storage/.config-location.json').read_text())['path']);ok('subfolder config is outside parent public tree and separate from root',subcfg.is_file() and not subcfg.is_relative_to(public) and subcfg!=cfg)
r=a.get(sub+'/api/config.php');ok('subfolder APIs work without editing paths/environment',r.status_code==200 and r.json()['success'],r.text)
# Simulated publication crash: verified DB/private file/state survive, only publication steps are absent.
c,rec,cc=page('/recovery');r=c.post(rec+'/setup.php',data=payload(cc,'booking_test_fresh_recover'),allow_redirects=False);ok('recovery fixture initially installs',r.status_code==303,r.text)
rs=public/'recovery/storage';before=sql('SELECT password_hash FROM booking_test_fresh_recover.admins');(rs/'.config-location.json').unlink();(rs/'.fresh-installed').unlink()
c,rec,cc=page('/recovery');r=c.post(rec+'/setup.php',data=payload(cc,'booking_test_fresh_recover')|{'owner_password':'WrongOwnerPassword8!','owner_password_confirm':'WrongOwnerPassword8!'},allow_redirects=False);ok('interrupted install recovery requires the original owner password',r.status_code==422 and before==sql('SELECT password_hash FROM booking_test_fresh_recover.admins'));r=c.post(rec+'/setup.php',data=payload(cc,'booking_test_fresh_recover'),allow_redirects=False);ok('verified interrupted install resumes without re-running DDL or resetting owner',r.status_code==303 and before==sql('SELECT password_hash FROM booking_test_fresh_recover.admins'),r.text)
# Runtime config lookup also works in CLI/cron with no special env variables.
code='require '+json.dumps(str(public/'scripts/mysql-bootstrap.php'))+';echo App\\Config::get("DB_NAME");'
p=subprocess.run(['php','-r',code],capture_output=True,text=True,check=True);ok('CLI/cron automatically reads the same private config',p.stdout=='booking_test_fresh_root')
for path in ['/storage/.config-location.json','/storage/.fresh-install-state.json','/storage/.app-key','/storage/.fresh-installed']:
 r=s.get(url+path);ok('Apache blocks installed private state '+path,r.status_code in [403,404])
logs=''.join(p.read_text(errors='replace') for p in (public/'storage/logs').glob('*') if p.is_file());ok('application logs do not contain installation/DB/owner secrets',all(x not in logs for x in [key,'TestOnlySql8!','TestOwnerPassword8!']))
print(f'All {n} fresh-installer integration checks passed. Real local Apache/PHP/MySQL; no external SMS/payment sent.')
