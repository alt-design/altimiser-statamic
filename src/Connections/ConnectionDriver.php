<?php

namespace AltDesign\Altimiser\Connections;

use Statamic\Auth\Eloquent\UserRepository as EloquentUsers;
use Statamic\Contracts\Auth\UserRepository;
use Throwable;

/**
 * Where connections are kept, which follows where the site keeps its users.
 *
 * The repository Statamic has bound is asked, not the config value it was built
 * from, so a site that swaps in its own repository class is judged by what it
 * actually runs. A repository that extends Statamic's eloquent one counts.
 * altimiser.connections.store overrides it with "file" or "database".
 */
class ConnectionDriver
{
    public function usesDatabase(): bool
    {
        return match (config('altimiser.connections.store', 'auto')) {
            'database' => true,
            'file' => false,
            default => $this->usersAreInDatabase(),
        };
    }

    private function usersAreInDatabase(): bool
    {
        try {
            return app(UserRepository::class) instanceof EloquentUsers;
        } catch (Throwable) {
            return false;
        }
    }
}
