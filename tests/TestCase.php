<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    /** The last test that ran, so a leak found at the start of the next one can name who left it. */
    private static string $previous = 'none';

    protected function setUp(): void
    {
        $this->refuseToWipeANonTestPostgresDatabase();

        parent::setUp();

        \App\Support\DemoDietaryDataset::flush();
        $this->assertNothingWasLeftBehind();
        $this->restartPostgresIdCounters();
    }

    protected function tearDown(): void
    {
        // The app calls set_time_limit(120) when it embeds destinations; PHP then kills the whole run 120 seconds later. Resetting
        // it after every test lets the full suite run to the end without disabling that function.
        @set_time_limit(0);
        self::$previous = static::class.'::'.$this->name();

        // PHPUnit can retain old application objects until a later garbage-collection pass. Close their PostgreSQL
        // sockets after RefreshDatabase has rolled back, so a full run also fits a small server's connection limit.
        $connections = $this->app?->bound('db') ? $this->app->make('db')->getConnections() : [];
        parent::tearDown();
        foreach ($connections as $connection) {
            if ($connection->getDriverName() === 'pgsql') {
                $connection->disconnect();
            }
        }
    }

    /**
     * SQLite numbers rows from 1 in every test, because rolling back undoes its counters. PostgreSQL never rolls a sequence back,
     * so ids keep climbing from test to test, and anything that breaks a tie by id (a hash of the id, a first-created-wins rule)
     * then orders differently depending on which tests ran before. Starting the counters again, just above the ids already there, gives both engines the same ids.
     */
    private function restartPostgresIdCounters(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        // Just above the highest id already there, because a migration seeds a few tables (the postcard slides).
        DB::unprepared(<<<'SQL'
            do $$
            declare t record;
            begin
                for t in select table_name from information_schema.columns
                         where table_schema = current_schema() and column_name = 'id' and table_name <> 'migrations'
                           and data_type in ('integer', 'bigint', 'smallint')
                loop
                    execute format('select setval(pg_get_serial_sequence(%L, %L), coalesce((select max(id) from %I), 0) + 1, false)',
                        quote_ident(t.table_name), 'id', t.table_name);
                end loop;
            end $$;
            SQL);
    }

    /**
     * Every test starts on an empty database: RefreshDatabase rolls each one back. When rows are already there, an earlier test
     * committed them (a second connection, a nested rebuild of the application) and would corrupt this one, so say who left them.
     */
    private function assertNothingWasLeftBehind(): void
    {
        if (! in_array(RefreshDatabase::class, class_uses_recursive($this), true)) {
            return;
        }

        foreach (['regions', 'destinations', 'users'] as $table) {
            $left = DB::table($table)->count();

            if ($left > 0) {
                $this->fail("{$left} row(s) in `{$table}` were left behind before this test started. Last test to finish: ".self::$previous.' (it committed outside the test transaction).');
            }
        }
    }

    /**
     * RefreshDatabase empties the database it runs on. On PostgreSQL (phpunit.pgsql.xml) that must be a database made for
     * tests, never the one the app really uses, so a name without "test" or "scratch" stops the run before anything is wiped.
     */
    private function refuseToWipeANonTestPostgresDatabase(): void
    {
        $connection = $_ENV['DB_CONNECTION'] ?? getenv('DB_CONNECTION') ?: '';
        $database = (string) ($_ENV['DB_DATABASE'] ?? getenv('DB_DATABASE') ?: '');

        if ($connection === 'pgsql' && ! preg_match('/test|scratch/i', $database)) {
            throw new \RuntimeException("Refusing to run the tests on PostgreSQL database \"{$database}\": RefreshDatabase would empty it. Use a database whose name contains \"test\" or \"scratch\".");
        }
    }
}
