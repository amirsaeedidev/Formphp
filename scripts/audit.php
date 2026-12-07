<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Database;

$root=dirname(__DIR__);$pdo=Database::connection();$checks=[];
$check=function(string$name,bool$passed,mixed$details=null)use(&$checks):void{$checks[$name]=['passed'=>$passed,'details'=>$details];};

$tables=App\DataArchive::tables($pdo);$expected=array_keys(App\DataArchive::spec());
$check('schema_tables',$tables===$expected,['tables'=>$tables]);
App\DataArchive::assertSchema($pdo);
$fk=App\DataArchive::foreignKeyViolations($pdo);$check('foreign_keys',$fk===[],$fk);
$check('mysql_driver',$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql');
$check('native_prepares',$pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES)===false);
$check('encoding',$pdo->query('SELECT @@character_set_connection')->fetchColumn()==='utf8mb4');
$indexes=$pdo->query('SHOW INDEX FROM appointments')->fetchAll();
$check('appointment_slot_guard',in_array('uq_appointments_exact_slot',array_column($indexes,'Key_name'),true));
$indexes=$pdo->query('SHOW INDEX FROM booking_guards')->fetchAll();
$check('hourly_booking_guard',count(array_filter($indexes,static fn($r)=>(int)$r['Non_unique']===0))>0);

$runtimeRoots=['admin','api','app','assets'];$runtimeFiles=[];foreach(['index.php','router.php']as$file)if(is_file($root.'/'.$file))$runtimeFiles[]=$root.'/'.$file;foreach($runtimeRoots as$dir){$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir,FilesystemIterator::SKIP_DOTS));foreach($it as$file){if(!$file->isFile()||!in_array(strtolower($file->getExtension()),['php','js','css'],true))continue;$path=$file->getPathname();if($path===$root.'/app/Database.php')continue;$runtimeFiles[]=$path;}}
$forbidden=[];$mockHits=[];$inlineScripts=[];foreach($runtimeFiles as$file){$body=(string)file_get_contents($file);$relative=str_replace($root.'/','',$file);if(preg_match('/\b(staff_id|staff_name|staff_services|discounts?|coupons?)\b/i',$body))$forbidden[]=$relative;if(preg_match('/(?:fake|mock|demo)[_ -]?(?:appointment|customer|payment|receipt)|علی رضایی|سارا احمدی|محمد کریمی/iu',$body))$mockHits[]=$relative;if(strtolower(pathinfo($file,PATHINFO_EXTENSION))==='php'&&preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i',$body))$inlineScripts[]=$relative;}
$check('removed_staff_and_discounts',$forbidden===[],array_values(array_unique($forbidden)));
$check('no_runtime_mock_business_data',$mockHits===[],array_values(array_unique($mockHits)));
$check('strict_csp_compatible_scripts',$inlineScripts===[],array_values(array_unique($inlineScripts)));
$check('obsolete_admin_pages',!is_file($root.'/admin/discounts.php')&&!is_file($root.'/admin/staff.php'));

$sensitivePublic=[];foreach(['.env','config.php','database.sqlite','storage/database.sqlite']as$candidate)if(is_file($root.'/'.$candidate))$sensitivePublic[]=$candidate;
$check('no_known_sensitive_public_files',$sensitivePublic===[],$sensitivePublic);
$counts=[];foreach(array_diff($expected,['schema_migrations'])as$table)$counts[$table]=(int)$pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();

$report=['passed'=>!array_filter($checks,fn($x)=>!$x['passed']),'generated_at'=>date(DATE_ATOM),'checks'=>$checks,'database_counts'=>$counts];
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),PHP_EOL;
exit($report['passed']?0:1);
