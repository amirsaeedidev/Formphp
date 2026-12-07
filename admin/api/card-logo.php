<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Audit;
use App\Auth;
use App\Helpers;
use App\Security;
use App\Settings;

Auth::requirePermission('settings.manage', true);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Helpers::json(['success'=>false, 'message'=>'روش درخواست معتبر نیست.'], 405);
}
if (!Helpers::verifyCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
    Helpers::json(['success'=>false, 'message'=>'درخواست امنیتی معتبر نیست.'], 419);
}

try {
    $data = Helpers::requestData();
    $action = (string) ($data['action'] ?? (!empty($_FILES['card_logo']) ? 'upload' : ''));
    $oldPath = safeCardLogoPath((string) Settings::get('card_logo_path', ''));

    if ($action === 'remove') {
        Settings::setMany(['card_logo_path'=>''], Auth::id());
        if ($oldPath !== null) @unlink(dirname(__DIR__, 2) . '/' . $oldPath);
        Audit::log('remove', 'card_logo', null, ['configured'=>$oldPath !== null], ['configured'=>false]);
        Helpers::json(['success'=>true, 'message'=>'لوگوی سفارشی کارت حذف شد و نشان پیش‌فرض نمایش داده می‌شود.', 'logo_url'=>'']);
    }

    if ($action !== 'upload') throw new RuntimeException('عملیات لوگوی کارت معتبر نیست.');
    $file = $_FILES['card_logo'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('فایل لوگوی کارت را انتخاب کنید.');
    }
    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > 2 * 1024 * 1024) {
        throw new RuntimeException('حجم لوگوی کارت باید کمتر از ۲ مگابایت باشد.');
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) throw new RuntimeException('فایل بارگذاری‌شده معتبر نیست.');

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $allowed = ['image/png'=>'png', 'image/jpeg'=>'jpg', 'image/webp'=>'webp'];
    $image = @getimagesize($tmp);
    if (!isset($allowed[$mime]) || $image === false) {
        throw new RuntimeException('لوگو باید تصویر واقعی PNG، JPG یا WEBP باشد.');
    }
    $width = (int) ($image[0] ?? 0); $height = (int) ($image[1] ?? 0);
    if ($width < 32 || $height < 32 || $width > 3000 || $height > 3000) {
        throw new RuntimeException('ابعاد لوگو باید بین ۳۲ و ۳۰۰۰ پیکسل باشد.');
    }

    $directory = dirname(__DIR__, 2) . '/assets/uploads';
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new RuntimeException('ساخت پوشه لوگوی کارت ممکن نشد.');
    }
    @chmod($directory, 0755);
    $relative = 'assets/uploads/card-logo-' . bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    $destination = dirname(__DIR__, 2) . '/' . $relative;
    if (!move_uploaded_file($tmp, $destination)) throw new RuntimeException('ذخیره لوگوی کارت ممکن نشد.');
    @chmod($destination, 0644);

    try {
        Settings::setMany(['card_logo_path'=>$relative], Auth::id());
    } catch (Throwable $exception) {
        @unlink($destination);
        throw $exception;
    }
    if ($oldPath !== null && $oldPath !== $relative) @unlink(dirname(__DIR__, 2) . '/' . $oldPath);
    Audit::log('update', 'card_logo', null, ['configured'=>$oldPath !== null], ['configured'=>true, 'mime'=>$mime, 'width'=>$width, 'height'=>$height]);
    Helpers::json([
        'success'=>true,
        'message'=>'لوگوی کارت بانکی ذخیره شد.',
        'logo_url'=>app_url('/' . $relative),
    ]);
} catch (Throwable $exception) {
    if (!(($exception instanceof RuntimeException && !($exception instanceof \PDOException)))) {
        Security::event('card_logo_error', 'critical', (string) Auth::id(), ['type'=>$exception::class]);
    }
    Helpers::json([
        'success'=>false,
        'message'=>($exception instanceof RuntimeException && !($exception instanceof \PDOException)) ? $exception->getMessage() : 'ذخیره لوگوی کارت انجام نشد.',
    ], ($exception instanceof RuntimeException && !($exception instanceof \PDOException)) ? 422 : 500);
}

function safeCardLogoPath(string $path): ?string
{
    $path = trim(str_replace('\\', '/', $path));
    return preg_match('~\Aassets/uploads/card-logo-[a-f0-9]{32}\.(?:png|jpg|webp)\z~D', $path) ? $path : null;
}
