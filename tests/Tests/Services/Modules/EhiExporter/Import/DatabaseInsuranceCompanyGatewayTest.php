<?php

/**
 * DatabaseInsuranceCompanyGateway against a real database: companies are
 * validated, matched, written with their address and phone, checked for
 * references and deleted through the real tables and InsuranceCompanyService.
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
use OpenEMR\Modules\EhiExporter\Import\Importer\DatabaseInsuranceCompanyGateway;
use PHPUnit\Framework\TestCase;

final class DatabaseInsuranceCompanyGatewayTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-ehi-exporter';

    /** Every test company's name contains this, so cleanup finds them even after a crashed run. */
    private const NAME_MARKER = 'EHI gateway test';

    /**
     * A synthetic patient (no patient_data row is needed) that marks the rows made to
     * reference a company: policies, payment sessions, claims, charges and ERA checks.
     */
    private const PID = 990771;

    private DatabaseInsuranceCompanyGateway $gateway;

    /** @var list<string> UUIDs of the companies this test inserted, kept so cleanup can remove them from uuid_registry even after delete() */
    private array $uuids = [];

    /**
     * @codeCoverageIgnore PHPUnit runs setUpBeforeClass before coverage instrumentation starts.
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // Every table this gateway uses is part of core OpenEMR; only the module's classes need loading.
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
        $this->gateway = new DatabaseInsuranceCompanyGateway();
        $this->deleteTestRows();
        self::assertSame(0, $this->rowsLeft(), 'no test rows before the test');
    }

    protected function tearDown(): void
    {
        $this->deleteTestRows();
        self::assertSame(0, $this->rowsLeft(), 'the test rows are removed');
        parent::tearDown();
    }

    public function testInsertWritesTheCompanyItsAddressItsPhoneAndItsUuid(): void
    {
        $id = $this->insertCompany(self::NAME_MARKER . ' Acme', '12345', withContact: true);

        $company = QueryUtils::querySingleRow('SELECT name, cms_id, ins_type_code FROM insurance_companies WHERE id = ?', [$id]);
        self::assertIsArray($company);
        self::assertSame(self::NAME_MARKER . ' Acme', $company['name']);
        self::assertSame('12345', $company['cms_id']);
        self::assertEquals($this->existingTypeCode(), $company['ins_type_code']);

        // The address and phone live in shared tables, linked by foreign_id.
        $address = QueryUtils::querySingleRow('SELECT line1, city, state, zip FROM addresses WHERE foreign_id = ?', [$id]);
        self::assertSame(['line1' => '1 Main St', 'city' => 'Springfield', 'state' => 'IL', 'zip' => '62701'], $address);

        // PhoneNumberService stores the number split into its parts.
        $phone = QueryUtils::querySingleRow('SELECT area_code, prefix, number FROM phone_numbers WHERE foreign_id = ?', [$id]);
        self::assertSame(['area_code' => '555', 'prefix' => '123', 'number' => '4567'], $phone);

        $registered = QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS n FROM uuid_registry WHERE table_name = 'insurance_companies' AND uuid = ?",
            'n',
            [$this->uuids[0]]
        );
        self::assertSame(1, self::toInt($registered, 'The uuid_registry count'));
    }

    public function testInsertWithoutCityStateOrPhoneWritesOnlyTheCompany(): void
    {
        $id = $this->insertCompany(self::NAME_MARKER . ' No Contact', null, withContact: false);

        self::assertSame(1, $this->countRows('SELECT COUNT(*) AS n FROM insurance_companies WHERE id = ?', [$id]));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) AS n FROM addresses WHERE foreign_id = ?', [$id]));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) AS n FROM phone_numbers WHERE foreign_id = ?', [$id]));
    }

    public function testValidateReturnsTheServicesMessagesForBadData(): void
    {
        $missingName = $this->gateway->validate([]);
        self::assertNotSame([], $missingName);
        self::assertStringContainsString('name', implode(' ', $missingName));

        $tooShort = $this->gateway->validate(['name' => 'A']);
        self::assertNotSame([], $tooShort);
        self::assertStringContainsString('name', implode(' ', $tooShort));

        // state is limited to the width of addresses.state, 35 characters.
        $longState = $this->gateway->validate(['name' => self::NAME_MARKER . ' Valid', 'state' => str_repeat('X', 36)]);
        self::assertNotSame([], $longState);
        self::assertStringContainsString('state', implode(' ', $longState));
    }

    public function testValidateReturnsNoMessagesForGoodData(): void
    {
        self::assertSame([], $this->gateway->validate(['name' => self::NAME_MARKER . ' Valid', 'cms_id' => '12345']));
    }

    public function testInsuranceTypeExistsOnlyForACodeInInsuranceTypeCodes(): void
    {
        self::assertTrue($this->gateway->insuranceTypeExists($this->existingTypeCode()));

        $unknown = self::toInt(
            QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(id), 0) + 1 AS next_id FROM insurance_type_codes', 'next_id'),
            'The next insurance type id'
        );
        self::assertFalse($this->gateway->insuranceTypeExists($unknown));
    }

    public function testFindIdsIgnoresCaseAndSurroundingSpaces(): void
    {
        $id = $this->insertCompany('  ' . self::NAME_MARKER . ' Spaces  ', '12345', withContact: false);

        self::assertSame([$id], $this->gateway->findIds('  ehi GATEWAY test spaces ', '12345'));
    }

    public function testFindIdsMatchesAMissingPayerIdOnlyToAMissingPayerId(): void
    {
        $withoutPayer = $this->insertCompany(self::NAME_MARKER . ' Payer', null, withContact: false);
        $withPayer = $this->insertCompany(self::NAME_MARKER . ' Payer', '12345', withContact: false);

        self::assertSame([$withoutPayer], $this->gateway->findIds(self::NAME_MARKER . ' Payer', null));
        self::assertSame([$withPayer], $this->gateway->findIds(self::NAME_MARKER . ' Payer', '12345'));
        self::assertSame([], $this->gateway->findIds(self::NAME_MARKER . ' Payer', '99999'));
    }

    public function testFindIdsReturnsEveryMatchWhenTheMatchIsAmbiguous(): void
    {
        $first = $this->insertCompany(self::NAME_MARKER . ' Twin', '12345', withContact: false);
        $second = $this->insertCompany(self::NAME_MARKER . ' Twin', '12345', withContact: false);

        $ids = [$first, $second];
        sort($ids);
        self::assertSame($ids, $this->gateway->findIds(self::NAME_MARKER . ' Twin', '12345'));
    }

    public function testACompanyNothingPointsToIsNotReferenced(): void
    {
        $id = $this->insertCompany(self::NAME_MARKER . ' Unused', null, withContact: false);

        self::assertFalse($this->gateway->isReferenced($id));
    }

    public function testAPolicyMakesTheCompanyReferenced(): void
    {
        $id = $this->insertCompany(self::NAME_MARKER . ' Policy', null, withContact: false);
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO insurance_data (pid, type, provider) VALUES (?, 'primary', ?)",
            [self::PID, $id]
        );

        self::assertTrue($this->gateway->isReferenced($id));
    }

    public function testAPaymentSessionMakesTheCompanyReferenced(): void
    {
        $id = $this->insertCompany(self::NAME_MARKER . ' Payment', null, withContact: false);
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO ar_session (payer_id, user_id, modified_time, global_amount, payment_type, adjustment_code,'
            . " post_to_date, patient_id, payment_method) VALUES (?, 0, NOW(), 0, 'insurance', '', CURDATE(), ?, '')",
            [$id, self::PID]
        );

        self::assertTrue($this->gateway->isReferenced($id));
    }

    public function testAClaimMakesTheCompanyReferenced(): void
    {
        $id = $this->insertCompany(self::NAME_MARKER . ' Claim', null, withContact: false);
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO claims (patient_id, encounter_id, version, payer_id) VALUES (?, 1, 1, ?)',
            [self::PID, $id]
        );

        self::assertTrue($this->gateway->isReferenced($id));
    }

    public function testAChargeMakesTheCompanyReferenced(): void
    {
        // The fee sheet copies the patient's primary insurance company into billing.payer_id.
        // Fails until isReferenced() checks billing (openemr#16057).
        $id = $this->insertCompany(self::NAME_MARKER . ' Charge', null, withContact: false);
        QueryUtils::sqlStatementThrowException('INSERT INTO billing (pid, payer_id) VALUES (?, ?)', [self::PID, $id]);

        self::assertTrue($this->gateway->isReferenced($id), 'a billing row with this payer_id still uses the company');
    }

    public function testAHeldEraCheckMakesTheCompanyReferenced(): void
    {
        // A held check has no payment session (session_id 0), so only its payer_id points to the company.
        // Fails until isReferenced() checks era_auto_post_check (openemr#16057).
        $id = $this->insertCompany(self::NAME_MARKER . ' Era', null, withContact: false);
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO era_auto_post_check (received_id, sequence, payer_id, status, session_id, processed_at) VALUES (?, 1, ?, 'held', 0, NOW())",
            [self::PID, $id]
        );

        self::assertTrue($this->gateway->isReferenced($id), 'an era_auto_post_check row with this payer_id still uses the company');
    }

    public function testDeleteRemovesTheCompanyItsAddressAndItsPhoneAndNothingElse(): void
    {
        $deleted = $this->insertCompany(self::NAME_MARKER . ' Deleted', null, withContact: true);
        $kept = $this->insertCompany(self::NAME_MARKER . ' Kept', null, withContact: true);

        $this->gateway->delete($deleted);

        self::assertSame(0, $this->countRows('SELECT COUNT(*) AS n FROM insurance_companies WHERE id = ?', [$deleted]));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) AS n FROM addresses WHERE foreign_id = ?', [$deleted]));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) AS n FROM phone_numbers WHERE foreign_id = ?', [$deleted]));

        self::assertSame(1, $this->countRows('SELECT COUNT(*) AS n FROM insurance_companies WHERE id = ?', [$kept]));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) AS n FROM addresses WHERE foreign_id = ?', [$kept]));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) AS n FROM phone_numbers WHERE foreign_id = ?', [$kept]));
    }

    /**
     * Inserts a company through the gateway and records its UUID for cleanup.
     */
    private function insertCompany(string $name, ?string $payerId, bool $withContact): int
    {
        // InsuranceCompanyService::insert() reads these six keys without defaults.
        $data = [
            'name' => $name,
            'attn' => null,
            'cms_id' => $payerId,
            'ins_type_code' => $this->existingTypeCode(),
            'x12_receiver_id' => null,
            'alt_cms_id' => null,
            'inactive' => 0,
        ];
        if ($withContact) {
            // The service saves an address only with both city and state, and a phone only when one is given.
            $data += ['line1' => '1 Main St', 'city' => 'Springfield', 'state' => 'IL', 'zip' => '62701', 'country' => 'USA', 'phone' => '555-123-4567'];
        }

        $id = $this->gateway->insert($data);

        $uuid = QueryUtils::fetchSingleValue('SELECT uuid FROM insurance_companies WHERE id = ?', 'uuid', [$id]);
        if (!is_string($uuid)) {
            self::fail('The new company has no uuid');
        }
        $this->uuids[] = $uuid;
        return $id;
    }

    private function existingTypeCode(): int
    {
        return self::toInt(
            QueryUtils::fetchSingleValue('SELECT MIN(id) AS id FROM insurance_type_codes', 'id'),
            'The first insurance type id'
        );
    }

    private function deleteTestRows(): void
    {
        $marker = ['%' . self::NAME_MARKER . '%'];
        $companies = 'SELECT id FROM insurance_companies WHERE name LIKE ?';

        // uuid_registry first, while the companies (and their UUIDs) are still there, plus any recorded UUIDs of companies already deleted.
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM uuid_registry WHERE table_name = 'insurance_companies' AND uuid IN"
            . ' (SELECT uuid FROM insurance_companies WHERE name LIKE ?)',
            $marker
        );
        foreach ($this->uuids as $uuid) {
            QueryUtils::sqlStatementThrowException("DELETE FROM uuid_registry WHERE table_name = 'insurance_companies' AND uuid = ?", [$uuid]);
        }
        $this->uuids = [];

        QueryUtils::sqlStatementThrowException("DELETE FROM addresses WHERE foreign_id IN ($companies)", $marker);
        QueryUtils::sqlStatementThrowException("DELETE FROM phone_numbers WHERE foreign_id IN ($companies)", $marker);

        // The rows made to reference a company, found by the synthetic patient.
        QueryUtils::sqlStatementThrowException('DELETE FROM insurance_data WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM ar_session WHERE patient_id = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM claims WHERE patient_id = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM billing WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM era_auto_post_check WHERE received_id = ?', [self::PID]);

        QueryUtils::sqlStatementThrowException('DELETE FROM insurance_companies WHERE name LIKE ?', $marker);
    }

    private function rowsLeft(): int
    {
        return $this->countRows('SELECT COUNT(*) AS n FROM insurance_companies WHERE name LIKE ?', ['%' . self::NAME_MARKER . '%'])
            + $this->countRows('SELECT COUNT(*) AS n FROM insurance_data WHERE pid = ?', [self::PID])
            + $this->countRows('SELECT COUNT(*) AS n FROM ar_session WHERE patient_id = ?', [self::PID])
            + $this->countRows('SELECT COUNT(*) AS n FROM claims WHERE patient_id = ?', [self::PID])
            + $this->countRows('SELECT COUNT(*) AS n FROM billing WHERE pid = ?', [self::PID])
            + $this->countRows('SELECT COUNT(*) AS n FROM era_auto_post_check WHERE received_id = ?', [self::PID]);
    }

    /**
     * @param list<int|string> $binds
     */
    private function countRows(string $sql, array $binds = []): int
    {
        return self::toInt(QueryUtils::fetchSingleValue($sql, 'n', $binds), 'The row count');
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
