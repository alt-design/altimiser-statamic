<?php

namespace AltDesign\Altimiser\Console;

use AltDesign\Altimiser\Connections\ConnectionStore;
use Illuminate\Console\Command;

/**
 * Moves connections made before a site's users went into the database across
 * from storage/app/altimiser/connections.json, so nobody has to reconnect.
 */
class ImportConnections extends Command
{
    protected $signature = 'altimiser:import-connections';

    protected $description = 'Copy Altimiser connections from the storage file into the database table';

    public function handle(ConnectionStore $store): int
    {
        if (! $store->usesDatabase()) {
            $this->error('This site keeps its connections in the file, so there is nothing to import into.');

            return self::FAILURE;
        }

        if (! $store->databaseTableExists()) {
            $this->error('The altimiser_connections table does not exist. Run php artisan migrate first.');

            return self::FAILURE;
        }

        if (! is_file($store->path())) {
            $this->info('No connections file at '.$store->path().', so there is nothing to import.');

            return self::SUCCESS;
        }

        $counts = $store->importFile();

        $this->info("Imported {$counts['imported']}, already in the table {$counts['existing']}, expired or unreadable {$counts['dropped']}. The file was left in place.");

        return self::SUCCESS;
    }
}
