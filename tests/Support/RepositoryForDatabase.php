<?php

namespace TelescopeMongoDB\Driver\Tests\Support;

use MongoDB\Collection;
use MongoDB\Database;
use TelescopeMongoDB\Driver\Storage\MongoDbEntriesRepository;

class RepositoryForDatabase extends MongoDbEntriesRepository
{
    public function __construct(
        private Database $database,
        string $entries = 'telescope_entries',
        string $monitoring = 'telescope_monitoring',
        private ?Collection $entriesOverride = null,
        private ?Collection $monitoringOverride = null,
    ) {
        parent::__construct('mongodb', $entries, $monitoring);
    }

    protected function mongoDatabase(): Database
    {
        return $this->database;
    }

    protected function entries(): Collection
    {
        return $this->entriesOverride ?? parent::entries();
    }

    protected function monitoringStore(): Collection
    {
        return $this->monitoringOverride ?? parent::monitoringStore();
    }
}
