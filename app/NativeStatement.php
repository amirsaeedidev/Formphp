<?php
declare(strict_types=1);
namespace App;
use PDO;
use PDOStatement;
/** Maps repeated named parameters to distinct native placeholders; no SQL interpolation. */
final class NativeStatement extends PDOStatement
{
    private array $aliases = [];
    protected function __construct() {}
    public function setAliases(array $aliases): void { $this->aliases = $aliases; }
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $ok = parent::bindValue($param, $value, $type);
        foreach ($this->aliases[ltrim((string)$param, ':')] ?? [] as $alias) $ok = parent::bindValue(':'.$alias, $value, $type) && $ok;
        return $ok;
    }
    public function bindParam(string|int $param, mixed &$var, int $type = PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        $ok = parent::bindParam($param, $var, $type, $maxLength, $driverOptions);
        foreach ($this->aliases[ltrim((string)$param, ':')] ?? [] as $alias) $ok = parent::bindParam(':'.$alias, $var, $type, $maxLength, $driverOptions) && $ok;
        return $ok;
    }
    public function execute(?array $params = null): bool
    {
        if ($params === null) return parent::execute();
        foreach ($params as $key => $value) {
            $type = $value === null ? PDO::PARAM_NULL : (is_int($value) ? PDO::PARAM_INT : (is_bool($value) ? PDO::PARAM_BOOL : PDO::PARAM_STR));
            $this->bindValue(is_int($key) ? $key + 1 : ':'.ltrim($key, ':'), $value, $type);
        }
        return parent::execute();
    }
}
