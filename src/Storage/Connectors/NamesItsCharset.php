<?php

namespace Justrau\Orrery\Storage\Connectors;

use Justrau\Orrery\Storage\PackageSession;
use PDO;

/**
 * Gives PDO the session's charset in the DSN when PDO escapes the values
 * itself (emulated prepares). Laravel sends the charset only with SET NAMES,
 * which PDO does not see: it would escape with the server's default charset,
 * and a backslash can be a part of a character there (gbk, sjis).
 *
 * The class that uses this trait extends Illuminate\Database\Connectors\MySqlConnector.
 */
trait NamesItsCharset
{
    /**
     * @param  array<string, mixed>  $config
     * @return string
     */
    protected function getDsn(array $config)
    {
        $dsn = parent::getDsn($config);
        $charset = PackageSession::clientEscapedCharset($config);

        return (((array) ($config['options'] ?? []))[PDO::ATTR_EMULATE_PREPARES] ?? false) && $charset !== null
            ? $dsn.';charset='.$charset
            : $dsn;
    }
}
