<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/app/bootstrap.php';

use App\Audit;
use App\Auth;
use App\Branding;
use App\Helpers;
use App\Security;
use App\Settings;

Auth::requirePermission('settings.manage',true);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')Helpers::json(['success'=>false,'message'=>'روش درخواست معتبر نیست.'],405);
if(!Helpers::verifyCsrf($_SERVER['HTTP_X_CSRF_TOKEN']??null))Helpers::json(['success'=>false,'message'=>'درخواست امنیتی معتبر نیست.'],419);

try{
    $data=Helpers::requestData();
    $asset=(string)($data['asset']??($_POST['asset']??''));
    $action=(string)($data['action']??($_POST['action']??'upload'));
    $types=[
        'profile'=>['key'=>'profile_image_path','prefix'=>'brand-profile','label'=>'تصویر پروفایل','min'=>128,'max'=>4000,'max_size'=>4*1024*1024],
        'favicon'=>['key'=>'favicon_path','prefix'=>'favicon','label'=>'فاوآیکون','min'=>32,'max'=>1024,'max_size'=>2*1024*1024],
    ];
    if(!isset($types[$asset]))throw new RuntimeException('نوع تصویر برند معتبر نیست.');
    $config=$types[$asset];
    $oldPath=Branding::safePath((string)Settings::get($config['key'],''),$config['prefix']);

    if($action==='remove'){
        Settings::setMany([$config['key']=>''],Auth::id());
        if($oldPath!==null)@unlink(dirname(__DIR__,2).'/'.$oldPath);
        Audit::log('remove','branding_asset',null,['asset'=>$asset,'configured'=>$oldPath!==null],['asset'=>$asset,'configured'=>false]);
        Helpers::json(['success'=>true,'message'=>$config['label'].' حذف شد.','asset'=>$asset,'url'=>$asset==='favicon'?app_url('/assets/favicon.svg'):'']);
    }
    if($action!=='upload')throw new RuntimeException('عملیات تصویر برند معتبر نیست.');
    $file=$_FILES['asset_file']??null;
    if(!is_array($file)||($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new RuntimeException('فایل '.$config['label'].' را انتخاب کنید.');
    $size=(int)($file['size']??0);
    if($size<=0||$size>$config['max_size'])throw new RuntimeException('حجم '.$config['label'].' از حد مجاز بیشتر است.');
    $tmp=(string)($file['tmp_name']??'');
    if($tmp===''||!is_uploaded_file($tmp))throw new RuntimeException('فایل بارگذاری‌شده معتبر نیست.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $allowed=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'];
    $image=@getimagesize($tmp);
    if(!isset($allowed[$mime])||$image===false)throw new RuntimeException($config['label'].' باید تصویر واقعی PNG، JPG یا WEBP باشد.');
    $width=(int)($image[0]??0);$height=(int)($image[1]??0);
    if($width<$config['min']||$height<$config['min']||$width>$config['max']||$height>$config['max'])throw new RuntimeException('ابعاد '.$config['label'].' باید بین '.$config['min'].' و '.$config['max'].' پیکسل باشد.');
    if($asset==='favicon'&&abs($width-$height)>max(4,(int)round(max($width,$height)*0.08)))throw new RuntimeException('فاوآیکون باید مربع باشد.');

    $directory=dirname(__DIR__,2).'/assets/uploads';
    if(!is_dir($directory)&&!mkdir($directory,0755,true)&&!is_dir($directory))throw new RuntimeException('ساخت پوشه تصاویر برند ممکن نشد.');
    @chmod($directory,0755);
    $relative='assets/uploads/'.$config['prefix'].'-'.bin2hex(random_bytes(16)).'.'.$allowed[$mime];
    $destination=dirname(__DIR__,2).'/'.$relative;
    if(!move_uploaded_file($tmp,$destination))throw new RuntimeException('ذخیره '.$config['label'].' ممکن نشد.');
    @chmod($destination,0644);
    try{Settings::setMany([$config['key']=>$relative],Auth::id());}catch(Throwable$exception){@unlink($destination);throw$exception;}
    if($oldPath!==null&&$oldPath!==$relative)@unlink(dirname(__DIR__,2).'/'.$oldPath);
    Audit::log('update','branding_asset',null,['asset'=>$asset,'configured'=>$oldPath!==null],['asset'=>$asset,'configured'=>true,'mime'=>$mime,'width'=>$width,'height'=>$height]);
    $updatedUrl=$asset==='favicon'?Branding::faviconUrl():Branding::profileUrl();
    Helpers::json(['success'=>true,'message'=>$config['label'].' ذخیره و در سایت به‌روزرسانی شد.','asset'=>$asset,'url'=>$updatedUrl]);
}catch(Throwable$exception){
    if(!(($exception instanceof RuntimeException && !($exception instanceof \PDOException))))Security::event('branding_asset_error','critical',(string)Auth::id(),['type'=>$exception::class]);
    Helpers::json(['success'=>false,'message'=>($exception instanceof RuntimeException && !($exception instanceof \PDOException))?$exception->getMessage():'ذخیره تصویر برند انجام نشد.'],($exception instanceof RuntimeException && !($exception instanceof \PDOException))?422:500);
}
