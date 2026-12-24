<?php

/**
 * The EHI import switch against a real database: DatabaseImportSwitchStore saves,
 * reads and clears the one window in ehi_import_switch, and ImportSwitch keeps
 * its promises (off by default, on for N days, off again after the end date)
 * when that window lives in MySQL.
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
use Lcobucci\Clock\FrozenClock;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Modules\EhiExporter\Import\Access\DatabaseImportSwitchStore;
use OpenEMR\Modules\EhiExporter\Import\Access\ImportSwitch;
use OpenEMR\Modules\EhiExporter\Import\Access\ImportWindow;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportException;
use OpenEMR\Services\Utils\SQLUpgradeService;
use OpenEMR\Tests\Isolated\Modules\EhiExporter\Import\Fakes\RecordingImportAuditLog;
use PHPUnit\Framework\TestCase;

final class DatabaseImportSwitchStoreTest extends TestCase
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

    private DatabaseImportSwitchStore $store;

    private FrozenClock $clock;

    private RecordingImportAuditLog $audit;

    private ImportSwitch $switch;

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

        // Save the switch as it is (a row, or none), then start every test with import off.
        $row = QueryUtils::querySingleRow('SELECT enabled_at, enabled_until, enabled_by FROM ehi_import_switch WHERE id = 1');
        if (is_array($row)) {
            $this->savedSwitch = [
                'enabled_at' => self::toText($row['enabled_at'] ?? null, 'enabled_at'),
                'enabled_until' => self::toText($row['enabled_until'] ?? null, 'enabled_until'),
                'enabled_by' => self::toText($row['enabled_by'] ?? null, 'enabled_by'),
            ];
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM ehi_import_switch');

        $this->store = new DatabaseImportSwitchStore();
        $this->clock = new FrozenClock(new \DateTimeImmutable('2026-12-07 10:00:00'));
        $this->audit = new RecordingImportAuditLog();
        $this->switch = new ImportSwitch($this->store, $this->clock, $this->audit);

        // Every install has an admin user; the test only reads its id.
        $this->adminId = self::toInt(
            QueryUtils::fetchSingleValue('SELECT id FROM users WHERE username = ?', 'id', ['admin']),
            'The admin user id'
        );
    }

    protected function tearDown(): void
    {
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

    public function testCurrentIsNullWhenImportIsOff(): void
    {
        self::assertNull($this->store->current());
    }

    public function testSaveThenCurrentReturnsTheSameWindow(): void
    {
        $window = new ImportWindow(
            new \DateTimeImmutable('2026-12-07 10:00:00'),
            new \DateTimeImmutable('2026-12-17 10:00:00'),
            $this->adminId,
        );

        $this->store->save($window);

        self::assertEquals($window, $this->store->current());
    }

    public function testSavingAgainReplacesTheWindowInsteadOfAddingOne(): void
    {
        $this->store->save(new ImportWindow(new \DateTimeImmutable('2026-12-07 10:00:00'), new \DateTimeImmutable('2026-12-10 10:00:00'), $this->adminId));
        $second = new ImportWindow(new \DateTimeImmutable('2026-12-08 11:30:00'), new \DateTimeImmutable('2026-12-20 11:30:00'), $this->adminId);

        $this->store->save($second);

        self::assertSame(1, $this->switchRows());
        self::assertEquals($second, $this->store->current());
    }

    public function testClearTurnsImportOff(): void
    {
        $this->store->save(new ImportWindow(new \DateTimeImmutable('2026-12-07 10:00:00'), new \DateTimeImmutable('2026-12-10 10:00:00'), $this->adminId));

        $this->store->clear();

        self::assertSame(0, $this->switchRows());
        self::assertNull($this->store->current());
    }

    public function testAWindowMustBelongToARealUser(): void
    {
        $unknownUser = self::toInt(
            QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(id), 0) + 1 AS next_id FROM users', 'next_id'),
            'The next user id'
        );

        // enabled_by is a foreign key to users.id.
        $this->expectException(SqlQueryException::class);
        $this->store->save(new ImportWindow(new \DateTimeImmutable('2026-12-07 10:00:00'), new \DateTimeImmutable('2026-12-10 10:00:00'), $unknownUser));
    }

    public function testImportIsOffUntilTurnedOn(): void
    {
        $this->expectException(ImportException::class);
        $this->switch->requireOpen('admin');
    }

    public function testEnableSavesAWindowThatEndsExactlyTheGivenDaysLater(): void
    {
        $this->switch->enable('admin', $this->adminId, 10);

        $window = $this->store->current();
        self::assertNotNull($window);
        self::assertEquals(new \DateTimeImmutable('2026-12-07 10:00:00'), $window->enabledAt);
        self::assertEquals(new \DateTimeImmutable('2026-12-17 10:00:00'), $window->enabledUntil);
        self::assertSame($this->adminId, $window->enabledBy);
        self::assertSame([['admin', 'EHI import turned on until 2026-12-17 10:00']], $this->audit->entries);
    }

    public function testImportIsOpenOneSecondBeforeTheEndAndClosedAtTheEnd(): void
    {
        // The clock starts at 2026-12-07 10:00:00 (setUp), so one day ends at 2026-12-08 10:00:00.
        $this->switch->enable('admin', $this->adminId, 1);

        // The end saved in MySQL keeps its seconds, so the last second still counts.
        $this->clock->setTo(new \DateTimeImmutable('2026-12-08 09:59:59'));
        self::assertNotNull($this->switch->openWindow('admin'));

        $this->clock->setTo(new \DateTimeImmutable('2026-12-08 10:00:00'));
        self::assertNull($this->switch->openWindow('admin'));
    }

    public function testThePassedEndDateDeletesTheRowAndIsLoggedOnce(): void
    {
        // The clock starts at 2026-12-07 10:00:00 (setUp), so one day ends at 2026-12-08 10:00:00.
        $this->switch->enable('admin', $this->adminId, 1);
        $this->clock->setTo(new \DateTimeImmutable('2026-12-09 10:00:00'));

        self::assertNull($this->switch->openWindow('clerk'));
        self::assertNull($this->switch->openWindow('clerk'));

        self::assertSame(0, $this->switchRows());
        self::assertSame(
            [
                ['admin', 'EHI import turned on until 2026-12-08 10:00'],
                ['clerk', 'EHI import turned off: its end date 2026-12-08 10:00 passed'],
            ],
            $this->audit->entries
        );
    }

    public function testDisableDeletesTheRowAndDisablingAgainChangesNothing(): void
    {
        $this->switch->enable('admin', $this->adminId, 10);

        self::assertTrue($this->switch->disable('admin'));
        self::assertSame(0, $this->switchRows());

        self::assertFalse($this->switch->disable('admin'));
        self::assertSame(
            [
                ['admin', 'EHI import turned on until 2026-12-17 10:00'],
                ['admin', 'EHI import turned off'],
            ],
            $this->audit->entries
        );
    }

    private function switchRows(): int
    {
        return self::toInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM ehi_import_switch', 'n'), 'The switch row count');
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
