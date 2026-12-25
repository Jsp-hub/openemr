<?php

/**
 * The whole EHI import pipeline against a real database: the ehi:import and
 * ehi:rollback commands read real CSV files and write through the real batch
 * store, insurance company gateway, transaction, import switch and audit log.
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
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\EhiExporter\Import\Access\DatabaseImportSwitchStore;
use OpenEMR\Modules\EhiExporter\Import\Access\ImportWindow;
use OpenEMR\Modules\EhiExporter\Import\Batch\DatabaseBatchStore;
use OpenEMR\Modules\EhiExporter\Import\Batch\DatabaseTransaction;
use OpenEMR\Modules\EhiExporter\Import\Batch\NewBatch;
use OpenEMR\Modules\EhiExporter\Import\Command\ImportCommand;
use OpenEMR\Modules\EhiExporter\Import\Command\RollbackCommand;
use OpenEMR\Modules\EhiExporter\Import\Importer\DatabaseInsuranceCompanyGateway;
use OpenEMR\Modules\EhiExporter\Import\Importer\InsuranceCompanyGateway;
use OpenEMR\Modules\EhiExporter\Import\Importer\InsuranceCompanyImporter;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportPlanner;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportRunner;
use OpenEMR\Modules\EhiExporter\Import\Source\EhiCsvReader;
use OpenEMR\Modules\EhiExporter\Import\Source\SourceFormat;
use OpenEMR\Services\Utils\SQLUpgradeService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class EhiImportPipelineTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-ehi-exporter';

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

    /** Marks this test's batches and mappings. */
    private const SOURCE_SYSTEM = 'ehi-pipeline-test';

    /** Every test company's name contains this, so cleanup finds them even after a crashed run. */
    private const NAME_MARKER = 'EHI pipeline test';

    /** A synthetic patient (no patient_data row is needed) for the policy that blocks a rollback. */
    private const PID = 990881;

    /** @var list<string> the tables setUpBeforeClass() created, dropped after the class */
    private static array $createdTables = [];

    /**
     * What table.sql's category insert changes, saved before setup ran it, or
     * null if the category was already there.
     *
     * @var array{rght: int, seq: int}|null
     */
    private static ?array $categoryState = null;

    /**
     * The switch row as it was before the test, or null when import was off. The
     * switch is one shared row, so the test puts back exactly what it found.
     *
     * @var array{enabled_at: string, enabled_until: string, enabled_by: string}|null
     */
    private ?array $savedSwitch = null;

    /** @var list<string> UUIDs of this test's companies, kept so cleanup can remove them from uuid_registry even after a rollback */
    private array $uuids = [];

    /** The highest audit log id before the test, so cleanup only looks at entries written during it. */
    private int $lastLogIdBefore = 0;

    private string $directory = '';

    private int $adminId = 0;

    private int $typeCode = 0;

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
        $this->adminId = self::toInt(
            QueryUtils::fetchSingleValue('SELECT id FROM users WHERE username = ?', 'id', ['admin']),
            'The admin user id'
        );
        $this->typeCode = self::toInt(
            QueryUtils::fetchSingleValue('SELECT MIN(id) AS id FROM insurance_type_codes', 'id'),
            'The first insurance type id'
        );
        $this->lastLogIdBefore = self::toInt(
            QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(id), 0) AS id FROM log', 'id'),
            'The last audit log id'
        );

        // Save the switch as it is (a row, or none), then turn import on for the test.
        $row = QueryUtils::querySingleRow('SELECT enabled_at, enabled_until, enabled_by FROM ehi_import_switch WHERE id = 1');
        if (is_array($row)) {
            $this->savedSwitch = [
                'enabled_at' => self::toText($row['enabled_at'] ?? null, 'enabled_at'),
                'enabled_until' => self::toText($row['enabled_until'] ?? null, 'enabled_until'),
                'enabled_by' => self::toText($row['enabled_by'] ?? null, 'enabled_by'),
            ];
        }
        // The commands read the switch with the real clock, so the window spans the real now.
        (new DatabaseImportSwitchStore())->save(
            new ImportWindow(new \DateTimeImmutable('-1 hour'), new \DateTimeImmutable('+1 day'), $this->adminId)
        );

        $this->deleteTestRows();
        $this->directory = sys_get_temp_dir() . '/ehi-pipeline-test-' . bin2hex(random_bytes(6));
        if (!mkdir($this->directory) && !is_dir($this->directory)) {
            self::fail('Could not create the import directory ' . $this->directory);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteTestRows();
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }

        // Put back exactly what setUp() found.
        QueryUtils::sqlStatementThrowException('DELETE FROM ehi_import_switch');
        if ($this->savedSwitch !== null) {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO ehi_import_switch (id, enabled_at, enabled_until, enabled_by) VALUES (1, ?, ?, ?)',
                [$this->savedSwitch['enabled_at'], $this->savedSwitch['enabled_until'], $this->savedSwitch['enabled_by']]
            );
        }
        $this->savedSwitch = null;
        parent::tearDown();
    }

    public function testImportCreatesNewCompaniesAndLinksExistingOnes(): void
    {
        $existing = $this->createCompany(self::NAME_MARKER . ' Existing', '22222');
        $this->writeCompaniesCsv([
            ['101', self::NAME_MARKER . ' New', '11111'],
            ['102', self::NAME_MARKER . ' Existing', '22222'],
        ]);

        self::assertSame(Command::SUCCESS, $this->import()->getStatusCode());

        $new = $this->companyIds(self::NAME_MARKER . ' New');
        self::assertCount(1, $new);
        self::assertSame(1, $this->countRows('SELECT COUNT(*) AS n FROM addresses WHERE foreign_id = ?', [$new[0]]));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) AS n FROM phone_numbers WHERE foreign_id = ?', [$new[0]]));
        // Linked, not duplicated.
        self::assertSame([$existing], $this->companyIds(self::NAME_MARKER . ' Existing'));
    }

    public function testImportMapsEverySourceRowToItsCompany(): void
    {
        $existing = $this->createCompany(self::NAME_MARKER . ' Existing', '22222');
        $this->writeCompaniesCsv([
            ['101', self::NAME_MARKER . ' New', '11111'],
            ['102', self::NAME_MARKER . ' Existing', '22222'],
        ]);

        $this->import();

        $batchId = $this->onlyBatchId();
        $new = $this->companyIds(self::NAME_MARKER . ' New');
        $mappings = QueryUtils::fetchRecords(
            'SELECT batch_id, source_table, source_id, target_table, target_id, created FROM ehi_import_source_map WHERE source_system = ? ORDER BY source_id',
            [self::SOURCE_SYSTEM]
        );
        self::assertCount(2, $mappings);
        // Row 101 became the new company, which the import created.
        self::assertEquals(
            ['batch_id' => $batchId, 'source_table' => 'insurance_companies', 'source_id' => '101', 'target_table' => 'insurance_companies', 'target_id' => $new[0], 'created' => 1],
            $mappings[0]
        );
        // Row 102 was linked to the company that already existed, which rollback must keep.
        self::assertEquals(
            ['batch_id' => $batchId, 'source_table' => 'insurance_companies', 'source_id' => '102', 'target_table' => 'insurance_companies', 'target_id' => $existing, 'created' => 0],
            $mappings[1]
        );
    }

    public function testImportRecordsACompletedBatchWithItsCounts(): void
    {
        $this->createCompany(self::NAME_MARKER . ' Existing', '22222');
        $this->writeCompaniesCsv([
            ['101', self::NAME_MARKER . ' New', '11111'],
            ['102', self::NAME_MARKER . ' Existing', '22222'],
        ]);

        $this->import();

        $batch = QueryUtils::querySingleRow(
            'SELECT source_format, status, user_id, rows_read, rows_inserted, rows_linked, rows_skipped, finished_at FROM ehi_import_batch WHERE source_system = ?',
            [self::SOURCE_SYSTEM]
        );
        self::assertIsArray($batch);
        self::assertSame('ehi-csv', $batch['source_format']);
        self::assertSame('completed', $batch['status']);
        self::assertEquals($this->adminId, $batch['user_id']);
        self::assertEquals([2, 1, 1, 0], [$batch['rows_read'], $batch['rows_inserted'], $batch['rows_linked'], $batch['rows_skipped']]);
        self::assertNotNull($batch['finished_at']);
    }

    public function testImportWritesABatchAuditEntry(): void
    {
        $this->writeCompaniesCsv([['101', self::NAME_MARKER . ' New', '11111']]);

        $this->import();

        $comments = $this->auditComments();
        self::assertCount(1, $comments);
        self::assertStringStartsWith('EHI import batch ' . $this->onlyBatchId() . ' from ' . self::SOURCE_SYSTEM . ':', $comments[0]);
    }

    public function testALinkedRowLeavesTheExistingCompanyUnchanged(): void
    {
        // The existing company has no address or phone; the CSV row that links to it has both.
        $existing = $this->createCompany(self::NAME_MARKER . ' Existing', '22222');
        $this->writeCompaniesCsv([['102', self::NAME_MARKER . ' Existing', '22222']]);

        $this->import();

        // Nothing is merged automatically: linking records a mapping and changes nothing else.
        self::assertSame(0, $this->countRows('SELECT COUNT(*) AS n FROM addresses WHERE foreign_id = ?', [$existing]));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) AS n FROM phone_numbers WHERE foreign_id = ?', [$existing]));
    }

    public function testReRunningWithTheSameSourceSystemImportsNothingNew(): void
    {
        $this->writeCompaniesCsv([
            ['101', self::NAME_MARKER . ' First', '11111'],
            ['103', self::NAME_MARKER . ' Second', '33333'],
        ]);
        $this->import();
        $afterFirst = $this->snapshot();

        self::assertSame(Command::SUCCESS, $this->import()->getStatusCode());

        $batches = QueryUtils::fetchRecords(
            'SELECT rows_inserted, rows_skipped FROM ehi_import_batch WHERE source_system = ? ORDER BY id',
            [self::SOURCE_SYSTEM]
        );
        self::assertCount(2, $batches);
        // The second batch skipped every row the first one imported.
        self::assertEquals(['rows_inserted' => 0, 'rows_skipped' => 2], $batches[1]);
        self::assertSame($afterFirst['companies'], $this->snapshot()['companies']);
        self::assertSame($afterFirst['mappings'], $this->snapshot()['mappings']);
    }

    public function testRollbackDeletesCreatedCompaniesAndKeepsLinkedOnes(): void
    {
        $existing = $this->createCompany(self::NAME_MARKER . ' Existing', '22222');
        $this->writeCompaniesCsv([
            ['101', self::NAME_MARKER . ' New', '11111'],
            ['102', self::NAME_MARKER . ' Existing', '22222'],
        ]);
        $this->import();
        $batchId = $this->onlyBatchId();
        $new = $this->companyIds(self::NAME_MARKER . ' New')[0];

        self::assertSame(Command::SUCCESS, $this->rollback($batchId)->getStatusCode());

        self::assertSame([], $this->companyIds(self::NAME_MARKER . ' New'));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) AS n FROM addresses WHERE foreign_id = ?', [$new]));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) AS n FROM phone_numbers WHERE foreign_id = ?', [$new]));
        self::assertSame([$existing], $this->companyIds(self::NAME_MARKER . ' Existing'));
        self::assertSame(0, $this->snapshot()['mappings']);
        self::assertSame('rolled_back', QueryUtils::fetchSingleValue('SELECT status FROM ehi_import_batch WHERE id = ?', 'status', [$batchId]));
    }

    public function testRollbackWritesAnAuditEntry(): void
    {
        $this->writeCompaniesCsv([['101', self::NAME_MARKER . ' New', '11111']]);
        $this->import();
        $batchId = $this->onlyBatchId();

        $this->rollback($batchId);

        $comments = $this->auditComments();
        self::assertCount(2, $comments);
        self::assertSame('EHI import batch ' . $batchId . ' rolled back: 1 records deleted', $comments[1]);
    }

    public function testRollbackIsRefusedWhileAPolicyUsesAnImportedCompany(): void
    {
        // Which tables block a rollback is tested per table in DatabaseInsuranceCompanyGatewayTest.
        $this->writeCompaniesCsv([
            ['101', self::NAME_MARKER . ' Used', '11111'],
            ['103', self::NAME_MARKER . ' Unused', '33333'],
        ]);
        $this->import();
        $batchId = $this->onlyBatchId();
        $used = $this->companyIds(self::NAME_MARKER . ' Used')[0];
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO insurance_data (pid, type, provider) VALUES (?, 'primary', ?)",
            [self::PID, $used]
        );
        $before = $this->snapshot();

        $tester = $this->rollback($batchId);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Insurance company ' . $used, self::display($tester));
        // All or nothing: the unused company and every mapping are still there too.
        self::assertSame($before, $this->snapshot());
        self::assertSame('completed', QueryUtils::fetchSingleValue('SELECT status FROM ehi_import_batch WHERE id = ?', 'status', [$batchId]));
    }

    public function testDryRunLeavesTheDatabaseUnchanged(): void
    {
        $this->createCompany(self::NAME_MARKER . ' Existing', '22222');
        $this->writeCompaniesCsv([
            ['101', self::NAME_MARKER . ' New', '11111'],
            ['102', self::NAME_MARKER . ' Existing', '22222'],
        ]);
        $before = $this->snapshot();

        $tester = $this->import(['--dry-run' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Nothing was saved', self::display($tester));
        self::assertSame($before, $this->snapshot());
    }

    public function testPreviewLeavesTheDatabaseUnchanged(): void
    {
        $this->writeCompaniesCsv([['101', self::NAME_MARKER . ' New', '11111']]);
        $before = $this->snapshot();

        self::assertSame(Command::SUCCESS, $this->import(['--preview' => true])->getStatusCode());

        self::assertSame($before, $this->snapshot());
    }

    public function testAnInvalidRowStopsTheWholeImport(): void
    {
        $unknownType = self::toInt(
            QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(id), 0) + 1 AS next_id FROM insurance_type_codes', 'next_id'),
            'The next insurance type id'
        );
        $this->writeCompaniesCsv([
            ['101', self::NAME_MARKER . ' Valid', '11111'],
            ['104', self::NAME_MARKER . ' Invalid', '44444', (string) $unknownType],
        ]);
        $before = $this->snapshot();

        $tester = $this->import();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Nothing was saved', self::display($tester));
        // Not even the valid row is imported.
        self::assertSame($before, $this->snapshot());
    }

    public function testAnAmbiguousRowStopsTheWholeImport(): void
    {
        // Two companies with the same name and payer id: the importer can't tell which one a row means.
        $this->createCompany(self::NAME_MARKER . ' Twin', '55555');
        $this->createCompany(self::NAME_MARKER . ' Twin', '55555');
        $this->writeCompaniesCsv([
            ['101', self::NAME_MARKER . ' Valid', '11111'],
            ['105', self::NAME_MARKER . ' Twin', '55555'],
        ]);
        $before = $this->snapshot();

        $tester = $this->import();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Nothing was saved', self::display($tester));
        self::assertSame($before, $this->snapshot());
    }

    public function testAFailedRunUndoesEveryWriteAndIsRecordedAsFailed(): void
    {
        // The commands build their own gateway, so this test builds the runner itself, with
        // the real batch store and transaction and a gateway that fails on one company. The
        // failure is simulated before MySQL is called; the undo is the same for any error.
        $this->writeCompaniesCsv([
            ['101', self::NAME_MARKER . ' First', '11111'],
            ['103', self::NAME_MARKER . ' Second', '33333'],
            ['106', self::NAME_MARKER . ' Fail', '66666'],
        ]);
        $importer = new InsuranceCompanyImporter(self::gatewayFailingOn(self::NAME_MARKER . ' Fail'));
        $batches = new DatabaseBatchStore();
        $reader = new EhiCsvReader(new Filesystem(new LocalFilesystemAdapter($this->directory)));
        $plans = [(new ImportPlanner($batches))->plan($reader, $importer, self::SOURCE_SYSTEM)];
        $runner = new ImportRunner($batches, new DatabaseTransaction(), ['insurance_companies' => $importer]);
        $before = $this->snapshot();

        try {
            $runner->run($plans, new NewBatch(SourceFormat::EhiCsv, self::SOURCE_SYSTEM, $this->directory, $reader->hash(['insurance_companies']), $this->adminId));
            self::fail('Expected the run to fail');
        } catch (\RuntimeException $e) {
            self::assertSame('insert failed', $e->getMessage());
        }
        $this->recordTestCompanyUuids();

        // The first two companies were written before the failure, and are gone again.
        $after = $this->snapshot();
        self::assertSame($before['companies'], $after['companies']);
        self::assertSame($before['addresses'], $after['addresses']);
        self::assertSame($before['phones'], $after['phones']);
        self::assertSame($before['mappings'], $after['mappings']);
        // The batch was started outside the transaction, so it stays on record as failed.
        self::assertSame('failed', QueryUtils::fetchSingleValue('SELECT status FROM ehi_import_batch WHERE id = ?', 'status', [$this->onlyBatchId()]));
    }

    public function testImportIsRefusedWhileTheSwitchIsOff(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM ehi_import_switch');
        $this->writeCompaniesCsv([['101', self::NAME_MARKER . ' New', '11111']]);
        $before = $this->snapshot();

        $tester = $this->import();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('EHI import is turned off', self::display($tester));
        self::assertSame($before, $this->snapshot());
    }

    public function testAnUnsupportedTableIsReportedAndLeftAlone(): void
    {
        $this->writeCompaniesCsv([['101', self::NAME_MARKER . ' New', '11111']]);
        $this->writeFile('patient_data.csv', "pid,fname,lname\n" . self::PID . ",Ehi,Pipeline\n");

        $tester = $this->import();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Not imported yet: patient_data', self::display($tester));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) AS n FROM patient_data WHERE pid = ?', [self::PID]));
        self::assertCount(1, $this->companyIds(self::NAME_MARKER . ' New'));
    }

    /**
     * Runs ehi:import on the test's directory as admin.
     *
     * @param array<string, bool> $options
     */
    private function import(array $options = []): CommandTester
    {
        $tester = new CommandTester(new ImportCommand());
        $tester->execute([
            'format' => 'ehi-csv',
            'path' => $this->directory,
            '--source-system' => self::SOURCE_SYSTEM,
            '--user' => 'admin',
        ] + $options);
        $this->recordTestCompanyUuids();
        return $tester;
    }

    /**
     * The command's output with every run of whitespace made one space, so a message the
     * console wrapped onto two lines still matches.
     */
    private static function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    private function rollback(int $batchId): CommandTester
    {
        $tester = new CommandTester(new RollbackCommand());
        $tester->execute(['batch' => (string) $batchId, '--user' => 'admin']);
        return $tester;
    }

    /**
     * Writes insurance_companies.csv. Each row is a source id, a name and a payer id,
     * optionally followed by an insurance type code; every company gets an address and phone.
     *
     * @param list<list<string>> $rows
     */
    private function writeCompaniesCsv(array $rows): void
    {
        $lines = ['id,name,cms_id,ins_type_code,line1,city,state,zip,phone'];
        foreach ($rows as $row) {
            $lines[] = implode(',', [$row[0], $row[1], $row[2], $row[3] ?? (string) $this->typeCode, '1 Main St', 'Springfield', 'IL', '62701', '555-123-4567']);
        }
        $this->writeFile('insurance_companies.csv', implode("\n", $lines) . "\n");
    }

    private function writeFile(string $name, string $contents): void
    {
        if (file_put_contents($this->directory . '/' . $name, $contents) === false) {
            self::fail('Could not write ' . $name);
        }
    }

    /**
     * Creates a company directly, without an address or phone, and records its UUID for cleanup.
     */
    private function createCompany(string $name, string $payerId): int
    {
        $id = (new DatabaseInsuranceCompanyGateway())->insert([
            'name' => $name,
            'attn' => null,
            'cms_id' => $payerId,
            'ins_type_code' => $this->typeCode,
            'x12_receiver_id' => null,
            'alt_cms_id' => null,
            'inactive' => 0,
        ]);
        $this->recordTestCompanyUuids();
        return $id;
    }

    /**
     * Remembers the UUIDs of the test companies that exist now, so cleanup can remove
     * their uuid_registry rows even after a rollback has deleted the companies.
     */
    private function recordTestCompanyUuids(): void
    {
        $rows = QueryUtils::fetchRecords('SELECT uuid FROM insurance_companies WHERE name LIKE ?', ['%' . self::NAME_MARKER . '%']);
        foreach ($rows as $row) {
            $uuid = $row['uuid'] ?? null;
            if (is_string($uuid) && !in_array($uuid, $this->uuids, true)) {
                $this->uuids[] = $uuid;
            }
        }
    }

    /**
     * @return list<int>
     */
    private function companyIds(string $name): array
    {
        $ids = QueryUtils::fetchTableColumn('SELECT id FROM insurance_companies WHERE name = ? ORDER BY id', 'id', [$name]);
        return array_map(static fn(mixed $id): int => self::toInt($id, 'A company id'), $ids);
    }

    private function onlyBatchId(): int
    {
        $ids = QueryUtils::fetchTableColumn('SELECT id FROM ehi_import_batch WHERE source_system = ?', 'id', [self::SOURCE_SYSTEM]);
        self::assertCount(1, $ids, 'exactly one test batch');
        return self::toInt($ids[0], 'The batch id');
    }

    /**
     * How many of this test's rows exist in each table the import writes.
     *
     * @return array{companies: int, addresses: int, phones: int, batches: int, mappings: int}
     */
    private function snapshot(): array
    {
        $marker = ['%' . self::NAME_MARKER . '%'];
        return [
            'companies' => $this->countRows('SELECT COUNT(*) AS n FROM insurance_companies WHERE name LIKE ?', $marker),
            'addresses' => $this->countRows('SELECT COUNT(*) AS n FROM addresses WHERE foreign_id IN (SELECT id FROM insurance_companies WHERE name LIKE ?)', $marker),
            'phones' => $this->countRows('SELECT COUNT(*) AS n FROM phone_numbers WHERE foreign_id IN (SELECT id FROM insurance_companies WHERE name LIKE ?)', $marker),
            'batches' => $this->countRows('SELECT COUNT(*) AS n FROM ehi_import_batch WHERE source_system = ?', [self::SOURCE_SYSTEM]),
            'mappings' => $this->countRows('SELECT COUNT(*) AS n FROM ehi_import_source_map WHERE source_system = ?', [self::SOURCE_SYSTEM]),
        ];
    }

    /**
     * @return list<string> the import audit comments written during this test, decoded, oldest first
     */
    private function auditComments(): array
    {
        $rows = QueryUtils::fetchRecords(
            "SELECT comments FROM log WHERE id > ? AND event = 'ehi-import' AND user = 'admin' ORDER BY id",
            [$this->lastLogIdBefore]
        );
        return array_map(static fn(array $row): string => self::decode($row['comments'] ?? null), $rows);
    }

    private function deleteTestRows(): void
    {
        // The batch and rollback audit entries written during the test: the checksum rows first.
        $entries = "SELECT id FROM log WHERE id > ? AND event = 'ehi-import' AND user = 'admin' AND FROM_BASE64(comments) LIKE 'EHI import batch %'";
        QueryUtils::sqlStatementThrowException("DELETE FROM log_comment_encrypt WHERE log_id IN ($entries)", [$this->lastLogIdBefore]);
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM log WHERE id > ? AND event = 'ehi-import' AND user = 'admin' AND FROM_BASE64(comments) LIKE 'EHI import batch %'",
            [$this->lastLogIdBefore]
        );

        // uuid_registry while the companies can still be found, plus the recorded UUIDs of companies already deleted.
        $marker = ['%' . self::NAME_MARKER . '%'];
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM uuid_registry WHERE table_name = 'insurance_companies' AND uuid IN (SELECT uuid FROM insurance_companies WHERE name LIKE ?)",
            $marker
        );
        foreach ($this->uuids as $uuid) {
            QueryUtils::sqlStatementThrowException("DELETE FROM uuid_registry WHERE table_name = 'insurance_companies' AND uuid = ?", [$uuid]);
        }
        $this->uuids = [];

        QueryUtils::sqlStatementThrowException('DELETE FROM addresses WHERE foreign_id IN (SELECT id FROM insurance_companies WHERE name LIKE ?)', $marker);
        QueryUtils::sqlStatementThrowException('DELETE FROM phone_numbers WHERE foreign_id IN (SELECT id FROM insurance_companies WHERE name LIKE ?)', $marker);
        QueryUtils::sqlStatementThrowException('DELETE FROM insurance_data WHERE pid = ?', [self::PID]);
        // ON DELETE CASCADE removes the batches' mappings too.
        QueryUtils::sqlStatementThrowException('DELETE FROM ehi_import_batch WHERE source_system = ?', [self::SOURCE_SYSTEM]);
        QueryUtils::sqlStatementThrowException('DELETE FROM insurance_companies WHERE name LIKE ?', $marker);
    }

    /**
     * The real gateway, except that inserting the named company throws, as a database
     * failure part way through a run would.
     */
    private static function gatewayFailingOn(string $failingName): InsuranceCompanyGateway
    {
        return new class (new DatabaseInsuranceCompanyGateway(), $failingName) implements InsuranceCompanyGateway {
            public function __construct(private readonly InsuranceCompanyGateway $real, private readonly string $failingName)
            {
            }

            public function validate(array $data): array
            {
                return $this->real->validate($data);
            }

            public function insuranceTypeExists(int $code): bool
            {
                return $this->real->insuranceTypeExists($code);
            }

            public function findIds(string $name, ?string $payerId): array
            {
                return $this->real->findIds($name, $payerId);
            }

            public function insert(array $data): int
            {
                if (($data['name'] ?? null) === $this->failingName) {
                    throw new \RuntimeException('insert failed');
                }
                return $this->real->insert($data);
            }

            public function isReferenced(int $id): bool
            {
                return $this->real->isReferenced($id);
            }

            public function delete(int $id): void
            {
                $this->real->delete($id);
            }
        };
    }

    /**
     * @param list<int|string> $binds
     */
    private function countRows(string $sql, array $binds = []): int
    {
        return self::toInt(QueryUtils::fetchSingleValue($sql, 'n', $binds), 'The row count');
    }

    private static function categoryExists(): bool
    {
        $count = QueryUtils::fetchSingleValue('SELECT COUNT(*) AS `n` FROM `categories` WHERE `name` = ?', 'n', [self::DOCUMENT_CATEGORY]);
        return self::toInt($count, 'The category count') > 0;
    }

    private static function decode(mixed $comments): string
    {
        if (!is_string($comments)) {
            self::fail('The audit comment is not text: ' . var_export($comments, true));
        }
        $decoded = base64_decode($comments, true);
        if ($decoded === false) {
            self::fail('The audit comment is not base64: ' . $comments);
        }
        return $decoded;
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

    /**
     * Narrows a value read from the database to a string, failing the test on anything else.
     */
    private static function toText(mixed $value, string $what): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (!is_string($value)) {
            self::fail($what . ' is not text: ' . var_export($value, true));
        }
        return $value;
    }

    /**
     * @codeCoverageIgnore Only reached from setUpBeforeClass, which runs before coverage instrumentation starts.
     */
    private static function repoRoot(): string
    {
        return dirname(__DIR__, 6);
    }
}
