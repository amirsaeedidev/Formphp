"""Developer-only local integration test. Requires a disposable fixture, never production.
DB_SETTINGS_TEST_RUNTIME must contain site/ and private/booking-config.php.
Synthetic accounts/databases are documented in tests/DATABASE-SETTINGS-TESTING.md.
"""
import os,re,json,subprocess,hashlib,time
from pathlib import Path
import requests,urllib3
urllib3.disable_warnings(urllib3.exceptions.InsecureRequestWarning)
runtime=Path(os.environ['DB_SETTINGS_TEST_RUNTIME']).resolve();site=runtime/'site';config=runtime/'private/booking-config.php'
assert site.resolve()!=Path(__file__).resolve().parents[1] and (site/'app/DatabaseSettings.php').is_file()
base='https://127.0.0.1:8443';endpoint='/zpanel/api/database-settings.php';env=dict(os.environ,APP_CONFIG_FILE=str(config));checks=[]
for k in ['DB_HOST','DB_PORT','DB_NAME','DB_USER','DB_PASS','DB_CHARSET']:env.pop(k,None)
def php(code,extra=None):
 e=env| (extra or {});p=subprocess.run(['php','-r',code],env=e,capture_output=True,text=True,check=True);return p.stdout
boot='require '+json.dumps(str(site/'app/bootstrap.php'))+';'
def cfg():return json.loads(php('echo json_encode(require '+json.dumps(str(config))+');'))
assert cfg()['DB_NAME']=='booking_test_db_admin'
def ok(label,value,detail=''):
 print(('PASS' if value else 'FAIL')+': '+label,flush=True);checks.append(label)
 if not value:raise AssertionError(str(detail)[:800])
def sql(q):return subprocess.run(['sudo','mariadb','-NBe',q],check=True,capture_output=True,text=True).stdout
def reset_limit():
 for f in (site/'storage').glob('.db-settings-rate-*.json'):f.unlink()
def login(user='test_owner',password='TestOwnerPassword8!',url=base):
 s=requests.Session();s.verify=False;r=s.get(url+'/zpanel/login.php');csrf=re.search('name="csrf" value="([^"]+)"',r.text)[1];s.post(url+'/zpanel/login.php',data={'username':user,'password':password,'csrf':csrf});r=s.get(url+'/zpanel/index.php');token=re.search('name="csrf-token" content="([^"]+)"',r.text)[1];return s,token
s,token=login();h={'X-CSRF-Token':token};secrets=['db_owner_a','db_owner_b','SyntheticA-Pass8!','SyntheticB-Pass8!']
def post(data):
 r=s.post(base+endpoint,json={'owner_password':'TestOwnerPassword8!'}|data,headers=h);ok('response does not echo credentials',all(v not in r.text for v in secrets),r.text);return r
r=requests.post(base+endpoint,json={},verify=False);ok('unauthenticated endpoint denied',r.status_code==401)
r=s.get(base+'/zpanel/settings.php');ok('owner form renders without stored user/password',r.status_code==200 and 'databaseSettingsForm' in r.text and all(v not in r.text for v in secrets))
for role in ['manager','operator']:
 other,t=login('test_'+role,'SyntheticRolePass8!');r=other.post(base+endpoint,json={},headers={'X-CSRF-Token':t});ok(role+' cannot change database settings',r.status_code==403)
 r=other.get(base+'/zpanel/settings.php');ok(role+' never sees database credentials form','databaseSettingsForm' not in r.text)
r=s.get(base+endpoint);ok('GET cannot change configuration',r.status_code==405)
r=s.post(base+endpoint,json={'action':'test'});ok('missing CSRF denied',r.status_code==419)
plain,pt=login(url='http://127.0.0.1:8080');r=plain.post('http://127.0.0.1:8080'+endpoint,json={'action':'test'},headers={'X-CSRF-Token':pt});ok('authenticated plaintext HTTP cannot submit credentials',r.status_code==403)
reset_limit();original=config.read_bytes();r=post({'action':'test','owner_password':'wrong'});ok('owner password reauthentication required',r.status_code==422 and config.read_bytes()==original)
for payload in [{'DB_HOST':'169.254.169.254'},{'DB_HOST':'evil.example.com'},{'DB_PORT':'6379'},{'DB_NAME':'a;charset=latin1'},{'DB_USER':['array']},{'DB_PASS':'wrong'}]:
 r=post({'action':'test'}|payload);ok('invalid/unsafe connection fails without modifying active config',r.status_code==422 and config.read_bytes()==original)
r=post({'action':'test'});r=post({'action':'test'});ok('hard rate limit works with optional limits off',r.status_code==429);reset_limit()
r=post({'action':'test','DB_NAME':'booking_test_db_empty'});ok('empty database can be tested but cannot be applied',r.status_code==200 and not r.json()['ready'] and not r.json()['test_token'])
r=post({'action':'test','DB_USER':'db_readonly','DB_PASS':'SyntheticRO-Pass8!'});ok('read-only MySQL account cannot replace working connection',r.status_code==200 and not r.json()['ready'])
r=post({'action':'apply','test_token':'0'*48,'confirm_change':True});ok('apply without successful matching test is rejected',r.status_code==422 and config.read_bytes()==original)
r=post({'action':'test'});ok('blank secret inputs preserve current credentials',r.status_code==200 and r.json()['ready'],r.text);proof=r.json()['test_token']
r=post({'action':'apply','test_token':proof,'confirm_change':True,'DB_USER':'db_owner_b','DB_PASS':'SyntheticB-Pass8!'});ok('test token is bound to exact candidate',r.status_code==422 and config.read_bytes()==original)
r=post({'action':'test'});proof=r.json()['test_token'];config.write_bytes(original+b'\n');r=post({'action':'apply','test_token':proof,'confirm_change':True});ok('concurrent external config edit invalidates proof',r.status_code==422);config.write_bytes(original);reset_limit()
# Exact comparison blocks a structurally valid but unrelated/stale database.
spec=json.loads((site/'database/archive-schema.json').read_text());tables=list(spec)
def clone():
 sql('SET FOREIGN_KEY_CHECKS=0;'+''.join('DROP TABLE IF EXISTS booking_test_db_clone.`'+t+'`;' for t in reversed(tables)))
 for t in tables:
  ddl=sql('SHOW CREATE TABLE booking_test_db_admin.`'+t+'`').rstrip().split('\t',1)[1].replace('\\n','\n').replace('\\t','\t')
  sql('USE booking_test_db_clone; SET FOREIGN_KEY_CHECKS=0;'+ddl+';')
 for t in tables:
  cols=','.join('`'+c+'`' for c in spec[t]['columns']);sql('SET FOREIGN_KEY_CHECKS=0; INSERT INTO booking_test_db_clone.`'+t+'` ('+cols+') SELECT '+cols+' FROM booking_test_db_admin.`'+t+'`;')
clone();sql("UPDATE booking_test_db_clone.settings SET setting_value='DIFFERENT' WHERE setting_key='brand_name'")
r=post({'action':'test','DB_NAME':'booking_test_db_clone'});ok('prepared clone schema passes read-only probe',r.status_code==200 and r.json()['ready'],r.text)
r=post({'action':'apply','DB_NAME':'booking_test_db_clone','test_token':r.json()['test_token'],'confirm_change':True});ok('different target data cannot silently replace the live site',r.status_code==422 and config.read_bytes()==original,r.text)
# Rotating credentials for the same database changes only the private file and session generation.
reset_limit();fingerprint=php(boot+'echo json_encode(App\\DataArchive::fingerprints(App\\Database::connection()));')
r=post({'action':'test','DB_USER':'db_owner_b','DB_PASS':'SyntheticB-Pass8!'});proof=r.json()['test_token'];r=post({'action':'apply','DB_USER':'db_owner_b','DB_PASS':'SyntheticB-Pass8!','test_token':proof,'confirm_change':True});ok('valid credential rotation commits successfully',r.status_code==200 and r.json()['success'],r.text)
ok('private config preserves unrelated keys',cfg()['DB_USER']=='db_owner_b' and cfg()['PRESERVED_SETTING']=={'a':"quote' and \\ slash"})
ok('private config is mode 600',config.stat().st_mode&0o777==0o600)
ok('config and database backups exist outside webroot',bool(list(config.parent.glob('*.before-*.php'))) and bool(list(config.parent.glob('database-before-*.mbbackup'))))
ok('all database records unchanged by saving credentials',fingerprint==php(boot+'echo json_encode(App\\DataArchive::fingerprints(App\\Database::connection()));'))
r=s.get(base+'/zpanel/settings.php',allow_redirects=False);ok('saving invalidates existing owner session',r.status_code==302)
s,token=login();h={'X-CSRF-Token':token};reset_limit();clone()
r=post({'action':'test','DB_NAME':'booking_test_db_clone'});proof=r.json()['test_token'];r=post({'action':'apply','DB_NAME':'booking_test_db_clone','test_token':proof,'confirm_change':True});ok('complete matching clone can be selected without moving or deleting data',r.status_code==200 and cfg()['DB_NAME']=='booking_test_db_clone',r.text)
s,token=login();h={'X-CSRF-Token':token};r=s.get(base+'/zpanel/settings.php');ok('next request uses new database and owner can log in',r.status_code==200 and 'databaseSettingsForm' in r.text)
raw=''.join(p.read_text(errors='replace') for p in (site/'storage/logs').glob('*') if p.is_file());ok('server logs contain no MySQL credentials',all(x not in raw for x in secrets))
for path in ['/app/DatabaseSettings.php','/storage/logs/database-settings.jsonl','/storage/.db-settings-rate-1.json']:
 r=s.get(base+path);ok('private settings path blocked '+path,r.status_code in [403,404])
print('All '+str(len(checks))+' database-settings checks passed. Local synthetic accounts/databases only.')
