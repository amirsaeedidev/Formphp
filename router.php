<?php
declare(strict_types=1);

// Secure router for PHP's built-in server. Production Apache/Nginx must apply equivalent deny rules.
$uri=(string)($_SERVER['REQUEST_URI']??'/');
$path=rawurldecode((string)(parse_url($uri,PHP_URL_PATH)?:'/'));
$root=__DIR__;

// Application mount path (empty at domain root, e.g. "/booking" in a subdirectory).
$base=(static function():string{
    $configured=trim((string)(getenv('APP_BASE_PATH')?:''));
    if($configured!==''){$p='/'.trim(str_replace('\\','/',$configured),'/');return $p==='/'?'':rtrim($p,'/');}
    $script=str_replace('\\','/',(string)($_SERVER['SCRIPT_NAME']??''));
    return str_ends_with($script,'/router.php')?substr($script,0,-10):'';
})();
// Path relative to the application mount point.
$rel=$base!==''&&($path===$base||str_starts_with($path,$base.'/'))?substr($path,strlen($base)):$path;
if($rel==='')$rel='/';

$blocked=preg_match('#(?:^|/)\.#',$rel)||preg_match('#^/(?:app|database|scripts|storage|tests|BACKUP|migration|tools|config-example|docs)(?:/|$)#',$rel)||in_array($rel,['/router.php','/README.md','/AUDIT-REPORT.md','/package.json','/package-lock.json','/composer.json','/composer.lock'],true)||str_contains($path,"\0")||str_contains($path,'..');
if($blocked){http_response_code(404);header('Content-Type: text/plain; charset=UTF-8');echo 'یافت نشد';return true;}

if(preg_match('#^/api/bale-webhook\.php/([^/]{1,128})$#',$rel,$match)){
    $_SERVER['PATH_INFO']='/'.$match[1];
    $_SERVER['SCRIPT_NAME']=$base.'/api/bale-webhook.php';
    require $root.'/api/bale-webhook.php';
    return true;
}

// Redirect /admin/* to /zpanel/* to hide the admin path
if($rel==='/admin'||$rel==='/admin/'||str_starts_with($rel,'/admin/')){header('Location: '.$base.'/zpanel'.substr($rel,6));return true;}
// Serve /zpanel/* by mapping to /admin/* files
if($rel==='/zpanel'||$rel==='/zpanel/'){header('Location: '.$base.'/zpanel/login.php');return true;}
if(preg_match('#^/zpanel/(.+)$#',$rel,$zmatch)){
    $inner='/admin/'.$zmatch[1];
    $candidate=realpath($root.$inner);
    if($candidate&&str_starts_with($candidate,$root.DIRECTORY_SEPARATOR.'admin'.DIRECTORY_SEPARATOR)&&is_file($candidate)){
        $ext=strtolower(pathinfo($candidate,PATHINFO_EXTENSION));
        if($ext==='php'){
            // Expose the physical admin script so app URL/base-path detection stays correct.
            $_SERVER['SCRIPT_FILENAME']=$candidate;
            $_SERVER['SCRIPT_NAME']=$base.'/admin/'.ltrim(substr($candidate,strlen($root.DIRECTORY_SEPARATOR.'admin')),'/');
            require $candidate;
            return true;
        }
        if(in_array($ext,['css','js','woff2','png','jpg','jpeg','gif','svg','webp','ico'],true)){
            $mime=['css'=>'text/css','js'=>'application/javascript','woff2'=>'font/woff2','png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif','svg'=>'image/svg+xml','webp'=>'image/webp','ico'=>'image/x-icon'];
            header('Content-Type: '.($mime[$ext]??'application/octet-stream'));
            readfile($candidate);
            return true;
        }
    }
}

$candidate=realpath($root.$rel);
if($candidate&&str_starts_with($candidate,$root.DIRECTORY_SEPARATOR)&&is_file($candidate)){
    $extension=strtolower(pathinfo($candidate,PATHINFO_EXTENSION));
    if(in_array($extension,['php','css','js','woff2','png','jpg','jpeg','gif','svg','webp','ico'],true))return false;
}
if($rel==='/'){require $root.'/index.php';return true;}
http_response_code(404);header('Content-Type: text/plain; charset=UTF-8');echo 'یافت نشد';return true;
