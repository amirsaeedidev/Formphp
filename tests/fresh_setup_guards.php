<?php
/** Pure local state guards; no database, network or production filesystem changes. */
declare(strict_types=1);
$source=dirname(__DIR__);$base=sys_get_temp_dir().'/booking-fresh-guards-'.bin2hex(random_bytes(8));$root=$base.'/public_html';mkdir($root.'/app',0700,true);mkdir($root.'/storage',0700);copy($source.'/app/Config.php',$root.'/app/Config.php');copy($source.'/app/FreshSetup.php',$root.'/app/FreshSetup.php');require $root.'/app/Config.php';require $root.'/app/FreshSetup.php';$n=0;
function check(string $name,bool $value):void{global $n;if(!$value)throw new RuntimeException('FAIL: '.$name);$n++;echo "PASS: $name\n";}
$gate=$root.'/storage/.setup-access.json';$key=bin2hex(random_bytes(24));$valid=json_encode(['token_hash'=>hash('sha256',$key)]);
try{
 check('unprovisioned source cannot be installed by the first visitor',!App\FreshSetup::available());file_put_contents($gate,$valid);check('provisioned clean distribution offers setup',App\FreshSetup::available());App\FreshSetup::authorize($key);check('private installation code authenticates',true);
 try{App\FreshSetup::authorize('bad');$denied=false;}catch(RuntimeException){$denied=true;}check('wrong code never authenticates',$denied);
 foreach(['APP_CONFIG_FILE','DB_HOST','DB_PORT','DB_NAME','DB_USER','DB_PASS'] as $k){putenv($k.'=synthetic');try{check('existing '.$k.' environment prevents reopening setup',!App\FreshSetup::available());}finally{putenv($k);}}
 foreach(['.fresh-installed','.mysql-setup-complete','.config-location.json'] as $file){file_put_contents($root.'/storage/'.$file,'invalid-or-missing-config');check('closure marker '.$file.' fails closed even when target config is absent',!App\FreshSetup::available());unlink($root.'/storage/'.$file);}
 file_put_contents($base.'/booking-config.php','<?php return [];');check('legacy manual config prevents accidental fresh installation',!App\FreshSetup::available());unlink($base.'/booking-config.php');
 foreach(['not-json',json_encode(['token_hash'=>'short']),str_repeat('x',4097)] as $bad){file_put_contents($gate,$bad);check('malformed provisioned capability fails closed',!App\FreshSetup::available());}
 unlink($gate);file_put_contents($base.'/gate',$valid);symlink($base.'/gate',$gate);check('capability symlink is refused',!App\FreshSetup::available());unlink($gate);file_put_contents($gate,$valid);
 $pointer=$root.'/storage/.config-location.json';file_put_contents($pointer,'{}');try{App\Config::filePath();$denied=false;}catch(RuntimeException){$denied=true;}check('malformed private path never falls back silently',$denied);
 file_put_contents($base.'/config.php',"<?php return ['DB_NAME'=>'safe_test_name'];");file_put_contents($pointer,json_encode(['path'=>$base.'/config.php']));App\Config::reload();check('protected locator works without env or default filename',App\Config::get('DB_NAME')==='safe_test_name');
 $r=new ReflectionMethod(App\FreshSetup::class,'supportedVersion');foreach(['8.0.16'=>true,'8.4.0'=>true,'5.7.44'=>false,'10.6.0-MariaDB'=>true,'10.5.0-MariaDB'=>false,'invalid'=>false] as $v=>$expected)check('server prerequisite '.$v,$r->invoke(null,$v)===$expected);
 echo "All $n fresh-setup state guards passed.\n";
}finally{
 $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $p){if($p->isDir()&&!$p->isLink())rmdir($p->getPathname());else unlink($p->getPathname());}rmdir($base);
}
