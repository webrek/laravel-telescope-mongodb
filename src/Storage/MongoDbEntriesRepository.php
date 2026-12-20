<?php

namespace TelescopeMongoDB\Driver\Storage;

use DateTimeInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Telescope\Contracts\ClearableRepository;
use Laravel\Telescope\Contracts\EntriesRepository as Contract;
use Laravel\Telescope\Contracts\PrunableRepository;
use Laravel\Telescope\Contracts\TerminableRepository;
use Laravel\Telescope\EntryResult;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\EntryUpdate;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Storage\EntryQueryOptions;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection as MongoCollection;
use MongoDB\Database;
use MongoDB\Driver\Exception\InvalidArgumentException as MongoInvalidArgumentException;
use MongoDB\Driver\Manager;
use MongoDB\Driver\WriteConcern;

class MongoDbEntriesRepository implements ClearableRepository, Contract, PrunableRepository, TerminableRepository
{
    protected const ARRAY_TYPE_MAP = [
        'typeMap' => [
            'root' => 'array',
            'document' => 'array',
            'array' => 'array',
        ],
    ];

    protected array $monitoredTags = [];

    protected bool $monitoredTagsLoaded = false;

    /**
     * Latest index configuration attempted for each database/entry collection.
     * Workers may serve more than one database in the same process.
     *
     * @var \WeakMap<Manager, array<string, array{ttl: int|null, monitoring: array<string, true>}>>|null
     */
    protected static ?\WeakMap $indexesEnsured = null;

    public function __construct(
        protected string $connection,
        protected string $entriesCollection,
        protected string $monitoringCollection,
    ) {}

    public function find($id): EntryResult
    {
        $document = $this->entries()->findOne(
            ['uuid' => (string) $id],
            self::ARRAY_TYPE_MAP,
        );

        if ($document === null) {
            throw new ModelNotFoundException(sprintf('No telescope entry found for uuid [%s].', $id));
        }

        return $this->toEntryResult($document);
    }

    /**
     * @return Collection<int, EntryResult>
     */
    public function get($type, EntryQueryOptions $options)
    {
        $filter = $this->buildFilter($type, $options);

        $cursor = $this->entries()->find($filter, array_merge(self::ARRAY_TYPE_MAP, [
            'sort' => ['_id' => -1],
            'limit' => max(1, $options->limit),
        ]));

        return Collection::make(iterator_to_array($cursor, false))
            ->map(fn (array $document) => $this->toEntryResult($document))
            ->values();
    }

    /**
     * @param  Collection<int, IncomingEntry>  $entries
     */
    public function store(Collection $entries): void
    {
        if ($entries->isEmpty()) {
            return;
        }

        $this->ensureIndexes();

        [$exceptions, $standard] = $entries->partition(fn (IncomingEntry $entry) => $entry->isException());

        $this->storeExceptions(Collection::make($exceptions));

        $standard = Collection::make($standard);

        if ($standard->isEmpty()) {
            return;
        }

        $standard->chunk($this->chunkSize('store'))->each(function (Collection $chunk): void {
            $this->entries()->insertMany(
                $chunk->map(fn (IncomingEntry $entry) => $this->toDocument($entry))->values()->all(),
            );
        });
    }

    /**
     * @param  Collection<int, EntryUpdate>  $updates
     * @return Collection<int, EntryUpdate>|null
     */
    public function update(Collection $updates): ?Collection
    {
        /** @var Collection<int, EntryUpdate> $failed */
        $failed = Collection::make();

        foreach ($updates as $update) {
            /** @var EntryUpdate $update */
            $set = [];

            foreach ($update->changes as $key => $value) {
                $set['content.' . $key] = $value;
            }

            $operations = $set === [] ? [] : ['$set' => $set];

            if (! empty($update->tags)) {
                $operations['$addToSet'] = [
                    'tags' => ['$each' => array_values(array_unique($update->tags))],
                ];
            }

            if ($operations === []) {
                continue;
            }

            $result = $this->entries()->findOneAndUpdate(
                ['uuid' => $update->uuid, 'type' => $update->type],
                $operations,
                ['projection' => ['_id' => 1]],
            );

            if ($result === null) {
                $failed->push($update);
            }
        }

        return $failed->isEmpty() ? null : $failed;
    }

    public function loadMonitoredTags(): void
    {
        $cursor = $this->monitoringStore()->find([], self::ARRAY_TYPE_MAP);

        $this->monitoredTags = Collection::make(iterator_to_array($cursor, false))
            ->pluck('tag')
            ->filter()
            ->values()
            ->all();

        $this->monitoredTagsLoaded = true;
    }

    public function isMonitoring(array $tags): bool
    {
        if (! $this->monitoredTagsLoaded) {
            $this->loadMonitoredTags();
        }

        return count(array_intersect($tags, $this->monitoredTags)) > 0;
    }

    public function monitoring(): array
    {
        return Collection::make(iterator_to_array(
            $this->monitoringStore()->find([], self::ARRAY_TYPE_MAP),
            false,
        ))->pluck('tag')->values()->all();
    }

    public function monitor(array $tags): void
    {
        $this->ensureIndexes();

        $tags = array_values(array_unique($tags));

        if ($tags === []) {
            return;
        }

        $this->monitoringStore()->bulkWrite(array_map(
            fn (string $tag): array => ['updateOne' => [
                ['tag' => $tag],
                ['$setOnInsert' => ['tag' => $tag]],
                ['upsert' => true],
            ]],
            $tags,
        ));

        $this->monitoredTagsLoaded = false;
    }

    public function stopMonitoring(array $tags): void
    {
        $this->monitoringStore()->deleteMany(['tag' => ['$in' => array_values($tags)]]);

        $this->monitoredTagsLoaded = false;
    }

    public function clear(): void
    {
        $this->entries()->deleteMany([]);
        $this->monitoringStore()->deleteMany([]);
        $this->terminate();
    }

    public function prune(DateTimeInterface $before, $keepExceptions = false): int
    {
        $filter = [
            'created_at' => ['$lt' => new UTCDateTime((int) ($before->getTimestamp() * 1000))],
        ];

        if ($keepExceptions) {
            $filter['type'] = ['$ne' => EntryType::EXCEPTION];
        }

        $totalDeleted = 0;
        $chunkSize = $this->chunkSize('prune');

        do {
            $cursor = $this->entries()->find($filter, array_merge(self::ARRAY_TYPE_MAP, [
                'projection' => ['_id' => 1],
                'limit' => $chunkSize,
            ]));

            $ids = [];

            foreach ($cursor as $document) {
                $ids[] = $document['_id'];
            }

            if ($ids === []) {
                break;
            }

            $result = $this->entries()->deleteMany(['_id' => ['$in' => $ids]]);
            $totalDeleted += $result->getDeletedCount();
        } while (count($ids) === $chunkSize);

        return $totalDeleted;
    }

    public function terminate(): void
    {
        $this->monitoredTags = [];
        $this->monitoredTagsLoaded = false;
    }

    protected function buildFilter(?string $type, EntryQueryOptions $options): array
    {
        $filter = [];

        if ($type !== null) {
            $filter['type'] = $type;
        }

        if ($options->batchId) {
            $filter['batch_id'] = $options->batchId;
        }

        if (! empty($options->uuids)) {
            $filter['uuid'] = ['$in' => array_values($options->uuids)];
        }

        if ($options->familyHash) {
            $filter['family_hash'] = $options->familyHash;
        }

        if (! $options->familyHash && ! $options->batchId && empty($options->uuids)) {
            $filter['should_display_on_index'] = true;
        }

        if ($options->tag) {
            $filter['tags'] = $options->tag;
        }

        if ($options->beforeSequence) {
            try {
                $filter['_id'] = ['$lt' => new ObjectId((string) $options->beforeSequence)];
            } catch (MongoInvalidArgumentException) {
                $filter['_id'] = ['$lt' => $options->beforeSequence];
            }
        }

        return $filter;
    }

    /**
     * @param  Collection<int, IncomingEntry>  $exceptions
     */
    protected function storeExceptions(Collection $exceptions): void
    {
        if ($exceptions->isEmpty()) {
            return;
        }

        $hashes = $exceptions->map(fn (IncomingEntry $entry) => $entry->familyHash())
            ->filter()->unique()->values()->all();
        $counts = $this->countExistingExceptionsByFamily($hashes);

        $documents = $exceptions->map(function (IncomingEntry $entry) use (&$counts): array {
            $document = $this->toDocument($entry);
            $hash = $entry->familyHash();
            $document['content']['occurrences'] = $hash ? ($counts[$hash] = ($counts[$hash] ?? 0) + 1) : 1;

            return $document;
        });

        // Insert first. A late writer must never re-activate an older entry
        // after another writer has already hidden it.
        $this->entries()->bulkWrite($documents->map(
            fn (array $document): array => ['insertOne' => [$document]],
        )->values()->all());

        $this->reconcileExceptionFamilies($hashes);
    }

    /**
     * Reconcile visible representatives after inserts. Cleanup only hides
     * older entries; it never makes a previously hidden entry visible again.
     * Concurrent writers converge on the greatest ObjectId in each family.
     *
     * @param  array<int, string>  $hashes
     */
    protected function reconcileExceptionFamilies(array $hashes): void
    {
        if ($hashes === []) {
            return;
        }

        $families = $this->entries()->aggregate([
            ['$match' => ['type' => EntryType::EXCEPTION, 'family_hash' => ['$in' => $hashes]]],
            ['$group' => [
                '_id' => '$family_hash',
                'latest' => ['$max' => '$_id'],
                'occurrences' => ['$sum' => 1],
            ]],
        ], self::ARRAY_TYPE_MAP);

        $operations = [];

        foreach ($families as $family) {
            $operations[] = ['updateMany' => [
                ['type' => EntryType::EXCEPTION, 'family_hash' => $family['_id'], '_id' => ['$lt' => $family['latest']]],
                ['$set' => ['should_display_on_index' => false]],
            ]];
            $operations[] = ['updateOne' => [
                ['_id' => $family['latest']],
                ['$max' => ['content.occurrences' => (int) $family['occurrences']]],
            ]];
        }

        if ($operations !== []) {
            $this->entries()->bulkWrite($operations);
        }
    }

    /**
     * @param  array<int, string>  $hashes
     * @return array<string, int>
     */
    protected function countExistingExceptionsByFamily(array $hashes): array
    {
        if ($hashes === []) {
            return [];
        }

        $counts = [];
        $cursor = $this->entries()->aggregate([
            ['$match' => ['type' => EntryType::EXCEPTION, 'family_hash' => ['$in' => $hashes]]],
            ['$group' => ['_id' => '$family_hash', 'n' => ['$sum' => 1]]],
        ], self::ARRAY_TYPE_MAP);

        foreach ($cursor as $row) {
            $counts[(string) $row['_id']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>
     */
    protected function toDocument(IncomingEntry $entry): array
    {
        $recordedAt = $entry->recordedAt;

        if (! $recordedAt instanceof Carbon) {
            $recordedAt = Carbon::parse($recordedAt);
        }

        return [
            '_id' => new ObjectId,
            'uuid' => (string) $entry->uuid,
            'batch_id' => $entry->batchId,
            'family_hash' => $entry->familyHash(),
            'should_display_on_index' => true,
            'type' => $entry->type,
            'content' => $entry->content,
            'tags' => array_values(array_unique($entry->tags)),
            'created_at' => new UTCDateTime((int) ($recordedAt->getTimestamp() * 1000)),
        ];
    }

    protected function toEntryResult(array $document): EntryResult
    {
        $sequence = isset($document['_id']) ? (string) $document['_id'] : null;
        $createdAt = $document['created_at'] ?? null;

        if ($createdAt instanceof UTCDateTime) {
            $createdAt = Carbon::instance($createdAt->toDateTime());
        } elseif (is_string($createdAt)) {
            $createdAt = Carbon::parse($createdAt);
        }

        return new EntryResult(
            (string) ($document['uuid'] ?? ''),
            $sequence,
            (string) ($document['batch_id'] ?? ''),
            (string) ($document['type'] ?? ''),
            $document['family_hash'] ?? null,
            (array) ($document['content'] ?? []),
            $createdAt,
            array_values((array) ($document['tags'] ?? [])),
        );
    }

    /**
     * Lazily create the driver's indexes on the first write.
     *
     * Runs per database/collection and on TTL changes when auto_create is enabled. Any
     * failure is swallowed: index maintenance must never break a Telescope
     * write, and the doctor/sync-indexes commands surface and repair gaps.
     */
    protected function ensureIndexes(): void
    {
        if (! (bool) config('telescope-mongodb.indexes.auto_create', true)) {
            return;
        }

        try {
            $database = $this->mongoDatabase();
            $ttl = $this->ttlSeconds();
            static::$indexesEnsured ??= new \WeakMap;
            $manager = $database->getManager();
            $scopes = static::$indexesEnsured[$manager] ?? [];
            $scope = serialize([
                $database->getDatabaseName(),
                $this->entriesCollection,
            ]);

            $previous = $scopes[$scope] ?? null;

            if ($previous !== null && $previous['ttl'] === $ttl
                && isset($previous['monitoring'][$this->monitoringCollection])) {
                return;
            }

            // Avoid retrying a failed index operation on every write in the
            // same scope. Other databases, collections and TTLs remain eligible.
            $monitoring = $previous['monitoring'] ?? [];
            $monitoring[$this->monitoringCollection] = true;
            $scopes[$scope] = ['ttl' => $ttl, 'monitoring' => $monitoring];
            static::$indexesEnsured[$manager] = $scopes;
            IndexManager::ensure($database, $this->entriesCollection, $this->monitoringCollection, $ttl);
        } catch (\Throwable) {
            // Index failures must not prevent Telescope from writing entries.
        }
    }

    protected function ttlSeconds(): ?int
    {
        $ttl = config('telescope-mongodb.indexes.ttl_seconds');

        return (is_numeric($ttl) && (int) $ttl > 0) ? (int) $ttl : null;
    }

    /**
     * Reset the per-process index guard. Intended for tests.
     */
    public static function clearIndexGuard(): void
    {
        static::$indexesEnsured = null;
    }

    protected function entries(): MongoCollection
    {
        return $this->mongoDatabase()->selectCollection(
            $this->entriesCollection,
            $this->collectionOptions(),
        );
    }

    protected function monitoringStore(): MongoCollection
    {
        return $this->mongoDatabase()->selectCollection(
            $this->monitoringCollection,
            $this->collectionOptions(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function collectionOptions(): array
    {
        $writeConcern = $this->writeConcern();

        return $writeConcern === null ? [] : ['writeConcern' => $writeConcern];
    }

    protected function writeConcern(): ?WriteConcern
    {
        $config = config('telescope-mongodb.write_concern');

        if (! is_array($config)) {
            return null;
        }

        $w = $config['w'] ?? 1;
        $timeout = (int) ($config['timeout_ms'] ?? 1000);
        $journal = (bool) ($config['journal'] ?? false);

        if (is_string($w) && ctype_digit($w)) {
            $w = (int) $w;
        }

        return new WriteConcern($w, $timeout, $journal);
    }

    protected function mongoDatabase(): Database
    {
        $connection = DB::connection($this->connection);

        if (method_exists($connection, 'getDatabase')) {
            return $connection->getDatabase();
        }

        if (method_exists($connection, 'getMongoDB')) {
            return $connection->getMongoDB();
        }

        throw new \RuntimeException(sprintf(
            'Connection [%s] is not a MongoDB connection. Install mongodb/laravel-mongodb and configure the connection.',
            $this->connection,
        ));
    }

    protected function chunkSize(string $key): int
    {
        $value = config("telescope-mongodb.chunk.$key", $key === 'prune' ? 5000 : 1000);

        return max(1, (int) $value);
    }
}
