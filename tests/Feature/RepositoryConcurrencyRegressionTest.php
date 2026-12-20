<?php

namespace TelescopeMongoDB\Driver\Tests\Feature;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use MongoDB\Collection as MongoCollection;
use MongoDB\Database;
use TelescopeMongoDB\Driver\Tests\MongoIntegrationTestCase;
use TelescopeMongoDB\Driver\Tests\Support\InterleavingCollection;
use TelescopeMongoDB\Driver\Tests\Support\RepositoryForDatabase;

class RepositoryConcurrencyRegressionTest extends MongoIntegrationTestCase
{
    public function test_index_guard_covers_two_databases_using_the_same_manager(): void
    {
        $other = new Database($this->database->getManager(), $this->database->getDatabaseName() . '_' . strtolower(Str::random(8)));
        $this->extraDatabases[] = $other;

        foreach ([$this->database, $other] as $database) {
            $repository = new RepositoryForDatabase($database);
            $repository->store(Collection::make([$this->entry()]));
            $this->assertContains('uuid_unique', $this->indexNames($database->selectCollection('telescope_entries')));
            $this->assertContains('tag_unique', $this->indexNames($database->selectCollection('telescope_monitoring')));
        }
    }

    public function test_index_guard_covers_distinct_collections_in_one_database(): void
    {
        (new RepositoryForDatabase($this->database))->store(Collection::make([$this->entry()]));
        (new RepositoryForDatabase($this->database, 'other_entries', 'other_monitoring'))
            ->store(Collection::make([$this->entry()]));

        $this->assertContains('uuid_unique', $this->indexNames($this->database->selectCollection('other_entries')));
        $this->assertContains('tag_unique', $this->indexNames($this->database->selectCollection('other_monitoring')));
    }

    public function test_disabling_auto_creation_does_not_mark_the_scope_as_done(): void
    {
        $repository = new RepositoryForDatabase($this->database);
        config(['telescope-mongodb.indexes.auto_create' => false]);
        $repository->store(Collection::make([$this->entry()]));
        $this->assertNotContains('uuid_unique', $this->indexNames($this->database->selectCollection('telescope_entries')));

        config(['telescope-mongodb.indexes.auto_create' => true]);
        $repository->store(Collection::make([$this->entry()]));
        $this->assertContains('uuid_unique', $this->indexNames($this->database->selectCollection('telescope_entries')));
    }

    public function test_ttl_changes_are_applied_even_when_returning_to_an_earlier_value(): void
    {
        $repository = new RepositoryForDatabase($this->database);
        foreach ([60, 120, 60, null] as $ttl) {
            config(['telescope-mongodb.indexes.ttl_seconds' => $ttl]);
            $repository->store(Collection::make([$this->entry()]));
            $createdAt = $this->createdAtIndex($this->database->selectCollection('telescope_entries'));
            $this->assertSame($ttl, isset($createdAt['expireAfterSeconds']) ? (int) $createdAt['expireAfterSeconds'] : null);
        }
    }

    public function test_a_new_monitoring_collection_does_not_restore_a_stale_ttl_guard(): void
    {
        $first = new RepositoryForDatabase($this->database);
        $second = new RepositoryForDatabase($this->database, monitoring: 'other_monitoring');
        config(['telescope-mongodb.indexes.ttl_seconds' => 60]);
        $first->monitor(['first']);
        config(['telescope-mongodb.indexes.ttl_seconds' => 120]);
        $second->monitor(['second']);
        config(['telescope-mongodb.indexes.ttl_seconds' => 60]);
        $first->monitor(['third']);

        $this->assertContains('tag_unique', $this->indexNames($this->database->selectCollection('other_monitoring')));
        $this->assertSame(60, (int) $this->createdAtIndex($this->database->selectCollection('telescope_entries'))['expireAfterSeconds']);
    }

    public function test_clear_invalidates_already_loaded_monitoring_tags(): void
    {
        $repository = new RepositoryForDatabase($this->database);
        $repository->monitor(['watched']);
        $this->assertTrue($repository->isMonitoring(['watched']));

        $repository->clear();

        $this->assertFalse($repository->isMonitoring(['watched']));
        $this->assertSame([], $repository->monitoring());
    }

    public function test_repeated_and_interleaved_monitoring_upserts_do_not_duplicate_tags(): void
    {
        $collection = new InterleavingCollection($this->database->getManager(), $this->database->getDatabaseName(), 'telescope_monitoring');
        $competitor = new RepositoryForDatabase($this->database);
        $interleaved = false;
        $collection->afterFirstOperation = function () use ($competitor, &$interleaved): void {
            $interleaved = true;
            $competitor->monitor(['one', 'two']);
        };
        $repository = new RepositoryForDatabase($this->database, monitoringOverride: $collection);

        $repository->monitor(['one', 'two', 'one']);
        $repository->monitor(['one', 'two']);

        $this->assertTrue($interleaved);
        $this->assertSame(2, $collection->countDocuments());
        $this->assertEqualsCanonicalizing(['one', 'two'], $repository->monitoring());
    }

    public function test_interleaved_exception_batches_converge_to_one_visible_representative(): void
    {
        $collection = new InterleavingCollection($this->database->getManager(), $this->database->getDatabaseName(), 'telescope_entries');
        $competitor = new RepositoryForDatabase($this->database);
        $interleaved = false;
        $other = $this->exception('competing writer');
        $collection->afterFirstOperation = function () use ($competitor, $other, &$interleaved): void {
            $interleaved = true;
            $competitor->store(Collection::make([$other]));
        };
        $repository = new RepositoryForDatabase($this->database, entriesOverride: $collection);

        $repository->store(Collection::make([$this->exception('first'), $this->exception('second')]));

        $visible = $repository->get(EntryType::EXCEPTION, new EntryQueryOptions);
        $family = $repository->get(EntryType::EXCEPTION, (new EntryQueryOptions)->familyHash('fixture-family'));
        $this->assertTrue($interleaved);
        $this->assertCount(3, $family);
        $this->assertCount(1, $visible);
        $this->assertSame(3, $visible->first()->content['occurrences']);
        $this->assertSame($family->first()->id, $visible->first()->id);
    }

    /** @return list<string> */
    private function indexNames(MongoCollection $collection): array
    {
        $names = [];
        foreach ($collection->listIndexes() as $index) {
            $names[] = $index->getName();
        }

        return $names;
    }

    private function createdAtIndex(MongoCollection $collection): array
    {
        foreach ($collection->listIndexes() as $index) {
            $info = $index->__debugInfo();
            if (($info['key'] ?? null) === ['created_at' => 1]) {
                return $info;
            }
        }

        $this->fail('The created_at index is missing.');
    }
}
