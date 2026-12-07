<?php
declare(strict_types=1);
namespace App;
use PDO;
use RuntimeException;
use Throwable;
/** Streaming, data-only format. Uploaded files never supply executable SQL or PHP. */
final class DataArchive
{
    public static function spec(): array { return json_decode((string)file_get_contents(dirname(__DIR__).'/database/archive-schema.json'),true,512,JSON_THROW_ON_ERROR); }
    public static function quote(string $identifier): string
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D',$identifier)) throw new RuntimeException('شناسه SQL معتبر نیست.');
        return '`'.$identifier.'`';
    }
    public static function tables(PDO $pdo): array
    {
        $tables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
        sort($tables,SORT_STRING);return $tables;
    }
    public static function assertSchema(PDO $pdo): void
    {
        $spec=self::spec();
        if(self::tables($pdo)!==array_keys($spec))throw new RuntimeException('جدول ناشناخته یا مفقود وجود دارد؛ برای جلوگیری از حذف داده، عملیات متوقف شد.');
        foreach($spec as $table=>$s){
            $q=$pdo->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:t AND EXTRA NOT LIKE '%GENERATED%' ORDER BY ORDINAL_POSITION");$q->execute(['t'=>$table]);
            $a=$q->fetchAll(PDO::FETCH_COLUMN);$b=$s['columns'];sort($a);sort($b);
            if($a!==$b)throw new RuntimeException('ستون‌های جدول '.$table.' با نسخه '.Helpers::faNumber(SchemaUpgrades::VERSION).' سازگار نیستند.');
        }
        $bad=$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND (ENGINE<>'InnoDB' OR TABLE_COLLATION<>'utf8mb4_unicode_ci')")->fetchColumn();
        if((int)$bad)throw new RuntimeException('همه جدول‌ها باید InnoDB و utf8mb4_unicode_ci باشند.');
    }
    private static function rows(PDO $pdo, string $table, array $s): \PDOStatement
    {
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
        try {
            return $pdo->query('SELECT '.implode(',',array_map([self::class,'quote'],$s['columns'])).' FROM '.self::quote($table).' ORDER BY '.implode(',',array_map(static fn($c)=>in_array($c,['setting_key','action','subject_hash'],true)?'BINARY '.self::quote($c):self::quote($c),$s['primary_key'])));
        } finally { $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true); }
    }
    public static function encode(array $values): array { return array_map(static fn($v)=>$v===null?null:base64_encode((string)$v),$values); }
    private static function json(mixed $data): string { return json_encode($data,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR); }
    public static function fingerprints(PDO $pdo): array
    {
        $result=[];
        foreach(self::spec() as $t=>$s){
            $hash=hash_init('sha256');$count=0;$q=self::rows($pdo,$t,$s);
            while(($row=$q->fetch(PDO::FETCH_NUM))!==false){hash_update($hash,self::json(self::encode($row))."\n");$count++;}
            $result[$t]=['count'=>$count,'sha256'=>hash_final($hash)];
        }
        return $result;
    }
    public static function write(PDO $pdo,string $path): void
    {
        self::assertSchema($pdo);
        if($pdo->inTransaction())throw new RuntimeException('پشتیبان داخل تراکنش ساخته نمی‌شود.');
        $tmp=$path.'.partial';$fh=fopen($tmp,'xb');if(!$fh)throw new RuntimeException('ساخت فایل پشتیبان ممکن نشد.');chmod($tmp,0600);
        try{
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->beginTransaction();
            $spec=self::spec();$tables=[];
            foreach($spec as $t=>$s){
                $seq=0;if($s['auto_increment']){$q=$pdo->prepare('SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:t');$q->execute(['t'=>$t]);$seq=max(0,(int)$q->fetchColumn()-1);}
                $tables[$t]=['columns'=>$s['columns'],'count'=>(int)$pdo->query('SELECT COUNT(*) FROM '.self::quote($t))->fetchColumn(),'sequence'=>$seq];
            }
            $header=['format'=>'booking-data-v1','schema_version'=>SchemaUpgrades::VERSION,'created_at'=>gmdate(DATE_ATOM),'tables'=>$tables];
            $hash=hash_init('sha256');
            $put=static function(array $row)use($fh,$hash):void{$line=self::json($row)."\n";if(fwrite($fh,$line)!==strlen($line))throw new RuntimeException('فضای ذخیره پشتیبان کافی نیست.');hash_update($hash,$line);};
            $put($header);
            foreach($spec as $t=>$s){$q=self::rows($pdo,$t,$s);while(($row=$q->fetch(PDO::FETCH_NUM))!==false)$put(['table'=>$t,'values'=>self::encode($row)]);}
            $line=self::json(['sha256'=>hash_final($hash)])."\n";if(fwrite($fh,$line)!==strlen($line))throw new RuntimeException('نوشتن پشتیبان کامل نشد.');
            fflush($fh);fclose($fh);$fh=null;$pdo->commit();
            self::inspect($tmp);if(!rename($tmp,$path))throw new RuntimeException('ذخیره نهایی پشتیبان ممکن نشد.');chmod($path,0600);
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();if(is_resource($fh))fclose($fh);@unlink($tmp);throw $e;}
    }
    /** Older archives stay rejected on purpose: their column list no longer matches this schema. */
    private static function archiveVersionMessage(int $version): string
    {
        if($version===16)return 'این پشتیبان با نسخه ۱۶ ساخته شده است؛ برای نسخه '.Helpers::faNumber(SchemaUpgrades::VERSION).' با دستور php scripts/upgrade-archive.php تبدیلش کنید.';
        return 'قالب یا نسخه پشتیبان پشتیبانی نمی‌شود.';
    }
    private static function line($fh): string|false
    {
        $line=fgets($fh,16*1024*1024);
        if($line!==false&&!str_ends_with($line,"\n"))throw new RuntimeException('سطر پشتیبان ناقص یا بیش از حد بزرگ است.');
        return $line;
    }
    public static function inspect(string $path): array
    {
        if(!is_file($path)||is_link($path))throw new RuntimeException('فایل پشتیبان معتبر نیست.');
        $fh=fopen($path,'rb');if(!$fh)throw new RuntimeException('خواندن پشتیبان ممکن نشد.');
        try{
            $hash=hash_init('sha256');$first=self::line($fh);if($first===false)throw new RuntimeException('پشتیبان خالی است.');
            $header=json_decode($first,true,64,JSON_THROW_ON_ERROR);$spec=self::spec();
            if(($header['format']??'')!=='booking-data-v1'||($header['schema_version']??0)!==SchemaUpgrades::VERSION||array_keys($header['tables']??[])!==array_keys($spec))throw new RuntimeException(self::archiveVersionMessage((int)($header['schema_version']??0)));
            $counts=[];$hashes=[];
            foreach($spec as $t=>$s){$h=$header['tables'][$t];if(($h['columns']??[])!==$s['columns']||!is_int($h['count']??null)||$h['count']<0||!is_int($h['sequence']??null)||$h['sequence']<0)throw new RuntimeException('فهرست جداول پشتیبان معتبر نیست.');$counts[$t]=0;$hashes[$t]=hash_init('sha256');}
            hash_update($hash,$first);$ended=false;
            while(($line=self::line($fh))!==false){
                $row=json_decode($line,true,64,JSON_THROW_ON_ERROR);
                if(isset($row['sha256'])){if(!hash_equals(hash_final($hash),(string)$row['sha256'])||self::line($fh)!==false)throw new RuntimeException('Checksum پشتیبان صحیح نیست.');$ended=true;break;}
                $t=$row['table']??'';$vals=$row['values']??null;
                if(!isset($spec[$t])||!is_array($vals)||!array_is_list($vals)||count($vals)!==count($spec[$t]['columns']))throw new RuntimeException('ردیف پشتیبان معتبر نیست.');
                foreach($vals as $v)if($v!==null&&(!is_string($v)||base64_decode($v,true)===false))throw new RuntimeException('کدگذاری پشتیبان معتبر نیست.');
                $counts[$t]++;hash_update($hash,$line);hash_update($hashes[$t],self::json($vals)."\n");
            }
            if(!$ended)throw new RuntimeException('پشتیبان ناقص است.');$fingerprints=[];
            foreach($counts as $t=>$n){if($n!==$header['tables'][$t]['count'])throw new RuntimeException('تعداد رکورد پشتیبان مطابقت ندارد.');$fingerprints[$t]=['count'=>$n,'sha256'=>hash_final($hashes[$t])];}
            return ['valid'=>true,'integrity'=>'ok','schema_version'=>SchemaUpgrades::VERSION,'header'=>$header,'fingerprints'=>$fingerprints];
        }finally{fclose($fh);}
    }
    public static function foreignKeyViolations(PDO $pdo): array
    {
        $rows=$pdo->query("SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchAll();$bad=[];
        // Current schema has only single-column foreign keys.
        foreach($rows as $r){$t=self::quote($r['TABLE_NAME']);$c=self::quote($r['COLUMN_NAME']);$rt=self::quote($r['REFERENCED_TABLE_NAME']);$rc=self::quote($r['REFERENCED_COLUMN_NAME']);$n=(int)$pdo->query("SELECT COUNT(*) FROM $t c LEFT JOIN $rt p ON c.$c=p.$rc WHERE c.$c IS NOT NULL AND p.$rc IS NULL")->fetchColumn();if($n)$bad[]=['table'=>$r['TABLE_NAME'],'column'=>$r['COLUMN_NAME'],'count'=>$n];}
        return $bad;
    }
    /** Caller MUST hold Database::exclusive; restore needs a pre-restore snapshot. */
    public static function load(PDO $pdo,string $path,bool $replace=false): array
    {
        $info=self::inspect($path);self::assertSchema($pdo);$spec=self::spec();
        if($pdo->inTransaction())throw new RuntimeException('تراکنش فعال است.');
        foreach($spec as $t=>$s){
            if(!$replace&&(int)$pdo->query('SELECT COUNT(*) FROM '.self::quote($t))->fetchColumn()!==0)throw new RuntimeException('ورود اولیه فقط به دیتابیس خالی مجاز است.');
        }
        // DDL before transaction: only raises counters. Failure never deletes rows or reuses historical IDs.
        foreach($spec as $t=>$s)if($s['auto_increment']){
            $sequence=$info['header']['tables'][$t]['sequence'];if($sequence>=PHP_INT_MAX)throw new RuntimeException('ظرفیت شناسه‌ها تمام شده است.');
            $next=max(1,$sequence+1);$pdo->exec('ALTER TABLE '.self::quote($t).' AUTO_INCREMENT='.$next);
        }
        $fh=fopen($path,'rb');if(!$fh)throw new RuntimeException('خواندن فایل ممکن نشد.');
        try{
            $pdo->exec('SET SESSION foreign_key_checks=0');$pdo->beginTransaction();
            if($replace)foreach(array_reverse(array_keys($spec)) as $t)$pdo->exec('DELETE FROM '.self::quote($t));
            $statements=[];foreach($spec as $t=>$s)$statements[$t]=$pdo->prepare('INSERT INTO '.self::quote($t).' ('.implode(',',array_map([self::class,'quote'],$s['columns'])).') VALUES ('.implode(',',array_fill(0,count($s['columns']),'?')).')');
            self::line($fh);
            while(($line=self::line($fh))!==false){$row=json_decode($line,true,64,JSON_THROW_ON_ERROR);if(isset($row['sha256']))break;$statements[$row['table']]->execute(array_map(static fn($v)=>$v===null?null:base64_decode($v,true),$row['values']));}
            $actual=self::fingerprints($pdo);
            if($actual!==$info['fingerprints'])throw new RuntimeException('مقایسه تعداد یا SHA-256 داده‌های مقصد با مبدأ ناموفق بود؛ همه تغییرات داده برگردانده شد.');
            if(self::foreignKeyViolations($pdo))throw new RuntimeException('پیوندهای داده ناسازگار است؛ عملیات برگردانده شد.');
            if(SchemaUpgrades::version($pdo)!==SchemaUpgrades::VERSION)throw new RuntimeException('نسخه داده نامعتبر است.');
            $pdo->commit();return ['integrity'=>'ok','tables'=>$actual,'schema_version'=>SchemaUpgrades::VERSION];
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        finally{fclose($fh);$pdo->exec('SET SESSION foreign_key_checks=1');}
    }
}
