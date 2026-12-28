<?php

namespace Justrau\Orrery\Storage\Connectors;

use Illuminate\Database\Connectors\MySqlConnector as LaravelConnector;

/**
 * Laravel's MySQL connector for a package session, which connects once
 * (ConnectsOnce, SessionConnectionFactory) and
 * names its charset to PDO (NamesItsCharset).
 */
final class MySqlConnector extends LaravelConnector
{
    use ConnectsOnce, NamesItsCharset;
}
