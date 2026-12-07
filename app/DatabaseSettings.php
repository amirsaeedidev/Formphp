<?php
declare(strict_types=1);
namespace App;
use PDO;
use RuntimeException;
use Throwable;
/** Owner-only control plane. Never stores database credentials in application tables. */
final class DatabaseSettings
{
    private const KEYS=['DB_HOST','DB_PORT','DB_NAME','DB_USER','DB_PASS','DB_CHARSET'];
    public static function status(): array
    {
        $reason='';try{self::privateFile();}catch(Throwable $e){$reason=$e->getMessage();}
        return ['editable'=>$reason==='','reason'=>$reason,'host'=>Config::get('DB_HOST','localhost'),'port'=>Config::get('DB_PORT','3306'),'name'=>Config::get('DB_NAME')];
    }
    private static function privateFile(): string
    {
        foreach(self::KEYS as $key)if(getenv($key)!==false)throw new RuntimeException('مشخصات اتصال از environment هاست خوانده می‌شود؛ برای ویرایش پنلی، پشتیبانی باید آن را به فایل خصوصی تنظیمات منتقل کند.');
        $path=Config::filePath();$real=realpath($path);$parent=realpath(dirname($path));
        if(!$real||!$parent||!is_file($real)||is_link($path)||!is_writable($real)||!is_writable($parent))throw new RuntimeException('فایل خصوصی تنظیمات و پوشه والد باید موجود و برای کاربر PHP قابل نوشتن باشند؛ فایل را داخل پوشه عمومی قرار ندهید.');
        foreach([realpath(dirname(__DIR__)),realpath($_SERVER['DOCUMENT_ROOT']??'')] as $public)if($public&&($real===$public||str_starts_with($real,$public.'/')))throw new RuntimeException('فایل اتصال باید خارج از ریشه عمومی سایت باشد.');
        if(preg_match('~/(?:public_html|www|htdocs)(?:/|$)~i',$real))throw new RuntimeException('فایل اتصال باید خارج از پوشه عمومی هاست باشد.');
        $stat=stat($real);if(!$stat||$stat['nlink']!==1||($stat['mode']&0007)!==0)throw new RuntimeException('دسترسی فایل خصوصی را روی 600 بگذارید؛ hard link یا فایل عمومی پذیرفته نیست.');
        if((fileperms($parent)&0002)!==0)throw new RuntimeException('پوشه تنظیمات نباید برای همه قابل نوشتن باشد.');
        return $real;
    }
    public static function limit(int $owner): void
    {
        // File-backed: testing a cloned database must not mutate either database's fingerprints.
        $path=dirname(__DIR__).'/storage/.db-settings-rate-'.$owner.'.json';
        if(is_link($path))throw new RuntimeException('محل کنترل درخواست‌ها امن نیست.');
        $f=fopen($path,'c+');if(!$f)throw new RuntimeException('کنترل امنیتی درخواست قابل اجرا نیست.');
        try{chmod($path,0600);if(!flock($f,LOCK_EX))throw new RuntimeException('کنترل درخواست مشغول است.');$row=json_decode(stream_get_contents($f),true)?:[];$now=time();
            if(($row['until']??0)<=$now)$row=['until'=>$now+900,'count'=>0];
            if($row['count']>=8)throw new RateLimitException('حداکثر ۸ درخواست تنظیم اتصال در ۱۵ دقیقه مجاز است.',max(1,$row['until']-$now));
            $row['count']++;rewind($f);ftruncate($f,0);fwrite($f,json_encode($row,JSON_THROW_ON_ERROR));fflush($f);
        }finally{flock($f,LOCK_UN);fclose($f);}
    }
    public static function verifyOwner(int $id,string $password): void
    {
        $q=Database::connection()->prepare("SELECT password_hash FROM admins WHERE id=:id AND active=1 AND role='owner'");$q->execute(['id'=>$id]);$hash=$q->fetchColumn();
        if(!$hash||!password_verify($password,(string)$hash))throw new RuntimeException('رمز فعلی حساب مالک صحیح نیست.');
    }
    private static function candidate(array $v): array
    {
        $c=[];foreach(self::KEYS as $k){$value=$v[$k]??'';if(!is_string($value)||strlen($value)>1024)throw new RuntimeException('ورودی اتصال معتبر نیست.');$c[$k]=$value===''?Config::get($k,match($k){'DB_HOST'=>'localhost','DB_PORT'=>'3306','DB_CHARSET'=>'utf8mb4',default=>''}):$value;}
        foreach(['DB_HOST','DB_PORT','DB_NAME','DB_USER'] as $k)$c[$k]=trim($c[$k]);
        if(!in_array($c['DB_HOST'],['localhost','127.0.0.1'],true)||!in_array(Config::get('DB_HOST','localhost'),['localhost','127.0.0.1'],true)||$c['DB_PORT']!==Config::get('DB_PORT','3306'))throw new RuntimeException('این بخش فقط اتصال MySQL محلی همان هاست و پورت فعلی را مدیریت می‌کند؛ تغییر سرور یا پورت باید توسط پشتیبانی انجام شود.');
        if(!ctype_digit($c['DB_PORT'])||(int)$c['DB_PORT']<1||(int)$c['DB_PORT']>65535||!preg_match('/^[a-zA-Z0-9_$-]{1,64}$/D',$c['DB_NAME'])||!preg_match('/^[a-zA-Z0-9_@.$-]{1,128}$/D',$c['DB_USER'])||$c['DB_PASS']===''||str_contains($c['DB_PASS'],"\0")||$c['DB_CHARSET']!=='utf8mb4')throw new RuntimeException('نام دیتابیس، کاربر، رمز یا encoding اتصال معتبر نیست.');
        return $c;
    }
    private static function connect(array $c): PDO
    {
        try{
            $p=new PDO('mysql:host='.$c['DB_HOST'].';port='.$c['DB_PORT'].';dbname='.$c['DB_NAME'].';charset=utf8mb4',$c['DB_USER'],$c['DB_PASS'],[
                PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>5,PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false]);
            $p->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");$p->exec("SET SESSION time_zone='+03:30'");
            $p->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY'");
            return $p;
        }catch(Throwable){throw new RuntimeException('اتصال آزمایشی برقرار نشد؛ مشخصات، فعال‌بودن MySQL و اتصال کاربر به دیتابیس در cPanel را بررسی کنید. اطلاعات فعلی تغییر نکرد.');}
    }
    private static function ready(PDO $p,string $name): void
    {
        DataArchive::assertSchema($p);
        if(SchemaUpgrades::version($p)!==SchemaUpgrades::VERSION)throw new RuntimeException('دیتابیس مقصد باید نسخه '.Helpers::faNumber(SchemaUpgrades::VERSION).' همین برنامه باشد؛ دیتابیس خالی را نمی‌توان جای سایت فعال گذاشت.');
        if((int)$p->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()")->fetchColumn()||(int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE<>'BASE TABLE'")->fetchColumn())throw new RuntimeException('مقصد دارای trigger یا view ناشناخته است.');
        $required=['SELECT','INSERT','UPDATE','DELETE','CREATE','ALTER','INDEX','REFERENCES'];$granted=[];
        foreach($p->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $line){
            if(!preg_match('/^GRANT (.+) ON (.+)\.\* TO /i',(string)$line,$m))continue;
            $scope=str_replace(['`','\\_','\\%'],['','_','%'],$m[2]);if($scope!=='*'&&$scope!==$name)continue;
            $priv=explode(', ',strtoupper($m[1]));if(in_array('ALL PRIVILEGES',$priv,true))$granted=$required;else $granted=array_merge($granted,$priv);
        }
        if(array_diff($required,$granted))throw new RuntimeException('کاربر مقصد دسترسی‌های لازم ندارد؛ در cPanel دسترسی ALL PRIVILEGES همان دیتابیس را فعال کنید.');
    }
    public static function test(array $v): array
    {
        unset($_SESSION['database_connection_test']);$path=self::privateFile();$c=self::candidate($v);$p=self::connect($c);$ready=true;$message='اتصال برقرار شد و ساختار و دسترسی‌ها معتبرند. برای اعمال، بررسی نهایی داده‌ها انجام می‌شود.';
        try{self::ready($p,$c['DB_NAME']);}catch(Throwable){$ready=false;$message='اتصال برقرار شد، اما ساختار نسخه '.Helpers::faNumber(SchemaUpgrades::VERSION).' یا دسترسی‌های لازم آماده نیست؛ امکان اعمال وجود ندارد و تنظیمات فعلی تغییر نکرد.';}
        $token='';if($ready){$token=bin2hex(random_bytes(24));$_SESSION['database_connection_test']=['token'=>$token,'digest'=>hash('sha256',json_encode($c,JSON_THROW_ON_ERROR)),'revision'=>hash_file('sha256',$path),'until'=>time()+300];}
        return ['ready'=>$ready,'message'=>$message,'test_token'=>$token];
    }
    private static function atomicCreate(string $path,string $text): void
    {
        $f=fopen($path,'xb');if(!$f)throw new RuntimeException('ذخیره فایل خصوصی ممکن نشد.');
        try{chmod($path,0600);$off=0;while($off<strlen($text)){$n=fwrite($f,substr($text,$off));if(!$n)throw new RuntimeException('فضای ذخیره فایل کافی نیست.');$off+=$n;}if(!fflush($f))throw new RuntimeException('ذخیره فایل کامل نشد.');if(function_exists('fsync')&&!fsync($f))throw new RuntimeException('ثبت فایل روی دیسک کامل نشد.');}finally{fclose($f);}
    }
    private static function audit(int $owner,string $state): void
    {
        $path=dirname(__DIR__).'/storage/logs/database-settings.jsonl';if(is_link($path))throw new RuntimeException('گزارش امنیتی قابل نوشتن نیست.');
        $line=json_encode(['time'=>gmdate(DATE_ATOM),'owner_id'=>$owner,'action'=>'database_connection','state'=>$state],JSON_THROW_ON_ERROR)."\n";
        if(file_put_contents($path,$line,FILE_APPEND|LOCK_EX)!==strlen($line))throw new RuntimeException('ثبت گزارش امنیتی ممکن نشد.');chmod($path,0600);
    }
    public static function apply(array $v,string $token,int $owner): void
    {
        $proof=$_SESSION['database_connection_test']??[];unset($_SESSION['database_connection_test']);
        $c=self::candidate($v);
        if(!is_string($proof['token']??null)||!hash_equals($proof['token'],$token)||($proof['until']??0)<time()||!hash_equals($proof['digest'],hash('sha256',json_encode($c,JSON_THROW_ON_ERROR))))throw new RuntimeException('ابتدا همین مشخصات را دوباره تست کنید؛ تأیید تست منقضی یا ورودی‌ها تغییر کرده‌اند.');
        Database::exclusive(function()use($c,$proof,$owner):void{
            $path=self::privateFile();if(!hash_equals($proof['revision'],hash_file('sha256',$path)))throw new RuntimeException('فایل تنظیمات هم‌زمان تغییر کرده؛ صفحه را تازه و اتصال را دوباره تست کنید.');
            $source=Database::connection();$target=self::connect($c);self::ready($target,$c['DB_NAME']);
            $q=$target->prepare("SELECT id FROM admins WHERE id=:id AND role='owner' AND active=1");$q->execute(['id'=>$owner]);if(!$q->fetchColumn())throw new RuntimeException('حساب مالک در دیتابیس مقصد معتبر نیست.');
            // No DDL/DML on either database. Empty, stale or unrelated targets fail closed.
            foreach(DataArchive::spec() as $table=>$spec){
                $a=$source->query('SHOW CREATE TABLE '.DataArchive::quote($table))->fetch(PDO::FETCH_NUM)[1];$b=$target->query('SHOW CREATE TABLE '.DataArchive::quote($table))->fetch(PDO::FETCH_NUM)[1];
                if(preg_replace('/AUTO_INCREMENT=\d+ /','',$a)!==preg_replace('/AUTO_INCREMENT=\d+ /','',$b))throw new RuntimeException('ساختار دقیق جدول‌های مقصد با سایت فعلی یکسان نیست.');
                $sql='SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:t';$s=$source->prepare($sql);$s->execute(['t'=>$table]);$t=$target->prepare($sql);$t->execute(['t'=>$table]);if((int)$t->fetchColumn()<(int)$s->fetchColumn())throw new RuntimeException('شمارنده شناسه مقصد قدیمی‌تر از دیتابیس فعلی است.');
            }
            if(DataArchive::fingerprints($source)!==DataArchive::fingerprints($target))throw new RuntimeException('داده‌های مقصد دقیقاً با سایت فعلی یکسان نیست؛ برای جلوگیری از از دست رفتن اطلاعات، اتصال تغییر نکرد. انتقال داده خودکار نیست.');
            $old=(string)file_get_contents($path);$values=require $path;if(!is_array($values))throw new RuntimeException('قالب تنظیمات خصوصی معتبر نیست.');
            array_walk_recursive($values,static function($x):void{if(!is_scalar($x)&&$x!==null)throw new RuntimeException('فایل تنظیمات باید فقط مقادیر ساده و آرایه داشته باشد.');});
            $next="<?php\n// Private database configuration. Keep outside the document root, mode 0600.\nreturn ".var_export(array_replace($values,$c),true).";\n";
            $suffix=date('Ymd-His').'-'.bin2hex(random_bytes(6));$backup=$path.'.before-'.$suffix.'.php';$tmp=$path.'.pending-'.$suffix.'.php';
            // Backup without rotation: no existing backup or record is removed.
            DataArchive::write($source,dirname($path).'/database-before-'.$suffix.'.mbbackup');self::atomicCreate($backup,$old);
            try{
                self::atomicCreate($tmp,$next);
                if(function_exists('opcache_is_script_cached')&&opcache_is_script_cached($path)&&!opcache_invalidate($path,true))throw new RuntimeException('OPcache اجازه تازه‌سازی تنظیمات را نمی‌دهد؛ پشتیبانی هاست باید آن را اصلاح کند.');
                if(!hash_equals($proof['revision'],hash_file('sha256',$path)))throw new RuntimeException('فایل اتصال در زمان بررسی تغییر کرد؛ ذخیره متوقف شد.');
                self::audit($owner,'prepared');Auth::invalidateAllSessions();
                if(!rename($tmp,$path))throw new RuntimeException('جایگزینی اتمی تنظیمات انجام نشد؛ فایل قبلی حفظ شده است.');
            }finally{if(is_file($tmp))@unlink($tmp);}
            // Atomic commit is complete. A later logging failure must never report a failed/retryable save.
            try{self::audit($owner,'committed');}catch(Throwable){}
        });
    }
}
