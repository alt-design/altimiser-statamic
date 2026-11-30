<?php

namespace AltDesign\Altimiser\Tests\Panel;

/**
 * A site that keeps its connections in the database. The store is chosen
 * through config here because Statamic's eloquent users need a users table and
 * Statamic's own migrations, none of which is what is being tested.
 */
abstract class DatabaseConnectionsTestCase extends PanelTestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('altimiser.connections.store', 'database');
    }
}
