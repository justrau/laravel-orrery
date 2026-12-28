<?php

namespace Justrau\Orrery\Storage\Connectors;

use Illuminate\Database\Connectors\MariaDbConnector as LaravelConnector;

/**
 * Laravel's MariaDB connector for a package session, which connects once
 * (ConnectsOnce, SessionConnectionFactory) and
 * names its charset to PDO (NamesItsCharset).
 */
final class MariaDbConnector extends LaravelConnector
{
    use ConnectsOnce, NamesItsCharset;
}
