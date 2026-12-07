<?php
declare(strict_types=1);

namespace App;

final class Auth
{
    private const DUMMY_PASSWORD_HASH='$2y$12$mPUgW72YVsTxv/oVrbN8vuDxxfKCiNBEn5myur.Nx54JoC6rmT4ka';
    private const ROLE_PERMISSIONS = [
        'owner' => ['*'],
        'manager' => ['dashboard.view','appointments.manage','payments.manage','customers.manage','services.manage','waiting.manage','sms.view','sms.manage','reports.view','settings.manage','activity.view'],
        'operator' => ['dashboard.view','appointments.manage','payments.manage','customers.manage','waiting.manage','sms.view'],
    ];

    private static function sessionGeneration(): string
    {
        $path=dirname(__DIR__).'/storage/.session-generation';
        return is_file($path) ? trim((string)file_get_contents($path)) : 'initial-mysql-generation';
    }
    public static function invalidateAllSessions(): void
    {
        $path=dirname(__DIR__).'/storage/.session-generation';$tmp=$path.'.tmp';
        if(file_put_contents($tmp,bin2hex(random_bytes(32)),LOCK_EX)===false)throw new \RuntimeException('ابطال نشست‌ها ناموفق بود.');
        chmod($tmp,0600);if(!rename($tmp,$path))throw new \RuntimeException('ابطال نشست‌ها ناموفق بود.');
    }

    public static function attempt(string $username, string $password): bool
    {
        $stmt=Database::connection()->prepare('SELECT * FROM admins WHERE username=:username AND active=1 LIMIT 1');
        $stmt->execute(['username'=>trim($username)]);
        $admin=$stmt->fetch();$valid=password_verify($password,(string)($admin['password_hash']??self::DUMMY_PASSWORD_HASH));
        if(!$admin||!$valid)return false;
        if (password_needs_rehash($admin['password_hash'], PASSWORD_DEFAULT)) {
            Database::connection()->prepare('UPDATE admins SET password_hash=:hash,updated_at=:now WHERE id=:id')->execute(['hash'=>password_hash($password,PASSWORD_DEFAULT),'now'=>date('Y-m-d H:i:s'),'id'=>$admin['id']]);
        }
        session_regenerate_id(true);
        $_SESSION['admin_id']=(int)$admin['id'];
        $_SESSION['auth_generation']=self::sessionGeneration();
        $_SESSION['admin_name']=(string)$admin['name'];
        $_SESSION['admin_role']=(string)$admin['role'];
        $_SESSION['admin_last_activity']=time();
        $_SESSION['admin_regenerated_at']=time();
        $_SESSION['admin_user_agent']=Security::fingerprint((string)($_SERVER['HTTP_USER_AGENT']??''));
        Database::connection()->prepare('UPDATE admins SET last_login_at=:now WHERE id=:id')->execute(['now'=>date('Y-m-d H:i:s'),'id'=>$admin['id']]);
        Audit::log('login','admin',(int)$admin['id'],null,null,'admin',(int)$admin['id']);
        Security::event('admin_login','info',(string)$admin['id'],['role'=>$admin['role']]);
        return true;
    }

    public static function check(): bool
    {
        return isset($_SESSION['admin_id']) && (int)$_SESSION['admin_id']>0;
    }

    public static function id(): ?int { return self::check() ? (int)$_SESSION['admin_id'] : null; }

    public static function role(): ?string { return self::check() ? (string)($_SESSION['admin_role']??'') : null; }

    public static function can(string $permission): bool
    {
        $role=self::role();
        if (!$role || !isset(self::ROLE_PERMISSIONS[$role])) return false;
        return in_array('*',self::ROLE_PERMISSIONS[$role],true) || in_array($permission,self::ROLE_PERMISSIONS[$role],true);
    }

    public static function user(): ?array
    {
        if (!self::check()) return null;
        if (!hash_equals(self::sessionGeneration(), (string)($_SESSION['auth_generation'] ?? ''))) { self::logout(); return null; }
        $last=(int)($_SESSION['admin_last_activity']??0);
        $ua=Security::fingerprint((string)($_SERVER['HTTP_USER_AGENT']??''));
        $expired = SecurityOptions::enabled('session_timeout') && $last < time() - 7200;
        $boundUserAgent = (string)($_SESSION['admin_user_agent']??'');
        $bindingMismatch = SecurityOptions::enabled('session_binding') && ($boundUserAgent === '' || !hash_equals($boundUserAgent, $ua));
        if ($expired || $bindingMismatch) {
            self::logout();
            return null;
        }
        if ((int)($_SESSION['admin_regenerated_at']??0)<time()-900) {
            session_regenerate_id(true);
            $_SESSION['admin_regenerated_at']=time();
        }
        $_SESSION['admin_last_activity']=time();
        $stmt=Database::connection()->prepare('SELECT id,name,username,role,must_change_password,last_login_at FROM admins WHERE id=:id AND active=1');
        $stmt->execute(['id'=>self::id()]);
        $user=$stmt->fetch()?:null;
        if (!$user) self::logout();
        return $user;
    }

    public static function requireAdmin(bool $api=false): void
    {
        $user=self::user();
        if($user){
            $path=Url::requestPath();
            if(SecurityOptions::enabled('forced_password_change')&&(int)($user['must_change_password']??0)===1&&!in_array($path,['/admin/settings.php','/admin/api/settings.php','/admin/logout.php'],true)){
                if($api)Helpers::json(['success'=>false,'message'=>'پیش از ادامه، رمز عبور اولیه را تغییر دهید.','code'=>'password_change_required'],403);
                header('Location: '.Url::to('/admin/settings.php').'#account');exit;
            }
            return;
        }
        self::denyUnauthenticated($api);
    }

    public static function requirePermission(string $permission, bool $api=false): void
    {
        self::requireAdmin($api);
        if (self::can($permission)) return;
        Security::event('admin_permission_denied','warning',(string)self::id(),['permission'=>$permission]);
        if ($api) Helpers::json(['success'=>false,'message'=>'برای این عملیات دسترسی کافی ندارید.'],403);
        http_response_code(403);
        echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><title>دسترسی غیرمجاز</title><body><main><h1>دسترسی غیرمجاز</h1><p>حساب شما اجازه مشاهده این بخش را ندارد.</p><a href="'.htmlspecialchars(Url::to('/admin/index.php'),ENT_QUOTES,'UTF-8').'">بازگشت به داشبورد</a></main></body></html>';
        exit;
    }

    private static function denyUnauthenticated(bool $api): never
    {
        self::logout(false);
        if ($api) Helpers::json(['success'=>false,'message'=>'نشست شما منقضی شده است.'],401);
        $return=rawurlencode(Url::safeAdminReturn((string)($_SERVER['REQUEST_URI']??'')));
        header('Location: '.Url::to('/admin/login.php').'?return='.$return);
        exit;
    }

    public static function logout(bool $destroy=true): void
    {
        unset($_SESSION['admin_id'],$_SESSION['admin_name'],$_SESSION['admin_role'],$_SESSION['admin_last_activity'],$_SESSION['admin_regenerated_at'],$_SESSION['admin_user_agent']);
        if ($destroy && session_status()===PHP_SESSION_ACTIVE) {
            $_SESSION=[];
            if (ini_get('session.use_cookies')) {
                $params=session_get_cookie_params();
                setcookie(session_name(),'',time()-42000,$params['path'],$params['domain'],$params['secure'],$params['httponly']);
            }
            session_destroy();
        }
    }
}
