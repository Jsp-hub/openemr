<?php

/**
 * EventAuditImportLog against a real database: every import audit entry lands in
 * OpenEMR's audit log (the log table and its log_comment_encrypt checksum row),
 * including the entries the import switch writes when it is turned on, turned
 * off or expires.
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
use OpenEMR\Modules\EhiExporter\Import\Access\EventAuditImportLog;
use OpenEMR\Modules\EhiExporter\Import\Access\ImportSwitch;
use OpenEMR\Tests\Isolated\Modules\EhiExporter\Import\Fakes\InMemoryImportSwitchStore;
use PHPUnit\Framework\TestCase;

final class EventAuditImportLogTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-ehi-exporter';

    private const EVENT = 'ehi-import';

    /**
     * Marks this test's audit entries. log.user is plain text, not a link to users,
     * so cleanup removes exactly these entries and nothing else in the audit log.
     */
    private const USER = 'ehi-audit-test';

    private EventAuditImportLog $audit;

    /**
     * @codeCoverageIgnore PHPUnit runs setUpBeforeClass before coverage instrumentation starts.
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // The audit tables are part of core OpenEMR; only the module's classes need loading.
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4('OpenEMR\\Modules\\EhiExporter\\', dirname(__DIR__, 6) . self::MODULE_DIR . '/src/');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->audit = new EventAuditImportLog();
        $this->deleteTestEntries();
        self::assertSame(0, $this->entriesLeft(), 'no test audit entries before the test');
    }

    protected function tearDown(): void
    {
        $this->deleteTestEntries();
        self::assertSame(0, $this->entriesLeft(), 'the test audit entries are removed');
        parent::tearDown();
    }

    public function testRecordWritesOneAuditEntryWithTheImportEvent(): void
    {
        $this->audit->record(self::USER, 'EHI import test entry');

        $rows = QueryUtils::fetchRecords(
            'SELECT event, category, user, groupname, success, patient_id, date, comments FROM log WHERE event = ? AND user = ?',
            [self::EVENT, self::USER]
        );
        self::assertCount(1, $rows);
        $row = $rows[0];
        self::assertSame(self::EVENT, $row['event']);
        self::assertSame(self::EVENT, $row['category']);
        self::assertSame(self::USER, $row['user']);
        self::assertSame('Default', $row['groupname']);
        self::assertEquals(1, $row['success']);
        self::assertNull($row['patient_id']);
        // The logger uses its own clock, so only check a date was written.
        self::assertNotEmpty($row['date']);
        // The logger stores comments base64-encoded.
        self::assertSame('EHI import test entry', self::decode($row['comments']));
    }

    public function testRecordWritesTheMatchingChecksumRow(): void
    {
        $this->audit->record(self::USER, 'EHI import checksum entry');

        $logId = self::toInt(
            QueryUtils::fetchSingleValue('SELECT id FROM log WHERE event = ? AND user = ?', 'id', [self::EVENT, self::USER]),
            'The log id'
        );
        $checksums = QueryUtils::fetchRecords('SELECT checksum FROM log_comment_encrypt WHERE log_id = ?', [$logId]);

        // The checksum lets OpenEMR detect a log row that was changed after it was written.
        self::assertCount(1, $checksums);
        self::assertNotEmpty($checksums[0]['checksum']);
    }

    public function testUnusualTextSurvivesTheRoundTrip(): void
    {
        $comment = 'Batch 7 from "clinic A"; it\'s done: 100% ✓ (ünïcødé)';

        $this->audit->record(self::USER, $comment);

        self::assertSame([$comment], $this->comments());
    }

    public function testTurningImportOnAndOffWritesBothEntriesInOrder(): void
    {
        // The real switch store is tested against the database in DatabaseImportSwitchStoreTest, so here the
        // switch keeps its window in memory and needs no module tables; only the audit log is real.
        $switch = new ImportSwitch(new InMemoryImportSwitchStore(), new FrozenClock(new \DateTimeImmutable('2026-12-07 10:00:00')), $this->audit);

        $switch->enable(self::USER, 1, 10);
        $switch->disable(self::USER);

        self::assertSame(['EHI import turned on until 2026-12-17 10:00', 'EHI import turned off'], $this->comments());
    }

    public function testAPassedEndDateWritesOneExpiryEntry(): void
    {
        // The real switch store is tested against the database in DatabaseImportSwitchStoreTest, so here the
        // switch keeps its window in memory and needs no module tables; only the audit log is real.
        $clock = new FrozenClock(new \DateTimeImmutable('2026-12-07 10:00:00'));
        $switch = new ImportSwitch(new InMemoryImportSwitchStore(), $clock, $this->audit);

        // The clock starts at 2026-12-07 10:00:00, so one day ends at 2026-12-08 10:00:00.
        $switch->enable(self::USER, 1, 1);
        $clock->setTo(new \DateTimeImmutable('2026-12-09 10:00:00'));
        $switch->openWindow(self::USER);
        $switch->openWindow(self::USER);

        self::assertSame(
            ['EHI import turned on until 2026-12-08 10:00', 'EHI import turned off: its end date 2026-12-08 10:00 passed'],
            $this->comments()
        );
    }

    /**
     * @return list<string> this test's audit comments, decoded, oldest first
     */
    private function comments(): array
    {
        $rows = QueryUtils::fetchRecords('SELECT comments FROM log WHERE event = ? AND user = ? ORDER BY id', [self::EVENT, self::USER]);
        return array_map(static fn(array $row): string => self::decode($row['comments'] ?? null), $rows);
    }

    private function deleteTestEntries(): void
    {
        // The checksum rows first, while their log rows can still be found.
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM log_comment_encrypt WHERE log_id IN (SELECT id FROM log WHERE event = ? AND user = ?)',
            [self::EVENT, self::USER]
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM log WHERE event = ? AND user = ?', [self::EVENT, self::USER]);
    }

    private function entriesLeft(): int
    {
        return self::toInt(
            QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM log WHERE event = ? AND user = ?', 'n', [self::EVENT, self::USER]),
            'The audit entry count'
        );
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
}
