<?php

/**
 * AdminUsers against a real database: the import and rollback commands accept
 * only an active OpenEMR administrator, looked up in users and checked with
 * the admin/super permission.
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
use OpenEMR\Modules\EhiExporter\Import\Command\AdminUsers;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportException;
use PHPUnit\Framework\TestCase;

final class AdminUsersTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-ehi-exporter';

    /** Every test user's name starts with this, so cleanup removes exactly these users. */
    private const USER_MARKER = 'ehi-admin-test-';

    private AdminUsers $adminUsers;

    /**
     * @codeCoverageIgnore PHPUnit runs setUpBeforeClass before coverage instrumentation starts.
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // users is part of core OpenEMR; only the module's classes need loading.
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
        $this->adminUsers = new AdminUsers();
        $this->deleteTestUsers();
        self::assertSame(0, $this->testUsersLeft(), 'no test users before the test');
    }

    protected function tearDown(): void
    {
        $this->deleteTestUsers();
        self::assertSame(0, $this->testUsersLeft(), 'the test users are removed');
        parent::tearDown();
    }

    public function testReturnsTheIdOfAnActiveAdministrator(): void
    {
        $adminId = self::toInt(
            QueryUtils::fetchSingleValue('SELECT id FROM users WHERE username = ?', 'id', ['admin']),
            'The admin user id'
        );

        self::assertSame($adminId, $this->adminUsers->idOf('admin'));
    }

    public function testRefusesAnEmptyUsername(): void
    {
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Give the OpenEMR user to import as with --user');
        $this->adminUsers->idOf('');
    }

    public function testRefusesAnUnknownUser(): void
    {
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('There is no active OpenEMR user ' . self::USER_MARKER . 'unknown');
        $this->adminUsers->idOf(self::USER_MARKER . 'unknown');
    }

    public function testRefusesAnInactiveUser(): void
    {
        // The username exists, but the account is turned off.
        $this->createUser(self::USER_MARKER . 'inactive', active: false);

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('There is no active OpenEMR user ' . self::USER_MARKER . 'inactive');
        $this->adminUsers->idOf(self::USER_MARKER . 'inactive');
    }

    public function testRefusesAUserWhoIsNotAnAdministrator(): void
    {
        // An active account with no permissions: an ordinary staff user must not import or roll back.
        $this->createUser(self::USER_MARKER . 'staff', active: true);

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('User ' . self::USER_MARKER . 'staff is not an administrator (admin/super)');
        $this->adminUsers->idOf(self::USER_MARKER . 'staff');
    }

    /**
     * Creates a user with no permissions; a new user belongs to no access group.
     */
    private function createUser(string $username, bool $active): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO users (username, fname, lname, active, authorized) VALUES (?, 'Ehi', 'Admin Test', ?, 0)",
            [$username, $active ? 1 : 0]
        );
    }

    private function deleteTestUsers(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE username LIKE ?', [self::USER_MARKER . '%']);
    }

    private function testUsersLeft(): int
    {
        return self::toInt(
            QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM users WHERE username LIKE ?', 'n', [self::USER_MARKER . '%']),
            'The test user count'
        );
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
