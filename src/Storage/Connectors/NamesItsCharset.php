<?php

namespace Justrau\Orrery\Storage\Connectors;

use Justrau\Orrery\Storage\PackageSession;

/**
 * Gives PDO the session's charset in the DSN, for the values that PDO escapes
 * itself (emulated prepares, PDO::quote()). Laravel sends the charset only
 * with SET NAMES, which PDO does not see: it would escape with the server's
 * default charset, and a backslash can be a part of a character there or
 * here (gbk, sjis).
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
        $charset = PackageSession::dsnCharset($config);

        return parent::getDsn($config).($charset === null ? '' : ';charset='.$charset);
    }
}
