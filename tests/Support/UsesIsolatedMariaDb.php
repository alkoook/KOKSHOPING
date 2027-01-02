<?php

namespace Tests\Support;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use RuntimeException;

trait UsesIsolatedMariaDb
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginVerifiedDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        $connection = $this->app->make('db')->connection();
        $database = (string) $connection->getDatabaseName();
        if (! $this->app->environment('testing') || $this->app->configurationIsCached()
            || $connection->getDriverName() !== 'mysql' || $connection->getConfig('host') !== '127.0.0.1'
            || (string) $connection->getConfig('port') !== '23316' || $connection->getConfig('url')
            || ! preg_match('/^kokilo_(final|workflow)_test_[a-f0-9]{8}$/', $database)
            || in_array($connection->getConfig('username'), ['', 'root'], true)) {
            throw new RuntimeException('Transactional test database safety verification failed.');
        }
        $identity = $connection->selectOne('SELECT DATABASE() selected_database, CURRENT_USER() selected_user, @@datadir data_directory');
        if ($identity->selected_database !== $database
            || ! str_starts_with($identity->selected_user, $connection->getConfig('username').'@')
            || ! str_contains(str_replace('\\', '/', $identity->data_directory), '/Temp/kokilo-dual-')) {
            throw new RuntimeException('Transactional tests require the isolated temporary MariaDB instance.');
        }
        foreach ($connection->select('SHOW GRANTS') as $grant) {
            $sql = (string) array_values((array) $grant)[0];
            if (! str_starts_with($sql, 'GRANT USAGE ON *.*') && ! str_contains($sql, ' ON `'.$database.'`.* TO ')) {
                throw new RuntimeException('The test database account has unexpected privileges.');
            }
        }
        if (! $connection->getSchemaBuilder()->hasTable('sales_invoice_discount_allocations')) {
            throw new RuntimeException('Apply normal migrations to a new isolated schema before running these tests.');
        }

        $this->beginVerifiedDatabaseTransaction();
    }
}
