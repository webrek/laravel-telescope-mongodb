<?php

namespace TelescopeMongoDB\Driver\Tests;

use Illuminate\Support\Facades\DB;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use MongoDB\Database;
use TelescopeMongoDB\Driver\Storage\MongoDbEntriesRepository;

abstract class MongoIntegrationTestCase extends TestCase
{
    protected Database $database;

    /** @var list<Database> */
    protected array $extraDatabases = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        // Exercise the repository/commands without recording the fixtures' own SQL.
        $app['config']->set('telescope.enabled', false);
        $app['config']->set('telescope-mongodb.indexes.auto_create', true);
        $app['config']->set('telescope-mongodb.indexes.ttl_seconds', null);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessMongoAvailable();
        MongoDbEntriesRepository::clearIndexGuard();
        $this->database = DB::connection('mongodb')->getDatabase();
        foreach (['telescope_entries', 'telescope_monitoring', 'other_entries', 'other_monitoring'] as $name) {
            $this->database->dropCollection($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->extraDatabases as $database) {
            $database->drop();
        }

        MongoDbEntriesRepository::clearIndexGuard();
        parent::tearDown();
    }

    protected function entry(string $uri = '/fixture'): IncomingEntry
    {
        $entry = IncomingEntry::make(['uri' => $uri]);
        $entry->type = EntryType::REQUEST;

        return $entry;
    }

    protected function exception(string $message, string $family = 'fixture-family'): IncomingEntry
    {
        return new class($message, $family) extends IncomingEntry
        {
            public function __construct(string $message, private string $family)
            {
                parent::__construct(['class' => 'FixtureException', 'message' => $message]);
                $this->type = EntryType::EXCEPTION;
            }

            public function isException(): bool
            {
                return true;
            }

            public function familyHash(): string
            {
                return $this->family;
            }
        };
    }
}
