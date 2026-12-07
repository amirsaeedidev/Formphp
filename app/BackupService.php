<?php
declare(strict_types=1);
namespace App;
use PDO;
use RuntimeException;
use Throwable;
final class BackupService
{
    private const MAX_UPLOAD_BYTES=104857600;
    public static function directory(): string
    {
        $dir=Config::get('BACKUP_PATH',dirname(__DIR__).'/BACKUP');
        if(!is_dir($dir)&&!mkdir($dir,0700,true))throw new RuntimeException('ساخت پوشه پشتیبان ممکن نشد.');
        @chmod($dir,0700);return $dir;
    }
    public static function create(PDO $pdo,string $reason='manual'): string
    {
        $reason=substr(preg_replace('/[^a-z0-9_-]+/i','-',$reason)?:'backup',0,60);
        $path=self::directory().'/'.date('Ymd-His').'-'.$reason.'-'.bin2hex(random_bytes(3)).'.mbbackup';
        // Shared hosting: PHP snapshot, no shell, passwords in argv, executable SQL, or client binary required.
        DataArchive::write($pdo,$path);self::rotate($path);return $path;
    }
    private static function rotate(string $newPath): void
    {
        $keep=max(0,(int)Config::get('BACKUP_KEEP_FILES','20'));
        if($keep===0)return; // Optional unlimited retention.
        $files=array_values(array_filter(glob(self::directory().'/*.mbbackup')?:[],static fn($p)=>$p!==$newPath&&!str_contains(basename($p),'pre-restore')&&!is_link($p)));
        usort($files,static fn($a,$b)=>(filemtime($b)?:0)<=>(filemtime($a)?:0));
        // Only new-format routine backups rotate. Never delete old source databases/safety snapshots.
        foreach(array_slice($files,max(0,$keep-1)) as $file)@unlink($file);
    }
    public static function catalog(): array
    {
        $files=glob(self::directory().'/*.{mbbackup,sqlite,sqlite3,db}',GLOB_BRACE)?:[];
        usort($files,static fn($a,$b)=>(filemtime($b)?:0)<=>(filemtime($a)?:0));$out=[];
        foreach($files as $file){
            try{$info=self::validate($file);}catch(Throwable){$info=['valid'=>false,'integrity'=>'نامعتبر یا آرشیو قدیمی؛ نیازمند تبدیل آفلاین','schema_version'=>null];}
            $out[]=['name'=>basename($file),'size'=>(int)filesize($file),'created_at'=>date('Y-m-d H:i:s',(int)filemtime($file)),'schema_version'=>$info['schema_version'],'integrity'=>$info['integrity'],'valid'=>$info['valid'],'reason'=>str_contains($file,'pre-restore')?'پیش از بازیابی':(str_contains($file,'uploaded')?'بارگذاری‌شده':'پشتیبان')];
        }
        return $out;
    }
    public static function pathForName(string $name): string
    {
        if(!preg_match('/^[a-z0-9][a-z0-9_-]{1,150}\.(mbbackup|sqlite|sqlite3|db)$/iD',$name))throw new RuntimeException('نام فایل پشتیبان معتبر نیست.');
        $path=self::directory().'/'.$name;$real=realpath($path);$root=realpath(self::directory());
        if(!$real||!$root||is_link($path)||!is_file($path)||!str_starts_with($real,$root.DIRECTORY_SEPARATOR))throw new RuntimeException('فایل پشتیبان پیدا نشد.');return $real;
    }
    public static function storeUploaded(array $file): string
    {
        if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||(int)($file['size']??0)<=0||(int)$file['size']>self::MAX_UPLOAD_BYTES||!is_uploaded_file((string)($file['tmp_name']??'')))throw new RuntimeException('فایل پشتیبان معتبر با حجم کمتر از ۱۰۰ مگابایت انتخاب کنید.');
        if(!str_ends_with(strtolower((string)$file['name']),'.mbbackup'))throw new RuntimeException('فقط فایل داده‌ای mbbackup این سامانه مجاز است.');
        $path=self::directory().'/'.date('Ymd-His').'-uploaded-'.bin2hex(random_bytes(3)).'.mbbackup';
        if(!move_uploaded_file($file['tmp_name'],$path))throw new RuntimeException('ذخیره فایل ممکن نشد.');chmod($path,0600);
        try{self::validate($path);}catch(Throwable $e){@unlink($path);throw $e;}return $path;
    }
    public static function validate(string $path): array { try { return DataArchive::inspect($path); } catch (\JsonException) { throw new RuntimeException('قالب فایل پشتیبان نامعتبر یا ناقص است.'); } }
    public static function restore(PDO $pdo,string $sourcePath): array
    {
        self::validate($sourcePath);
        $staged=tempnam(self::directory(),'.restore-');if(!$staged||!copy($sourcePath,$staged))throw new RuntimeException('آماده‌سازی بازیابی ممکن نشد.');chmod($staged,0600);
        try{return Database::exclusive(static function()use($pdo,$staged,$sourcePath):array{
            self::validate($staged);$pre=self::create($pdo,'pre-restore');
            // Invalidate before commit; even a failed restore cannot retain a stale privileged session.
            Auth::invalidateAllSessions();
            $result=DataArchive::load($pdo,$staged,true);Settings::clearCache();
            return $result+['restored_from'=>basename($sourcePath),'pre_restore_backup'=>basename($pre),'source_schema_version'=>SchemaUpgrades::VERSION];
        });}finally{@unlink($staged);}
    }
}
