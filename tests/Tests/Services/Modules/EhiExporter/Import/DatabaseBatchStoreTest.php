<?php

/**
 * DatabaseBatchStore against a real database: batches and their source-row
 * mappings are saved to and read back from ehi_import_batch and
 * ehi_import_source_map.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jeel Samirkumar Patel <jeel1410patel@gmail.com>
 * @copyright Copyright (c) 2026 Your Name
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\EhiExporter\Import;

use Composer\Autoload\ClassLoader;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\EhiExporter\Import\Batch\BatchCounts;
use OpenEMR\Modules\EhiExporter\Import\Batch\BatchStatus;
use OpenEMR\Modules\EhiExporter\Import\Batch\DatabaseBatchStore;
use OpenEMR\Modules\EhiExporter\Import\Batch\NewBatch;
use OpenEMR\Modules\EhiExporter\Import\Source\SourceFormat;
use OpenEMR\Services\Utils\SQLUpgradeService;
use PHPUnit\Framework\TestCase;

final class DatabaseBatchStoreTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-ehi-exporter';

    /** Marks this test's batches, so cleanup removes only those; their mappings go with them. */
    private const SOURCE_SYSTEM = 'ehi-batch-store-test';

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

        // The import tables exist only where the module is installed; table.sql is
        // what installing runs, and every statement in it is guarded.
        if (!QueryUtils::existsTable('ehi_import_batch')) {
            $install = new SQLUpgradeService();
            $install->setRenderOutputToScreen(false);
            $install->setThrowExceptionOnError(true);
            $install->upgradeFromSqlFile('table.sql', self::repoRoot() . self::MODULE_DIR);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = new DatabaseBatchStore();

        // Every install has an admin user; the test only reads its id.
        $adminId = QueryUtils::fetchSingleValue('SELECT id FROM users WHERE username = ?', 'id', ['admin']);
        self::assertIsNumeric($adminId, 'The admin user must exist');
        $this->adminId = (int) $adminId;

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

    private function deleteTestBatches(): void
    {
        // ON DELETE CASCADE removes the batches' mappings too.
        QueryUtils::sqlStatementThrowException('DELETE FROM ehi_import_batch WHERE source_system = ?', [self::SOURCE_SYSTEM]);
    }

    /**
     * @codeCoverageIgnore Only reached from setUpBeforeClass, which runs before coverage instrumentation starts.
     */
    private static function repoRoot(): string
    {
        return dirname(__DIR__, 6);
    }
}
