<?php
declare(strict_types=1);
namespace App\Sms;
/** Protected diagnostic response, never the request/credentials; logging cannot change delivery outcome. */
final class ResponseLog
{
    public static function append(int $logId,SmsResult $result,array $config): void
    {
        try{
            $dir=dirname(__DIR__,2).'/storage/logs';if(!is_dir($dir))mkdir($dir,0700,true);
            $record=['time'=>gmdate(DATE_ATOM),'sms_log_id'=>$logId,'provider'=>(string)($config['provider']??''),'success'=>$result->success,'error_code'=>$result->errorCode,'uncertain'=>$result->uncertain,'response'=>$result->response];
            if(is_array($record['response'])&&isset($record['response']['raw']))$record['response']['raw']=Credentials::redact((string)$record['response']['raw'],$config);
            $line=json_encode($record,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR)."\n";
            $path=$dir.'/sms-provider-'.date('Y-m-d').'.jsonl';$fh=fopen($path,'ab');if(!$fh)return;
            @chmod($path,0600);if(flock($fh,LOCK_EX)){fwrite($fh,$line);fflush($fh);flock($fh,LOCK_UN);}fclose($fh);
        }catch(\Throwable){/* Sending must not be retried merely because diagnostic logging failed. */}
    }
}
