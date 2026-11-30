<?php

namespace AltDesign\Altimiser\Connections;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The database side of ConnectionStore: one row per user holding the entry the
 * store has already encrypted, so nothing here ever sees a token.
 */
class DatabaseConnections
{
    public const TABLE = 'altimiser_connections';

    private ?bool $tableExists = null;

    public function exists(): bool
    {
        return $this->tableExists ??= Schema::hasTable(self::TABLE);
    }

    public function find(string $userId): ?string
    {
        if (! $this->exists()) {
            return null;
        }

        $payload = DB::table(self::TABLE)->where('user_id', $userId)->value('payload');

        return is_string($payload) ? $payload : null;
    }

    /**
     * @throws ConnectionFailed
     */
    public function put(string $userId, string $encrypted, ?string $expiresAt): void
    {
        if (! $this->exists()) {
            throw new ConnectionFailed('The Altimiser connections table is missing. Run php artisan migrate.');
        }

        DB::table(self::TABLE)->where('expires_at', '<', now())->delete();

        DB::table(self::TABLE)->upsert(
            [[
                'user_id' => $userId,
                'payload' => $encrypted,
                'expires_at' => $expiresAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]],
            ['user_id'],
            ['payload', 'expires_at', 'updated_at'],
        );
    }

    public function forget(string $userId): void
    {
        if ($this->exists()) {
            DB::table(self::TABLE)->where('user_id', $userId)->delete();
        }
    }

    /** Keeps what is already there: a row written here since the file was last written is newer. */
    public function putIfAbsent(string $userId, string $encrypted, ?string $expiresAt): bool
    {
        return DB::table(self::TABLE)->insertOrIgnore([
            'user_id' => $userId,
            'payload' => $encrypted,
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]) > 0;
    }
}
