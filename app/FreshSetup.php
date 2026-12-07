<?php
declare(strict_types=1);
namespace App;
use PDO;
use RuntimeException;
use Throwable;
/** Offline-provisioned setup capability; never a public first-visitor-wins installer. */
final class FreshSetup
{
    private static function storage(string $name): string { return dirname(__DIR__).'/storage/'.$name; }
    private static function gate(): array
    {
        $p=self::storage('.setup-access.json');if(!is_file($p)||is_link($p)||filesize($p)>4096)return [];
        $g=json_decode((string)file_get_contents($p),true);
        return is_array($g)&&preg_match('/^[a-f0-9]{64}$/D',(string)($g['token_hash']??''))?$g:[];
    }
    public static function available(): bool
    {
        if(!self::gate()||is_file(self::storage('.fresh-installed'))||is_file(self::storage('.mysql-setup-complete'))||file_exists(self::storage('.config-location.json')))return false;
        foreach(['APP_CONFIG_FILE','DB_HOST','DB_PORT','DB_NAME','DB_USER','DB_PASS'] as $k)if(getenv($k)!==false)return false;
        return !file_exists(Config::filePath());
    }
    public static function authorize(string $token): void
    {
        if(strlen($token)>128||!hash_equals((string)(self::gate()['token_hash']??''),hash('sha256',$token)))throw new RuntimeException('کد خصوصی نصب صحیح نیست؛ کد همراه بسته را وارد کنید.');
    }
    public static function rateLimit(): void
    {
        $path=self::storage('.setup-rate.json');if(is_link($path))throw new RuntimeException('فایل کنترل امنیتی معتبر نیست.');
        $f=fopen($path,'c+');if(!$f)throw new RuntimeException('پوشه storage برای PHP قابل نوشتن نیست.');
        try{chmod($path,0600);flock($f,LOCK_EX);$r=json_decode(stream_get_contents($f),true)?:[];$now=time();
            if(($r['until']??0)<=$now)$r=['until'=>$now+900,'total'=>0,'ips'=>[]];
            $ip=hash('sha256',Security::clientIp());if(($r['ips'][$ip]??0)>=8||$r['total']>=80)throw new RateLimitException('تعداد تلاش نصب بیش از حد مجاز است؛ ۱۵ دقیقه بعد دوباره تلاش کنید.',max(1,$r['until']-$now));
            $r['total']++;$r['ips'][$ip]=($r['ips'][$ip]??0)+1;rewind($f);ftruncate($f,0);fwrite($f,json_encode($r,JSON_THROW_ON_ERROR));fflush($f);
        }finally{flock($f,LOCK_UN);fclose($f);}
    }
    private static function text(array $v,string $key,int $max): string
    {
        $x=$v[$key]??'';if(!is_string($x)||strlen($x)>$max||!mb_check_encoding($x,'UTF-8')||str_contains($x,"\0"))throw new RuntimeException('ورودی فرم نصب معتبر نیست.');return $x;
    }
    private static function input(array $v): array
    {
        $c=['DB_HOST'=>trim(self::text($v,'DB_HOST',253)),'DB_PORT'=>'3306','DB_NAME'=>trim(self::text($v,'DB_NAME',64)),'DB_USER'=>trim(self::text($v,'DB_USER',128)),'DB_PASS'=>self::text($v,'DB_PASS',1024),'DB_CHARSET'=>'utf8mb4','SETUP_TOKEN'=>''];
        if(!in_array($c['DB_HOST'],['localhost','127.0.0.1'],true)||!preg_match('/^[a-zA-Z0-9_$-]{1,64}$/D',$c['DB_NAME'])||!preg_match('/^[a-zA-Z0-9_@.$-]{1,128}$/D',$c['DB_USER'])||$c['DB_PASS']==='')throw new RuntimeException('میزبان باید MySQL محلی باشد؛ نام کامل دیتابیس، کاربر و رمز را از cPanel وارد کنید.');
        $a=['username'=>trim(self::text($v,'owner_username',80)),'password'=>self::text($v,'owner_password',72),'name'=>trim(self::text($v,'owner_name',200)),'brand'=>trim(self::text($v,'brand_name',200)),'service'=>trim(self::text($v,'service_name',240))];
        if(!preg_match('/^[A-Za-z0-9_.-]{3,80}$/D',$a['username'])||strlen($a['password'])<12||!preg_match('/[A-Za-z]/',$a['password'])||!preg_match('/\d/',$a['password'])||$a['password']!==self::text($v,'owner_password_confirm',72)||mb_strlen($a['name'])<2||mb_strlen($a['name'])>80||mb_strlen($a['brand'])<2||mb_strlen($a['brand'])>60||mb_strlen($a['service'])<2||mb_strlen($a['service'])>100)throw new RuntimeException('مشخصات مالک و کسب‌وکار را کامل کنید؛ رمز مالک حداقل ۱۲ نویسه شامل حرف و عدد و تکرار آن یکسان باشد.');
        $a['price']=filter_var($v['price_toman']??null,FILTER_VALIDATE_INT);$a['duration']=filter_var($v['duration_minutes']??null,FILTER_VALIDATE_INT);
        if($a['price']===false||$a['price']<0||$a['price']>1000000000||$a['duration']===false||$a['duration']<5||$a['duration']>720)throw new RuntimeException('قیمت یا مدت خدمت اولیه معتبر نیست.');
        $a['start']=self::text($v,'shift_start',5);$a['end']=self::text($v,'shift_end',5);ScheduleRules::validateShift($a['start'],$a['end'],$a['duration']);
        if(ScheduleRules::startTimes(date('Y-m-d'),$a['start'],$a['end'],$a['duration'],$a['duration'])===[])throw new RuntimeException('بازه کاری باید حداقل یک نوبت کامل داشته باشد.');
        $days=$v['days']??[];if(!is_array($days)||!$days||count($days)>7)throw new RuntimeException('حداقل یک روز کاری انتخاب کنید.');$a['days']=[];
        foreach($days as $d){if(!is_string($d)||!preg_match('/^[0-6]$/D',$d))throw new RuntimeException('روز کاری معتبر نیست.');$a['days'][]=(int)$d;}$a['days']=array_values(array_unique($a['days']));
        return [$c,$a];
    }
    private static function connect(array $c): PDO
    {
        try{
            $p=new MysqlPDO('mysql:host='.$c['DB_HOST'].';port=3306;dbname='.$c['DB_NAME'].';charset=utf8mb4',$c['DB_USER'],$c['DB_PASS'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_STRINGIFY_FETCHES=>false,PDO::ATTR_TIMEOUT=>5,PDO::ATTR_STATEMENT_CLASS=>[NativeStatement::class],PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false]);
            $p->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");$p->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY'");$p->exec("SET SESSION time_zone='+03:30'");return $p;
        }catch(Throwable){throw new RuntimeException('اتصال MySQL برقرار نشد؛ نام کامل دیتابیس، کاربر، رمز و افزودن کاربر به دیتابیس در cPanel را بررسی کنید.');}
    }
    private static function supportedVersion(string $raw): bool
    {
        $maria=stripos($raw,'MariaDB')!==false;$version=preg_replace('/^5\.5\.5-/','',$raw);
        return preg_match('/^(\d+\.\d+\.\d+)/',$version,$m)===1&&version_compare($m[1],$maria?'10.6.0':'8.0.16','>=');
    }
    private static function permissions(PDO $p,string $name): void
    {
        $need=['SELECT','INSERT','UPDATE','DELETE','CREATE','ALTER','INDEX','REFERENCES'];$have=[];
        foreach($p->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $line){
            if(!preg_match('/^GRANT (.+) ON (.+)\.\* TO /i',(string)$line,$m))continue;
            $scope=str_replace(['`','\\_','\\%'],['','_','%'],$m[2]);if($scope!=='*'&&$scope!==$name)continue;
            $priv=explode(', ',strtoupper($m[1]));$have=in_array('ALL PRIVILEGES',$priv,true)?$need:array_merge($have,$priv);
        }
        if(array_diff($need,$have))throw new RuntimeException('کاربر دیتابیس دسترسی کافی ندارد؛ در cPanel، ALL PRIVILEGES همان دیتابیس را فعال کنید.');
    }
    private static function privateDirectory(): string
    {
        $root=realpath(dirname(__DIR__));$document=realpath($_SERVER['DOCUMENT_ROOT']??'')?:$root;
        if(!$root||!$document)throw new RuntimeException('ریشه نصب قابل تشخیص نیست.');
        // cPanel root/subfolder/addon beneath public_html: always escape the entire public tree.
        if(preg_match('~^(.*?)/(?:public_html|www|htdocs)(?:/|$)~',$root,$m))$home=realpath($m[1]);else $home=realpath(dirname($document));
        if(!$home||$home==='/'||$home===$root||str_starts_with($home,$document.'/')||!is_writable($home))throw new RuntimeException('PHP اجازه ساخت پوشه خصوصی خارج از webroot را ندارد؛ پشتیبانی هاست باید این دسترسی را فراهم کند. فایل رمز داخل پوشه عمومی ذخیره نمی‌شود.');
        $dir=$home.'/.booking-private-'.substr(hash('sha256',$root),0,16);
        if(is_link($dir))throw new RuntimeException('پوشه خصوصی نباید symlink باشد.');
        if(!is_dir($dir)&&!mkdir($dir,0700))throw new RuntimeException('ساخت پوشه خصوصی ممکن نشد.');chmod($dir,0700);
        if(!is_writable($dir))throw new RuntimeException('پوشه خصوصی برای PHP قابل نوشتن نیست.');return $dir;
    }
    private static function create(string $path,string $value): void
    {
        $f=fopen($path,'xb');if(!$f)throw new RuntimeException('ساخت فایل خصوصی ممکن نشد.');
        try{chmod($path,0600);$offset=0;while($offset<strlen($value)){$n=fwrite($f,substr($value,$offset));if(!$n)throw new RuntimeException('فضای دیسک کافی نیست.');$offset+=$n;}if(!fflush($f))throw new RuntimeException('ذخیره فایل کامل نشد.');if(function_exists('fsync')&&!fsync($f))throw new RuntimeException('ثبت فایل روی دیسک کامل نشد.');}finally{fclose($f);}
    }
    private static function state(array $value): void
    {
        $p=self::storage('.fresh-install-state.json');$tmp=$p.'.'.bin2hex(random_bytes(8)).'.tmp';
        try{self::create($tmp,json_encode($value,JSON_THROW_ON_ERROR));if(!rename($tmp,$p))throw new RuntimeException('ثبت وضعیت نصب ممکن نشد.');}finally{if(is_file($tmp))@unlink($tmp);}
    }
    private static function publish(string $config): void
    {
        $pointer=self::storage('.config-location.json');if(file_exists($pointer))throw new RuntimeException('اتصال قبلاً فعال شده است.');
        $tmp=$pointer.'.'.bin2hex(random_bytes(8)).'.tmp';
        try{self::create($tmp,json_encode(['path'=>$config,'version'=>1],JSON_THROW_ON_ERROR));if(!rename($tmp,$pointer))throw new RuntimeException('فعال‌سازی فایل اتصال انجام نشد؛ با همان مشخصات دوباره اقدام کنید.');}finally{if(is_file($tmp))@unlink($tmp);}
        // The pointer is the commit point and already closes setup, even if this marker cannot be written.
        try{self::create(self::storage('.fresh-installed'),gmdate(DATE_ATOM));}catch(Throwable){}
        Config::reload();
    }
    public static function install(array $v): void
    {
        if(!self::available())throw new RuntimeException('نصب اولیه بسته است.');
        if(PHP_VERSION_ID<80200||PHP_INT_SIZE<8)throw new RuntimeException('PHP 8.2 یا جدیدتر، ۶۴ بیتی لازم است.');
        foreach(['pdo_mysql','mbstring','curl','fileinfo','openssl','session'] as $extension)if(!extension_loaded($extension))throw new RuntimeException('افزونه‌های لازم PHP را در cPanel فعال کنید: pdo_mysql، mbstring، curl، fileinfo، openssl، session.');
        self::authorize(self::text($v,'install_key',128));[$c,$a]=self::input($v);
        if(($v['confirm_install']??'')!=='1')throw new RuntimeException('ساخت سایت روی دیتابیس خالی را تأیید کنید.');
        $lockPath=self::storage('.fresh-install.lock');if(is_link($lockPath))throw new RuntimeException('فایل قفل نصب معتبر نیست.');$lock=fopen($lockPath,'c');if(!$lock)throw new RuntimeException('پوشه storage برای PHP قابل نوشتن نیست.');
        $p=null;$dbLock=null;
        try{
            chmod($lockPath,0600);if(!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('یک نصب دیگر در حال اجراست؛ نتیجه آن را بررسی کنید.');
            if(!self::available())throw new RuntimeException('نصب اولیه قبلاً تکمیل شده است.');
            $dir=self::privateDirectory();$p=self::connect($c);
            if(!self::supportedVersion((string)$p->query('SELECT VERSION()')->fetchColumn()))throw new RuntimeException('نسخه سرور پشتیبانی نمی‌شود؛ MariaDB 10.6+ یا MySQL 8.0.16+ لازم است.');
            self::permissions($p,$c['DB_NAME']);
            // A filesystem lock alone cannot protect two different web roots using the same DB.
            $name='booking_fresh_'.substr(hash('sha256',$c['DB_NAME']),0,48);$q=$p->prepare('SELECT GET_LOCK(:name,0)');$q->execute(['name'=>$name]);
            if((int)$q->fetchColumn()!==1)throw new RuntimeException('نصب دیگری روی همین دیتابیس در حال اجراست؛ نتیجه آن را بررسی کنید.');$dbLock=$name;
            $digest=hash_hmac('sha256',json_encode([$c,$a['username']],JSON_THROW_ON_ERROR),(string)self::gate()['token_hash']);
            $stateFile=self::storage('.fresh-install-state.json');$state=is_file($stateFile)?json_decode((string)file_get_contents($stateFile),true):[];
            // Recover an already-verified installation after a filesystem publication failure. No DDL or reseeding.
            if(($state['phase']??'')==='ready'&&hash_equals((string)($state['digest']??''),$digest)){
                $cfg=(string)($state['path']??'');if(!str_starts_with($cfg,$dir.'/connection-')||!is_file($cfg)||is_link($cfg))throw new RuntimeException('فایل خصوصی بازیابی نصب معتبر نیست.');
                DataArchive::assertSchema($p);$q=$p->prepare("SELECT password_hash FROM admins WHERE username=:u AND role='owner' AND active=1");$q->execute(['u'=>$a['username']]);$hash=$q->fetchColumn();
                if(!$hash||!password_verify($a['password'],(string)$hash)||DataArchive::fingerprints($p)!==($state['fingerprints']??null))throw new RuntimeException('داده یا مالک نصب نیمه‌تمام تغییر کرده است؛ نصب خودکار متوقف شد.');
                if(!hash_equals((string)($state['config_sha256']??''),hash_file('sha256',$cfg)))throw new RuntimeException('فایل اتصال نصب نیمه‌تمام تغییر کرده است.');
                self::publish($cfg);return;
            }
            if((int)$p->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==0)throw new RuntimeException('دیتابیس باید کاملاً خالی باشد؛ هیچ جدول یا داده موجودی حذف نمی‌شود. برای نصب تازه یک دیتابیس خالی بسازید.');
            $cfg=$dir.'/connection-'.bin2hex(random_bytes(16)).'.php';$c['BACKUP_PATH']=$dir.'/backups';
            if(!is_dir($c['BACKUP_PATH'])&&!mkdir($c['BACKUP_PATH'],0700))throw new RuntimeException('ساخت محل خصوصی پشتیبان ممکن نشد.');
            self::create($cfg,"<?php\n// Private configuration generated by the one-time installer.\nreturn ".var_export($c,true).";\n");
            if(!file_exists(self::storage('.app-key')))self::create(self::storage('.app-key'),base64_encode(random_bytes(48)));
            if(is_link(self::storage('.app-key'))||strlen(trim((string)file_get_contents(self::storage('.app-key'))))<32)throw new RuntimeException('کلید برنامه معتبر نیست.');
            if(!file_exists(self::storage('.session-generation')))self::create(self::storage('.session-generation'),bin2hex(random_bytes(32)));
            self::state(['phase'=>'creating','digest'=>$digest,'path'=>$cfg]);
            Installer::fresh($p,$a['username'],$a['password'],$a['name']);
            $p->beginTransaction();
            try{
                Settings::setMany(['brand_name'=>$a['brand'],'schedule_default_start'=>$a['start'],'schedule_default_end'=>$a['end'],'schedule_default_interval'=>['value'=>$a['duration'],'type'=>'integer'],'slot_interval_minutes'=>['value'=>$a['duration'],'type'=>'integer']],null,$p);
                $q=$p->prepare('UPDATE services SET name=:name,price_toman=:price,duration_minutes=:duration');$q->execute(['name'=>$a['service'],'price'=>$a['price'],'duration'=>$a['duration']]);
                $q=$p->prepare('INSERT INTO business_hours(day_of_week,shift_start,shift_end,slot_interval_minutes,active,created_at,updated_at)VALUES(:day,:start,:end,:interval,1,:created,:updated)');$now=date('Y-m-d H:i:s');
                foreach($a['days'] as $day)$q->execute(['day'=>$day,'start'=>$a['start'],'end'=>$a['end'],'interval'=>$a['duration'],'created'=>$now,'updated'=>$now]);
                $p->commit();
            }catch(Throwable $e){if($p->inTransaction())$p->rollBack();throw $e;}
            DataArchive::assertSchema($p);if(DataArchive::foreignKeyViolations($p))throw new RuntimeException('کنترل پیوندهای دیتابیس موفق نبود.');
            self::state(['phase'=>'ready','digest'=>$digest,'path'=>$cfg,'config_sha256'=>hash_file('sha256',$cfg),'fingerprints'=>DataArchive::fingerprints($p)]);
            self::publish($cfg);
        }finally{if($p&&$dbLock){try{$q=$p->prepare('SELECT RELEASE_LOCK(:name)');$q->execute(['name'=>$dbLock]);}catch(Throwable){}}flock($lock,LOCK_UN);fclose($lock);}
    }
}
