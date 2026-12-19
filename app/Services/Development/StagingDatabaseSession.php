<?php

namespace App\Services\Development;

use Illuminate\Http\Request;
use Illuminate\Session\DatabaseSessionHandler;

final class StagingDatabaseSession extends DatabaseSessionHandler
{
    public function read($sessionId): string|false
    {
        $started = hrtime(true);
        $data = parent::read($sessionId);
        $this->measure('read', $started);

        return $data;
    }

    public function write($sessionId, $data): bool
    {
        $started = hrtime(true);
        if ($this->exists) {
            // An invalidated session must remain deleted if another request writes late.
            parent::write($sessionId, $data);
        } else {
            // Laravel's insert already falls back to update if another request writes this ID first.
            $this->performInsert($sessionId, $this->getDefaultPayload($data));
            $this->exists = true;
        }
        $this->measure('write', $started);

        return true;
    }

    public function gc($lifetime): int
    {
        $started = hrtime(true);
        $deleted = parent::gc($lifetime);
        $this->measure('gc', $started);

        return $deleted;
    }

    private function measure(string $phase, int $started): void
    {
        $request = $this->container?->bound('request') ? $this->container->make('request') : null;
        if ($request instanceof Request && $request->attributes->has('portal_auth_timing')) {
            $request->attributes->set('portal_db_session_'.$phase.'_ms', (hrtime(true) - $started) / 1_000_000);
        }
    }
}
