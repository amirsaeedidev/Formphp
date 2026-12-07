<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/app/bootstrap.php';

use App\Audit;
use App\Auth;
use App\Helpers;
use App\Location;
use App\Security;
use App\Settings;

Auth::requirePermission('settings.manage',true);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')Helpers::json(['success'=>false,'message'=>'روش درخواست معتبر نیست.'],405);
if(!Helpers::verifyCsrf($_SERVER['HTTP_X_CSRF_TOKEN']??null))Helpers::json(['success'=>false,'message'=>'درخواست امنیتی معتبر نیست.'],419);

try {
    $data=Helpers::requestData();
    $action=(string)($data['action']??($_POST['action']??'upload'));
    $oldPath=Location::imagePath();
    if($action==='remove'){
        Settings::setMany(['location_map_image_path'=>''],Auth::id());
        if($oldPath!==null)@unlink(dirname(__DIR__,2).'/'.$oldPath);
        Audit::log('remove','location_map',null,['configured'=>$oldPath!==null],['configured'=>false]);
        Helpers::json(['success'=>true,'message'=>'تصویر موقعیت حذف شد.','url'=>'']);
    }
    if($action!=='upload')throw new RuntimeException('عملیات تصویر موقعیت معتبر نیست.');
    $file=$_FILES['location_map_file']??null;
    if(!is_array($file)||($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new RuntimeException('تصویر موقعیت را انتخاب کنید.');
    $size=(int)($file['size']??0);
    if($size<=0||$size>6*1024*1024)throw new RuntimeException('حجم تصویر موقعیت باید حداکثر ۶ مگابایت باشد.');
    $tmp=(string)($file['tmp_name']??'');
    if($tmp===''||!is_uploaded_file($tmp))throw new RuntimeException('فایل بارگذاری‌شده معتبر نیست.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $allowed=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'];
    $image=@getimagesize($tmp);
    if(!isset($allowed[$mime])||$image===false)throw new RuntimeException('تصویر موقعیت باید PNG، JPG یا WEBP واقعی باشد.');
    $width=(int)($image[0]??0);$height=(int)($image[1]??0);
    if($width<320||$height<180||$width>6000||$height>6000)throw new RuntimeException('ابعاد تصویر موقعیت باید حداقل ۳۲۰×۱۸۰ و حداکثر ۶۰۰۰ پیکسل باشد.');
    $directory=dirname(__DIR__,2).'/assets/uploads';
    if(!is_dir($directory)&&!mkdir($directory,0755,true)&&!is_dir($directory))throw new RuntimeException('ساخت پوشه تصویر موقعیت ممکن نشد.');
    $relative='assets/uploads/location-map-'.bin2hex(random_bytes(16)).'.'.$allowed[$mime];
    $destination=dirname(__DIR__,2).'/'.$relative;
    if(!move_uploaded_file($tmp,$destination))throw new RuntimeException('ذخیره تصویر موقعیت ممکن نشد.');
    @chmod($destination,0644);
    try{Settings::setMany(['location_map_image_path'=>$relative],Auth::id());}catch(Throwable$exception){@unlink($destination);throw$exception;}
    if($oldPath!==null&&$oldPath!==$relative)@unlink(dirname(__DIR__,2).'/'.$oldPath);
    Audit::log('update','location_map',null,['configured'=>$oldPath!==null],['configured'=>true,'mime'=>$mime,'width'=>$width,'height'=>$height]);
    Helpers::json(['success'=>true,'message'=>'تصویر موقعیت ذخیره و در صفحه عمومی به‌روزرسانی شد.','url'=>Location::imageUrl()]);
}catch(Throwable$exception){
    if(!(($exception instanceof RuntimeException && !($exception instanceof \PDOException))))Security::event('location_map_error','critical',(string)Auth::id(),['type'=>$exception::class]);
    Helpers::json(['success'=>false,'message'=>($exception instanceof RuntimeException && !($exception instanceof \PDOException))?$exception->getMessage():'ذخیره تصویر موقعیت انجام نشد.'],($exception instanceof RuntimeException && !($exception instanceof \PDOException))?422:500);
}
