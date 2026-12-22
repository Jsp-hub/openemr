<?php

/**
 * DatabaseBatchStore against a real database: batches and their source-row
 * mappings are saved to and read back from ehi_import_batch and
 * ehi_import_source_map.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jeel Samirkumar Patel <jeel1410patel@gmail.com>
 * @copyright Copyright (c) 2026 Jeel Samirkumar Patel <jeel1410patel@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\EhiExporter\Import;

use Composer\Autoload\ClassLoader;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Modules\EhiExporter\Import\Batch\BatchCounts;
use OpenEMR\Modules\EhiExporter\Import\Batch\BatchStatus;
use OpenEMR\Modules\EhiExporter\Import\Batch\DatabaseBatchStore;
use OpenEMR\Modules\EhiExporter\Import\Batch\Mapping;
use OpenEMR\Modules\EhiExporter\Import\Batch\NewBatch;
use OpenEMR\Modules\EhiExporter\Import\Source\SourceFormat;
use OpenEMR\Services\Utils\SQLUpgradeService;
use PHPUnit\Framework\TestCase;

final class DatabaseBatchStoreTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-ehi-exporter';

    /** Marks this test's batches, so cleanup removes only those; their mappings go with them. */
    private const SOURCE_SYSTEM = 'ehi-batch-store-test';

    /** A second source system, for tests that need two; cleaned up the same way. */
    private const OTHER_SOURCE_SYSTEM = 'ehi-batch-store-test-other';

    /** Every table the module's table.sql creates, children first, so they can be dropped in this order. */
    private const MODULE_TABLES = [
        'ehi_import_source_map',
        'ehi_import_batch',
        'ehi_import_switch',
        'ehi_export_job_task_patients',
        'ehi_export_job_tasks',
        'ehi_export_job_patients',
        'ehi_export_job',
    ];

    private const DOCUMENT_CATEGORY = 'EHI Export Zip File';

    /** @var list<string> the tables setUpBeforeClass() created, dropped after the class */
    private static array $createdTables = [];

    /**
     * What table.sql's category insert changes, saved before setup ran it, or
     * null if the category was already there.
     *
     * @var array{rght: int, seq: int}|null
     */
    private static ?array $categoryState = null;

    private DatabaseBatchStore $store;

    private int $adminId = 0;

    /**
     * @codeCoverageIgnore PHPUnit runs setUpBeforeClass before coverage instrumentation starts.
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4('OpenEMR\\Modules\\EhiExporter\\', self::repoRoot() . self::MODULE_DIR . '/src/');

        // The module's tables exist only where it is installed; table.sql is
        // what installing runs, and every statement in it is guarded. Note
        // what it will add, so tearDownAfterClass() can take exactly that out.
        $missing = array_values(array_filter(self::MODULE_TABLES, static fn(string $table): bool => !QueryUtils::existsTable($table)));
        if ($missing === []) {
            return;
        }
        if (!self::categoryExists()) {
            self::$categoryState = [
                'rght' => self::toInt(
                    QueryUtils::fetchSingleValue("SELECT `rght` FROM `categories` WHERE `name` = 'Categories'", 'rght'),
                    'categories.rght'
                ),
                'seq' => self::toInt(QueryUtils::fetchSingleValue('SELECT `id` FROM `categories_seq`', 'id'), 'categories_seq.id'),
            ];
        }
        self::$createdTables = $missing;

        $install = new SQLUpgradeService();
        $install->setRenderOutputToScreen(false);
        $install->setThrowExceptionOnError(true);
        $install->upgradeFromSqlFile('table.sql', self::repoRoot() . self::MODULE_DIR);
    }

    public static function tearDownAfterClass(): void
    {
        // Leave the database as it was: take out only what setup added.
        foreach (self::$createdTables as $table) {
            QueryUtils::sqlStatementThrowException('DROP TABLE IF EXISTS ' . QueryUtils::escapeTableName($table));
        }
        self::$createdTables = [];

        $state = self::$categoryState;
        if ($state !== null && self::categoryExists()) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `categories` WHERE `name` = ?', [self::DOCUMENT_CATEGORY]);
            QueryUtils::sqlStatementThrowException("UPDATE `categories` SET `rght` = ? WHERE `name` = 'Categories'", [$state['rght']]);
            QueryUtils::sqlStatementThrowException('UPDATE `categories_seq` SET `id` = ?', [$state['seq']]);
        }
        self::$categoryState = null;
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = new DatabaseBatchStore();

        // Every install has an admin user; the test only reads its id.
        $this->adminId = self::toInt(
            QueryUtils::fetchSingleValue('SELECT id FROM users WHERE username = ?', 'id', ['admin']),
            'The admin user id'
        );

        $this->deleteTestBatches();
    }

    protected function tearDown(): void
    {
        $this->deleteTestBatches();
        parent::tearDown();
    }

    public function testStartRecordsARunningBatchAndReturnsItsId(): void
    {
        $hash = hash('sha256', 'batch store test data');

        $id = $this->store->start(new NewBatch(
            SourceFormat::EhiCsv,
            self::SOURCE_SYSTEM,
            '/tmp/ehi-batch-store-test',
            $hash,
            $this->adminId,
        ));

        self::assertGreaterThan(0, $id);

        // find() returns only part of the row, so read every saved column directly.
        $row = QueryUtils::querySingleRow(
            'SELECT source_format, source_system, source_path, source_hash, user_id, status, finished_at'
            . ' FROM ehi_import_batch WHERE id = ?',
            [$id]
        );
        self::assertIsArray($row);
        self::assertSame('ehi-csv', $row['source_format']);
        self::assertSame(self::SOURCE_SYSTEM, $row['source_system']);
        self::assertSame('/tmp/ehi-batch-store-test', $row['source_path']);
        self::assertSame($hash, $row['source_hash']);
        self::assertEquals($this->adminId, $row['user_id']);
        self::assertSame('running', $row['status']);
        self::assertNull($row['finished_at']);

        // And find() reads the same batch back, with no rows counted yet.
        $batch = $this->store->find($id);
        self::assertNotNull($batch);
        self::assertSame($id, $batch->id);
        self::assertSame(self::SOURCE_SYSTEM, $batch->sourceSystem);
        self::assertSame(BatchStatus::Running, $batch->status);
        self::assertEquals(new BatchCounts(), $batch->counts);
    }

    public function testFinishSavesTheStatusTheCountsAndTheFinishTime(): void
    {
        $id = $this->startBatch();

        $this->store->finish($id, BatchStatus::Completed, new BatchCounts(5, 3, 1, 1));

        $batch = $this->store->find($id);
        self::assertNotNull($batch);
        self::assertSame(BatchStatus::Completed, $batch->status);
        self::assertEquals(new BatchCounts(5, 3, 1, 1), $batch->counts);
        self::assertNotNull($this->finishedAt($id));
    }

    public function testSetStatusChangesOnlyTheStatusAndSetsTheFinishTime(): void
    {
        $id = $this->startBatch();
        $this->store->finish($id, BatchStatus::Completed, new BatchCounts(2, 2, 0, 0));

        $this->store->setStatus($id, BatchStatus::RolledBack);

        $batch = $this->store->find($id);
        self::assertNotNull($batch);
        self::assertSame(BatchStatus::RolledBack, $batch->status);
        // The counts saved by finish() stay as they were.
        self::assertEquals(new BatchCounts(2, 2, 0, 0), $batch->counts);
        self::assertNotNull($this->finishedAt($id));
    }

    public function testFindReturnsNullForAnUnknownBatch(): void
    {
        $unknownId = self::toInt(
            QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(id), 0) + 1 AS next_id FROM ehi_import_batch', 'next_id'),
            'The next batch id'
        );

        self::assertNull($this->store->find($unknownId));
    }

    public function testFindTargetIdReturnsTheIdAMappingRecorded(): void
    {
        $id = $this->startBatch();

        $this->store->addMapping($this->mapping($id, 'src-1', 42, true));

        self::assertSame(42, $this->store->findTargetId(self::SOURCE_SYSTEM, 'insurance_companies', 'src-1'));
        // Nothing was mapped for this source id.
        self::assertNull($this->store->findTargetId(self::SOURCE_SYSTEM, 'insurance_companies', 'src-unmapped'));
    }

    public function testMappingsComeBackNewestFirst(): void
    {
        $id = $this->startBatch();
        $this->store->addMapping($this->mapping($id, 'src-1', 101, true));
        $this->store->addMapping($this->mapping($id, 'src-2', 102, false));
        $this->store->addMapping($this->mapping($id, 'src-3', 103, true));

        $mappings = $this->store->mappings($id);

        // Rollback deletes in this order, so the newest record goes first.
        self::assertSame(['src-3', 'src-2', 'src-1'], array_map(static fn(Mapping $m): string => $m->sourceId, $mappings));
        // Every field survives the round trip, including created = false.
        self::assertEquals($this->mapping($id, 'src-2', 102, false), $mappings[1]);
    }

    public function testDeleteMappingsRemovesOnlyThatBatchsMappings(): void
    {
        $first = $this->startBatch();
        $second = $this->startBatch();
        $this->store->addMapping($this->mapping($first, 'src-1', 201, true));
        $this->store->addMapping($this->mapping($second, 'src-2', 202, true));

        $this->store->deleteMappings($first);

        self::assertSame([], $this->store->mappings($first));
        self::assertNull($this->store->findTargetId(self::SOURCE_SYSTEM, 'insurance_companies', 'src-1'));
        self::assertCount(1, $this->store->mappings($second));
        // The batch itself is kept; only its mappings go.
        self::assertNotNull($this->store->find($first));
    }

    public function testASourceRowCannotBeMappedTwiceFromTheSameSystem(): void
    {
        $first = $this->startBatch();
        $second = $this->startBatch();
        $this->store->addMapping($this->mapping($first, 'src-1', 301, true));

        // The unique key spans batches: a later batch cannot map the same source row again.
        $this->expectException(SqlQueryException::class);
        $this->store->addMapping($this->mapping($second, 'src-1', 302, true));
    }

    public function testTheSameSourceIdFromAnotherSystemIsMappedSeparately(): void
    {
        $id = $this->startBatch();
        $otherId = $this->startBatch(self::OTHER_SOURCE_SYSTEM);

        $this->store->addMapping($this->mapping($id, 'src-1', 401, true));
        $this->store->addMapping(new Mapping($otherId, self::OTHER_SOURCE_SYSTEM, 'insurance_companies', 'src-1', 'insurance_companies', 402, true));

        self::assertSame(401, $this->store->findTargetId(self::SOURCE_SYSTEM, 'insurance_companies', 'src-1'));
        self::assertSame(402, $this->store->findTargetId(self::OTHER_SOURCE_SYSTEM, 'insurance_companies', 'src-1'));
    }

    private function startBatch(string $sourceSystem = self::SOURCE_SYSTEM): int
    {
        return $this->store->start(new NewBatch(
            SourceFormat::EhiCsv,
            $sourceSystem,
            '/tmp/ehi-batch-store-test',
            hash('sha256', 'batch store test data'),
            $this->adminId,
        ));
    }

    /**
     * A mapping of an insurance_companies source row from this test's source system.
     */
    private function mapping(int $batchId, string $sourceId, int $targetId, bool $created): Mapping
    {
        return new Mapping($batchId, self::SOURCE_SYSTEM, 'insurance_companies', $sourceId, 'insurance_companies', $targetId, $created);
    }

    private function finishedAt(int $batchId): mixed
    {
        return QueryUtils::fetchSingleValue('SELECT finished_at FROM ehi_import_batch WHERE id = ?', 'finished_at', [$batchId]);
    }

    private static function categoryExists(): bool
    {
        $count = QueryUtils::fetchSingleValue('SELECT COUNT(*) AS `n` FROM `categories` WHERE `name` = ?', 'n', [self::DOCUMENT_CATEGORY]);
        return self::toInt($count, 'The category count') > 0;
    }

    /**
     * Narrows a value read from the database to an int, failing the test on anything that is not a number.
     */
    private static function toInt(mixed $value, string $what): int
    {
        if (!is_numeric($value)) {
            self::fail($what . ' is not a number: ' . var_export($value, true));
        }
        return (int) $value;
    }

    private function deleteTestBatches(): void
    {
        // ON DELETE CASCADE removes the batches' mappings too.
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM ehi_import_batch WHERE source_system IN (?, ?)',
            [self::SOURCE_SYSTEM, self::OTHER_SOURCE_SYSTEM]
        );
    }

    /**
     * @codeCoverageIgnore Only reached from setUpBeforeClass, which runs before coverage instrumentation starts.
     */
    private static function repoRoot(): string
    {
        return dirname(__DIR__, 6);
    }
}
