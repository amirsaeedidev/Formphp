"""Local disposable-fixture filesystem and cross-process locking checks."""
import os,json,subprocess,time
from pathlib import Path
r=Path(os.environ['DB_SETTINGS_TEST_RUNTIME']).resolve();site=r/'site';config=r/'private/booking-config.php';assert site!=Path(__file__).resolve().parents[1]
env=dict(os.environ,APP_CONFIG_FILE=str(config));n=0
for k in ['DB_HOST','DB_PORT','DB_NAME','DB_USER','DB_PASS','DB_CHARSET']:env.pop(k,None)
bootstrap='require '+json.dumps(str(site/'scripts/mysql-bootstrap.php'))+';'
def run(code,extra=None):return subprocess.run(['php','-r',code],env=env|(extra or {}),capture_output=True,text=True,check=True).stdout
def ok(label,b):
 global n
 assert b,label;n+=1;print('PASS: '+label)
values=json.loads(run('echo json_encode(require '+json.dumps(str(config))+');'));assert values['DB_NAME'].startswith('booking_test_')
def status(extra=None):return json.loads(run(bootstrap+'$_SERVER["DOCUMENT_ROOT"]='+json.dumps(str(site))+';echo json_encode(App\\DatabaseSettings::status());',extra))
ok('private writable config accepted',status()['editable'])
ok('environment-controlled credentials cannot be silently overwritten',not status({'DB_USER':'db_owner_b'})['editable'])
config.chmod(0o644);ok('world-readable credential file rejected',not status()['editable']);config.chmod(0o600)
config.chmod(0o400);ok('non-writable credential file rejected',not status()['editable']);config.chmod(0o600)
link=config.parent/'symlink-test.php';link.symlink_to(config);ok('symlink config rejected',not status({'APP_CONFIG_FILE':str(link)})['editable']);link.unlink()
public=site/'storage/test-config.php';public.write_bytes(config.read_bytes());public.chmod(0o600);ok('config inside document root rejected',not status({'APP_CONFIG_FILE':str(public)})['editable']);public.unlink()
# The old code opened PDO before taking its shared lock; this test would return the stale user.
original=config.read_bytes();boot='require '+json.dumps(str(site/'app/bootstrap.php'))+';';cp=json.dumps(str(config))
writer=boot+'App\\Database::exclusive(function(){echo "LOCKED\\n";flush();usleep(1800000);$path='+cp+';$v=require $path;$v["DB_USER"]="db_owner_a";$v["DB_PASS"]="SyntheticA-Pass8!";$tmp=$path.".test-swap.php";file_put_contents($tmp,"<?php return ".var_export($v,true).";\\n");chmod($tmp,0600);rename($tmp,$path);});'
w=subprocess.Popen(['php','-r',writer],env=env,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True);assert w.stdout.readline().strip()=='LOCKED'
reader=bootstrap+'App\\Config::get("DB_USER");echo "CACHED\\n";flush();$p=App\\Database::connection();echo str_starts_with((string)$p->query("SELECT CURRENT_USER()")->fetchColumn(),"db_owner_a@")?"FRESH":"STALE";'
start=time.monotonic();p=subprocess.Popen(['php','-r',reader],env=env,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True);assert p.stdout.readline().strip()=='CACHED';result,error=p.communicate(timeout=15);wout,werror=w.communicate(timeout=15)
ok('reader waits during exclusive connection change',time.monotonic()-start>1 and p.returncode==0 and not error and not werror)
ok('waiting reader reloads credentials before opening PDO',result=='FRESH');config.write_bytes(original);config.chmod(0o600)
stale=boot+'$path='+cp+';$v=require $path;$v["DB_USER"]="db_owner_a";$v["DB_PASS"]="SyntheticA-Pass8!";file_put_contents($path,"<?php return ".var_export($v,true).";\\n");$called=false;try{App\\Database::exclusive(function()use(&$called){$called=true;});}catch(RuntimeException){}echo $called?"UNSAFE":"BLOCKED";'
try:ok('stale exclusive callback cannot restore/write using a superseded connection',run(stale)=='BLOCKED')
finally:config.write_bytes(original);config.chmod(0o600)
print(f'All {n} filesystem and connection-lock checks passed.')
