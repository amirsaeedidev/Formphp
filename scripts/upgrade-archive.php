<?php
declare(strict_types=1);
require __DIR__.'/mysql-bootstrap.php';

use App\DataArchive;
use App\SchemaUpgrades;

/**
 * Converts a version 16 `*.mbbackup` archive into the current (17) format.
 *
 * Data-only conversion: every row keeps its values, the new
 * `services.allowed_time_ranges` column is filled with NULL (= no time
 * restriction) and both checksums are recomputed, so the result passes
 * DataArchive::inspect and can be restored or imported normally.
 *
 * Usage: php scripts/upgrade-archive.php [source.mbbackup] [target.mbbackup]
 */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$source=(string)($argv[1]??dirname(__DIR__).'/migration/source-v16.mbbackup');
$target=(string)($argv[2]??(preg_replace('/\.mbbackup$/D','',$source).'-v'.SchemaUpgrades::VERSION.'.mbbackup'));
try{
    $info=inspectLegacyArchive($source);
    if((int)$info['schema_version']===SchemaUpgrades::VERSION){echo json_encode(['ok'=>true,'converted'=>false,'reason'=>'archive is already version '.SchemaUpgrades::VERSION,'source'=>$source],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE),PHP_EOL;exit;}
    if((int)$info['schema_version']!==SchemaUpgrades::BASE_VERSION)throw new RuntimeException('فقط پشتیبان نسخه '.SchemaUpgrades::BASE_VERSION.' قابل تبدیل است؛ نسخه فایل: '.$info['schema_version']);
    $report=convert($source,$target);
    $check=DataArchive::inspect($target);
    if((int)$check['schema_version']!==SchemaUpgrades::VERSION)throw new RuntimeException('فایل مقصد نسخه درست ندارد.');
    echo json_encode($report+['ok'=>true,'converted'=>true,'verified'=>$check['fingerprints']['services']],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),PHP_EOL;
}
catch(Throwable $e){fwrite(STDERR,'Archive upgrade stopped: '.$e->getMessage().PHP_EOL);exit(1);}

/**
 * Version-agnostic integrity check: DataArchive::inspect only accepts the
 * current version, while this script must be able to read a version 16 file.
 */
function inspectLegacyArchive(string $path): array
{
    if(!is_file($path)||is_link($path))throw new RuntimeException('فایل پشتیبان معتبر نیست.');
    $fh=fopen($path,'rb');if(!$fh)throw new RuntimeException('خواندن فایل ممکن نشد.');
    try{
        $hash=hash_init('sha256');$headerLine=readArchiveLine($fh);
        if($headerLine===null)throw new RuntimeException('پشتیبان خالی است.');
        $header=json_decode($headerLine,true,64,JSON_THROW_ON_ERROR);
        if(($header['format']??'')!=='booking-data-v1'||!is_array($header['tables']??null))throw new RuntimeException('قالب پشتیبان شناخته‌شده نیست.');
        hash_update($hash,$headerLine);$ended=false;$rows=0;
        while(($line=readArchiveLine($fh))!==null){
            $row=json_decode($line,true,64,JSON_THROW_ON_ERROR);
            if(isset($row['sha256'])){
                if(!hash_equals(hash_final($hash),(string)$row['sha256']))throw new RuntimeException('Checksum پشتیبان صحیح نیست؛ فایل دست‌خورده یا ناقص است.');
                $ended=true;break;
            }
            $rows++;hash_update($hash,$line);
        }
        if(!$ended)throw new RuntimeException('پشتیبان ناقص است.');
        return ['schema_version'=>(int)($header['schema_version']??0),'rows'=>$rows,'header'=>$header];
    }finally{fclose($fh);}
}

function convert(string $source,string $target): array
{
    if(!is_file($source)||is_link($source))throw new RuntimeException('فایل پشتیبان مبدأ معتبر نیست.');
    if(is_file($target)&&!in_array('--force',$GLOBALS['argv'],true))throw new RuntimeException('فایل مقصد وجود دارد؛ نام دیگری بدهید یا --force اضافه کنید.');
    $spec=DataArchive::spec();
    $in=fopen($source,'rb');if(!$in)throw new RuntimeException('خواندن فایل مبدأ ممکن نشد.');
    $tmp=$target.'.partial';
    if(is_file($tmp))unlink($tmp);
    $out=fopen($tmp,'xb');if(!$out)throw new RuntimeException('ساخت فایل مقصد ممکن نشد.');
    try{
        chmod($tmp,0600);
        $headerLine=readArchiveLine($in);
        $header=json_decode($headerLine,true,64,JSON_THROW_ON_ERROR);
        if(($header['format']??'')!=='booking-data-v1')throw new RuntimeException('قالب پشتیبان مبدأ شناخته‌شده نیست.');
        if(array_keys($header['tables']??[])!==array_keys($spec))throw new RuntimeException('فهرست جداول پشتیبان مبدأ با این نسخه برنامه مطابقت ندارد.');

        $rows=[];$fingerprints=[];$counts=[];
        foreach($spec as $table=>$s){
            $sourceColumns=$header['tables'][$table]['columns']??[];
            $extra=array_diff($sourceColumns,$s['columns']);
            if($extra!==[])throw new RuntimeException('ستون ناشناخته در جدول '.$table.': '.implode(',',$extra));
            $rows[$table]=[];$counts[$table]=0;$fingerprints[$table]=hash_init('sha256');
        }

        while(($line=readArchiveLine($in))!==null){
            $row=json_decode($line,true,64,JSON_THROW_ON_ERROR);
            if(isset($row['sha256']))break;
            $table=$row['table']??'';$values=$row['values']??null;
            if(!isset($spec[$table])||!is_array($values)||!array_is_list($values))throw new RuntimeException('ردیف پشتیبان مبدأ معتبر نیست.');
            $sourceColumns=$header['tables'][$table]['columns'];
            if(count($values)!==count($sourceColumns))throw new RuntimeException('تعداد مقدارهای ردیف '.$table.' با فهرست ستون‌ها مطابقت ندارد.');
            // Map by column name so the new column lands in its spec position.
            $byName=array_combine($sourceColumns,$values);
            $next=[];
            foreach($spec[$table]['columns'] as $column){
                $value=$byName[$column]??null;
                if($value!==null&&(!is_string($value)||base64_decode($value,true)===false))throw new RuntimeException('کدگذاری ردیف '.$table.' معتبر نیست.');
                $next[]=$value;
            }
            $rows[$table][]=$next;$counts[$table]++;
        }

        // A version 17 database always carries migration row 17, and
        // DataArchive::load re-checks it right after the import.
        $migrationColumns=$spec['schema_migrations']['columns'];
        $versionAt=array_search('version',$migrationColumns,true);
        $appliedAt=array_search('applied_at',$migrationColumns,true);
        if($versionAt===false||$appliedAt===false)throw new RuntimeException('ساختار جدول schema_migrations شناخته‌شده نیست.');
        $hasCurrent=false;
        foreach($rows['schema_migrations'] as $values){
            $version=base64_decode((string)$values[$versionAt],true);
            if((int)$version>=SchemaUpgrades::VERSION)$hasCurrent=true;
        }
        if(!$hasCurrent){
            $values=array_fill(0,count($migrationColumns),null);
            $values[$versionAt]=base64_encode((string)SchemaUpgrades::VERSION);
            $values[$appliedAt]=base64_encode(date('Y-m-d H:i:s'));
            $rows['schema_migrations'][]=$values;
            $counts['schema_migrations']++;
        }

        $hash=hash_init('sha256');
        $put=static function(array $payload)use($out,$hash):void{
            $line=json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
            if(fwrite($out,$line)!==strlen($line))throw new RuntimeException('نوشتن فایل مقصد کامل نشد.');
            hash_update($hash,$line);
        };
        $tables=[];
        foreach(array_keys($spec) as $table){
            $tables[$table]=[
                'columns'=>$spec[$table]['columns'],
                'count'=>$counts[$table],
                'sequence'=>(int)($header['tables'][$table]['sequence']??0),
            ];
        }
        $put(['format'=>'booking-data-v1','schema_version'=>SchemaUpgrades::VERSION,'created_at'=>gmdate(DATE_ATOM),'tables'=>$tables]);
        foreach($spec as $table=>$s){
            foreach($rows[$table] as $values){
                $encoded=DataArchive::encode(array_map(static fn($v)=>$v===null?null:base64_decode((string)$v,true),$values));
                $line=json_encode($encoded,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
                hash_update($fingerprints[$table],$line);
                $put(['table'=>$table,'values'=>$encoded]);
            }
        }
        $line=json_encode(['sha256'=>hash_final($hash)],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
        if(fwrite($out,$line)!==strlen($line))throw new RuntimeException('نوشتن checksum مقصد کامل نشد.');
        fflush($out);fclose($out);$out=null;
        if(!rename($tmp,$target))throw new RuntimeException('ذخیره نهایی فایل مقصد ممکن نشد.');
        chmod($target,0600);
        return ['source'=>$source,'target'=>$target,'schema_version'=>SchemaUpgrades::VERSION,'tables'=>array_map(static fn(int $n):array=>['count'=>$n],$counts)];
    }
    catch(Throwable $e){if(is_resource($out))fclose($out);if(is_file($tmp))@unlink($tmp);throw $e;}
    finally{fclose($in);}
}

function readArchiveLine($fh): ?string
{
    $line=fgets($fh,16*1024*1024);
    if($line===false)return null;
    if(!str_ends_with($line,"\n"))throw new RuntimeException('سطر پشتیبان ناقص یا بیش از حد بزرگ است.');
    return $line;
}
