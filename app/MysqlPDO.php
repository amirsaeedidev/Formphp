<?php
declare(strict_types=1);
namespace App;
use PDO;
use PDOStatement;
final class MysqlPDO extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $seen = []; $aliases = [];
        // SQL literals, quoted identifiers and comments are never rewritten.
        $pattern = '~\x27(?:\x27\x27|\\\\.|[^\x27\\\\])*\x27|"(?:""|\\\\.|[^"\\\\])*"|`(?:``|[^`])*`|--[^\r\n]*|/\*.*?\*/|\#[^\r\n]*|:([A-Za-z_][A-Za-z0-9_]*)~s';
        $query = preg_replace_callback($pattern, static function(array $m) use (&$seen, &$aliases): string {
            if (!isset($m[1]) || $m[1] === '') return $m[0];
            $key = $m[1]; $n = $seen[$key] = ($seen[$key] ?? 0) + 1;
            if ($n === 1) return $m[0];
            $alias = '_mysql_repeat_'.$key.'_'.$n;
            $aliases[$key][] = $alias;
            return ':'.$alias;
        }, $query);
        $stmt = parent::prepare($query, $options);
        if ($stmt instanceof NativeStatement) $stmt->setAliases($aliases);
        return $stmt;
    }
}
