<?php
declare(strict_types=1);
namespace App\Sms;
final class Credentials
{
    public static function redact(string $text,array $config): string
    {
        $secrets=[];$values=[];
        foreach(['api_key','password','username'] as $k)$values[]=(string)($config[$k]??'');
        $collect=static function(array $data)use(&$collect,&$values):void{foreach($data as $k=>$v){if(is_array($v))$collect($v);elseif(is_scalar($v)&&preg_match('/password|api.?key|secret|token|username|authorization/i',(string)$k))$values[]=(string)$v;}};
        $collect(is_array($config['extra']??null)?$config['extra']:[]);
        $endpoint=(string)($config['endpoint']??'');$query=[];parse_str((string)parse_url($endpoint,PHP_URL_QUERY),$query);$collect($query);
        foreach([PHP_URL_USER,PHP_URL_PASS] as $part)$values[]=(string)parse_url($endpoint,$part);
        foreach($values as $original){$v=trim($original);if($v==='')continue;$secrets[]=$original;
            $j=json_encode($v,JSON_THROW_ON_ERROR);$ju=json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            array_push($secrets,$v,rawurlencode($v),urlencode($v),htmlspecialchars($v,ENT_QUOTES|ENT_XML1,'UTF-8'),substr($j,1,-1),substr($ju,1,-1),base64_encode($v));
        }
        usort($secrets,static fn($a,$b)=>strlen($b)<=>strlen($a));
        $text=str_replace(array_unique($secrets),'[REDACTED]',$text);
        $text=preg_replace('~((?:password|api[_-]?key|username|token|secret)\s*["\x27]?\s*[:=]\s*["\x27]?)[^\s"\x27<>&,}]+~i','$1[REDACTED]',$text)??'[redacted]';
        return $text;
    }
    public static function publicExtra(array $extra,array $config): array
    {
        $config['extra']=$extra;
        $walk=static function($data)use(&$walk,$config){if(!is_array($data))return is_string($data)&&self::redact($data,$config)!==$data?'[REDACTED]':$data;$out=[];foreach($data as $k=>$v)$out[$k]=preg_match('/password|api.?key|secret|token|username/i',(string)$k)?'[REDACTED]':$walk($v);return $out;};
        return $walk($extra);
    }
    public static function restoreRedactions(array $submitted,array $stored): array
    {
        foreach($submitted as $k=>&$v){if($v==='[REDACTED]'&&array_key_exists($k,$stored))$v=$stored[$k];elseif(is_array($v))$v=self::restoreRedactions($v,is_array($stored[$k]??null)?$stored[$k]:[]);}unset($v);return $submitted;
    }
}
