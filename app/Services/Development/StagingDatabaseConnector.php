<?php

namespace App\Services\Development;

use Illuminate\Database\Connectors\ConnectorInterface;
use Illuminate\Http\Request;

final class StagingDatabaseConnector implements ConnectorInterface
{
    public function __construct(private ConnectorInterface $connector) {}

    public function connect(#[\SensitiveParameter] array $config)
    {
        $started = hrtime(true);
        // The PDO DSN already selects the configured database.
        $config['use_db_after_connecting'] ??= false;
        $pdo = $this->connector->connect($config);

        $request = app()->bound('request') ? app('request') : null;
        if ($request instanceof Request && $request->attributes->has('portal_auth_timing')) {
            $previous = $request->attributes->get('portal_db_connect_ms', 0);
            $request->attributes->set('portal_db_connect_ms', $previous + (hrtime(true) - $started) / 1_000_000);
        }

        return $pdo;
    }
}
