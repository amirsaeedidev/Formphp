<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
date_default_timezone_set('Asia/Tehran');
spl_autoload_register(static function(string $class):void{if(str_starts_with($class,'App\\')){ $p=dirname(__DIR__).'/app/'.str_replace('\\','/',substr($class,4)).'.php';if(is_file($p))require_once $p; }});
App\ErrorHandler::register();
