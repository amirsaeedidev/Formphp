<?php
declare(strict_types=1);
require __DIR__.'/mysql-test-bootstrap.php';
use App\Database;use App\DataArchive;use App\BackupService;use App\Settings;
function test(bool $ok,string $label): void { if(!$ok)throw new RuntimeException('FAIL: '.$label);echo 'PASS: '.$label.PHP_EOL; }
$pdo=Database::connection();$now=date('Y-m-d H:i:s');
test(!extension_loaded('pdo_sqlite')&&!extension_loaded('sqlite3'),'test runtime has NO SQLite extensions');
test($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES)===false,'native prepared statements required');
$q=$pdo->prepare("SELECT :v a,:v b,':v literal' c LIMIT :limit");$q->execute(['v'=>"فارسی 😀 ' OR 1=1 --",'limit'=>1]);$r=$q->fetch();test($r['a']===$r['b']&&$r['c']===':v literal','repeated names, quoted literals, injection payload and integer LIMIT');
$q=$pdo->prepare('SELECT :x a,:x b');$x='اول';$q->bindParam(':x',$x);$x='دوم';$q->execute();$r=$q->fetch();test($r['a']==='دوم'&&$r['b']==='دوم','bindParam alias reference semantics');
$before=DataArchive::fingerprints($pdo);
try{Database::transaction(static function(PDO $p)use($now){$p->prepare('INSERT INTO customers(name,phone,created_at,updated_at)VALUES(:n,:p,:d,:d)')->execute(['n'=>'برگشت','p'=>'09129999991','d'=>$now]);throw new RuntimeException('intentional rollback');},true);}catch(RuntimeException){}
test(DataArchive::fingerprints($pdo)===$before,'transaction failure preserves every row');
Settings::setMany(['security_rate_limits_enabled'=>['value'=>true,'type'=>'boolean']]);
App\RateLimiter::enforce('safety','subject',2,60,60);App\RateLimiter::enforce('safety','subject',2,60,60);$limited=false;try{App\RateLimiter::enforce('safety','subject',2,60,60);}catch(App\RateLimitException){$limited=true;}test($limited,'rate limiter upsert and blocking window');
$pdo->prepare('INSERT INTO customers(name,phone,created_at,updated_at)VALUES(?,?,?,?)')->execute(['مشتری ایمنی','09129999992',$now,$now]);$cid=(int)$pdo->lastInsertId();$sid=(int)$pdo->query('SELECT id FROM services LIMIT 1')->fetchColumn();
$insert=$pdo->prepare("INSERT INTO appointments(tracking_code,customer_id,service_id,appointment_date,start_time,end_time,status,payment_method,service_name_snapshot,price_toman_snapshot,created_at,updated_at)VALUES(:code,:c,:s,'2030-01-01','10:00','11:00',:status,'none','آزمون',0,:now,:now)");
$params=['code'=>'SAFETY-1','c'=>$cid,'s'=>$sid,'status'=>'confirmed','now'=>$now];$insert->execute($params);$aid=(int)$pdo->lastInsertId();$duplicate=false;
try{$insert->execute(array_replace($params,['code'=>'SAFETY-2']));}catch(PDOException $e){$duplicate=Database::isDuplicate($e);}test($duplicate,'partial appointment unique index rejects active collision');
$insert->execute(array_replace($params,['code'=>'SAFETY-3','status'=>'cancelled']));$insert->execute(array_replace($params,['code'=>'SAFETY-4','status'=>'rejected']));test(true,'partial index allows cancelled and rejected historical rows');
$restricted=false;try{$pdo->prepare('DELETE FROM customers WHERE id=?')->execute([$cid]);}catch(PDOException){$restricted=true;}test($restricted,'foreign key ON DELETE RESTRICT enforced');
$pdo->prepare("INSERT INTO booking_guards(phone_hash,hour_bucket,appointment_id,created_at)VALUES('test-hash','2030-01-01-10',?,?)")->execute([$aid,$now]);
$pdo->prepare('DELETE FROM appointments WHERE id=?')->execute([$aid]);test((int)$pdo->query('SELECT COUNT(*) FROM booking_guards')->fetchColumn()===0,'foreign key ON DELETE CASCADE enforced');
$backup=BackupService::create($pdo,'safety');$files=[$backup];register_shutdown_function(static function()use(&$files){foreach($files as $f)if(is_file($f))@unlink($f);});
$info=DataArchive::inspect($backup);test($info['fingerprints']===DataArchive::fingerprints($pdo),'backup checksums equal live database');
$corrupt=$backup.'.corrupt';$files[]=$corrupt;$body=file_get_contents($backup);file_put_contents($corrupt,substr($body,0,-30));$rejected=false;try{DataArchive::inspect($corrupt);}catch(Throwable){$rejected=true;}test($rejected,'truncation rejected before mutation');
$before=DataArchive::fingerprints($pdo);$refused=false;try{App\Installer::migrate($pdo,$backup);}catch(RuntimeException){$refused=true;}test($refused&&DataArchive::fingerprints($pdo)===$before,'initial import refuses nonempty target without changes');
// A fully checksummed archive with a broken FK must roll back after DELETE, not just fail checksum.
$lines=file($backup);$spec=DataArchive::spec();foreach($lines as &$line){$row=json_decode($line,true);if(($row['table']??'')==='appointments'){$i=array_search('customer_id',$spec['appointments']['columns'],true);$row['values'][$i]=base64_encode('99999999');$line=json_encode($row,JSON_UNESCAPED_SLASHES)."\n";}}unset($line);array_pop($lines);$data=implode('',$lines);$data.=json_encode(['sha256'=>hash('sha256',$data)])."\n";$bad=$backup.'.badfk';$files[]=$bad;file_put_contents($bad,$data);
$before=DataArchive::fingerprints($pdo);$rolled=false;
try{Database::exclusive(static fn()=>DataArchive::load($pdo,$bad,true));}catch(RuntimeException){$rolled=true;}
test($rolled&&DataArchive::fingerprints($pdo)===$before,'foreign-key violation rolls back full restore atomically');
test((int)$pdo->query('SELECT @@foreign_key_checks')->fetchColumn()===1,'foreign_key_checks restored after failure');
// Unknown table is never silently dropped by backup/restore.
$pdo->exec('CREATE TABLE extra_safety(id BIGINT PRIMARY KEY) ENGINE=InnoDB');$refused=false;try{DataArchive::assertSchema($pdo);}catch(RuntimeException){$refused=true;}$pdo->exec('DROP TABLE extra_safety');test($refused,'unknown schema fails closed instead of skipping data');
$max=(int)$pdo->query('SELECT MAX(id) FROM customers')->fetchColumn();$pdo->prepare('INSERT INTO customers(name,phone,created_at,updated_at)VALUES(?,?,?,?)')->execute(['شناسه بعدی','09129999993',$now,$now]);test((int)$pdo->lastInsertId()>$max,'AUTO_INCREMENT produces valid new IDs');
$_SESSION=['admin_id'=>1,'admin_role'=>'operator'];test(App\Auth::can('appointments.manage')&&!App\Auth::can('settings.manage')&&!App\Auth::can('services.manage'),'operator permissions unchanged');
$_SESSION['admin_role']='manager';test(App\Auth::can('settings.manage')&&App\Auth::can('services.manage'),'manager permissions unchanged');
$_SESSION['admin_role']='owner';test(App\Auth::can('settings.manage'),'owner permissions unchanged');
test(DataArchive::foreignKeyViolations($pdo)===[],'final foreign-key audit clean');
echo "All MySQL safety regression checks passed.\n";
