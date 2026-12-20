<?php

namespace TelescopeMongoDB\Driver\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Telescope\EntryType;
use MongoDB\BSON\UTCDateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use TelescopeMongoDB\Driver\Tests\MongoIntegrationTestCase;

class SqlMigrationRegressionTest extends MongoIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.source' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        Schema::connection('source')->create('telescope_entries', function (Blueprint $table): void {
            $table->bigIncrements('sequence');
            $table->string('uuid')->unique();
            $table->string('batch_id')->nullable();
            $table->string('family_hash')->nullable();
            $table->boolean('should_display_on_index')->default(true);
            $table->string('type');
            $table->text('content')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::connection('source')->create('telescope_entries_tags', function (Blueprint $table): void {
            $table->string('entry_uuid');
            $table->string('tag');
        });
        Schema::connection('source')->create('telescope_monitoring', function (Blueprint $table): void {
            $table->string('tag')->primary();
        });
    }

    public function test_import_can_resume_and_repeat_without_overwriting_existing_entries(): void
    {
        $existing = (string) Str::uuid();
        $new = (string) Str::uuid();
        $this->database->selectCollection('telescope_entries')->insertOne($this->destination($existing, '/preserved'));
        $this->database->selectCollection('telescope_monitoring')->insertOne(['tag' => 'watched']);
        $this->source($existing, '/source-value');
        $this->source($new, '/new');
        DB::connection('source')->table('telescope_monitoring')->insert([['tag' => 'watched'], ['tag' => 'new-tag']]);

        $this->artisan('telescope-mongodb:migrate-from-sql', ['--from' => 'source', '--chunk' => 1])->assertSuccessful();
        $this->artisan('telescope-mongodb:migrate-from-sql', ['--from' => 'source', '--chunk' => 1])->assertSuccessful();

        $entries = $this->database->selectCollection('telescope_entries');
        $this->assertSame(2, $entries->countDocuments());
        $this->assertSame('/preserved', $entries->findOne(['uuid' => $existing])['content']['uri']);
        $this->assertSame('/new', $entries->findOne(['uuid' => $new])['content']['uri']);
        $this->assertSame(['fixture'], $entries->findOne(['uuid' => $new], [
            'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
        ])['tags']);
        $this->assertSame(2, $this->database->selectCollection('telescope_monitoring')->countDocuments());

        $this->source((string) Str::uuid(), '/after-partial-import');
        $this->artisan('telescope-mongodb:migrate-from-sql', ['--from' => 'source', '--chunk' => 1])->assertSuccessful();
        $this->assertSame(3, $entries->countDocuments());
        $this->assertSame('/preserved', $entries->findOne(['uuid' => $existing])['content']['uri']);
    }

    public function test_dry_run_with_truncate_changes_neither_documents_nor_indexes(): void
    {
        $entries = $this->database->selectCollection('telescope_entries');
        $existing = (string) Str::uuid();
        $entries->insertOne($this->destination($existing, '/preserved'));
        $this->database->selectCollection('telescope_monitoring')->insertOne(['tag' => 'preserved']);
        $indexesBefore = iterator_to_array($entries->listIndexes());
        $this->source((string) Str::uuid(), '/new');

        $this->artisan('telescope-mongodb:migrate-from-sql', ['--from' => 'source', '--dry-run' => true, '--truncate' => true])
            ->expectsOutputToContain('Dry run: would process 1 entries')
            ->assertSuccessful();

        $this->assertSame(1, $entries->countDocuments());
        $this->assertSame('/preserved', $entries->findOne(['uuid' => $existing])['content']['uri']);
        $this->assertSame(1, $this->database->selectCollection('telescope_monitoring')->countDocuments());
        $this->assertEquals($indexesBefore, iterator_to_array($entries->listIndexes()));
    }

    public static function missingTables(): array
    {
        return [['telescope_entries'], ['telescope_entries_tags']];
    }

    #[DataProvider('missingTables')]
    public function test_missing_source_tables_are_detected_before_truncation(string $missing): void
    {
        Schema::connection('source')->drop($missing);
        $entries = $this->database->selectCollection('telescope_entries');
        $entries->insertOne($this->destination((string) Str::uuid(), '/preserved'));
        $this->database->selectCollection('telescope_monitoring')->insertOne(['tag' => 'preserved']);

        $this->artisan('telescope-mongodb:migrate-from-sql', ['--from' => 'source', '--truncate' => true])
            ->expectsOutputToContain('No destination data was changed.')
            ->assertFailed();

        $this->assertSame(1, $entries->countDocuments());
        $this->assertSame(1, $this->database->selectCollection('telescope_monitoring')->countDocuments());
    }

    private function source(string $uuid, string $uri): void
    {
        DB::connection('source')->table('telescope_entries')->insert([
            'uuid' => $uuid, 'type' => EntryType::REQUEST, 'content' => json_encode(['uri' => $uri]), 'created_at' => now(),
        ]);
        DB::connection('source')->table('telescope_entries_tags')->insert(['entry_uuid' => $uuid, 'tag' => 'fixture']);
    }

    private function destination(string $uuid, string $uri): array
    {
        return [
            'uuid' => $uuid, 'type' => EntryType::REQUEST, 'content' => ['uri' => $uri], 'tags' => [],
            'should_display_on_index' => true, 'created_at' => new UTCDateTime,
        ];
    }
}
