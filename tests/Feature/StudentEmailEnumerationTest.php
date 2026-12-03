<?php

namespace Tests\Feature;

use App\Models\Client;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A forms client that can write transactions must not learn whether an email
 * belongs to a student. That lookup is governed by the read_student_data
 * permission, and a database failure must not return the driver message.
 */
class StudentEmailEnumerationTest extends TestCase
{
    private const PLACEHOLDER_CLIENT_ID = 'forms-writer';

    private const PLACEHOLDER_CLIENT_KEY = 'placeholder-client-key';

    private const KNOWN_STUDENT_EMAIL = 'known.student@example.test';

    private const UNKNOWN_EMAIL = 'unknown.person@example.test';

    private const KNOWN_STUDENT_ID = '100000001';

    private const GRADUATION_PATH = '/api/v1/forms/evaluations/graduation-application';

    private const TRANSFER_CREDIT_PATH = '/api/v1/forms/evaluations/transfer-credit-evaluation';

    /** @var list<string> */
    private array $studentViewQueries = [];

    protected function setUp(): void
    {
        $this->configureIsolatedEnvironment();

        parent::setUp();

        $this->createClientStore();
        $this->createStudentView();
        $this->createWriteOnlyClient();
        $this->createKnownStudent();
        $this->recordStudentViewQueries();
    }

    public function test_graduation_write_success_does_not_reveal_a_matching_student_email(): void
    {
        $this->allowEvaluationProcedureToSucceed();

        $this->assertEmailIsNotAnOracle(self::GRADUATION_PATH);
    }

    public function test_graduation_write_failure_does_not_reveal_a_matching_student_email(): void
    {
        $this->assertEmailIsNotAnOracle(self::GRADUATION_PATH);
    }

    public function test_transfer_credit_write_success_does_not_reveal_a_matching_student_email(): void
    {
        $this->allowEvaluationProcedureToSucceed();

        $this->assertEmailIsNotAnOracle(self::TRANSFER_CREDIT_PATH);
    }

    public function test_transfer_credit_write_failure_does_not_reveal_a_matching_student_email(): void
    {
        $this->assertEmailIsNotAnOracle(self::TRANSFER_CREDIT_PATH);
    }

    /**
     * Known and unknown addresses must produce the same response, and the
     * student view must not be read by a client that lacks read_student_data.
     */
    private function assertEmailIsNotAnOracle(string $path): void
    {
        $unknownEmail = $this->postEmail($path, self::UNKNOWN_EMAIL);
        $unknownQueries = $this->studentViewQueries;
        $this->studentViewQueries = [];

        $knownEmail = $this->postEmail($path, self::KNOWN_STUDENT_EMAIL);
        $knownQueries = $this->studentViewQueries;

        $this->assertResponsesDoNotRevealStudent($unknownEmail, $knownEmail);
        $this->assertStudentViewWasNotRead($unknownQueries, $knownQueries);
    }

    /**
     * @param TestResponse $unknownEmail Response for an address with no student row.
     * @param TestResponse $knownEmail Response for an address that has a student row.
     */
    private function assertResponsesDoNotRevealStudent(TestResponse $unknownEmail, TestResponse $knownEmail): void
    {
        $this->assertSame(
            $unknownEmail->getStatusCode(),
            $knownEmail->getStatusCode(),
            "Status codes reveal whether the email matches a student.\n"
            . "Unknown ({$unknownEmail->getStatusCode()}): {$unknownEmail->getContent()}\n"
            . "Known ({$knownEmail->getStatusCode()}): {$knownEmail->getContent()}"
        );
        $this->assertSame(
            $unknownEmail->getContent(),
            $knownEmail->getContent(),
            'Response bodies reveal whether the email matches a student.'
        );
        $this->assertStringNotContainsString(self::KNOWN_STUDENT_ID, $knownEmail->getContent());
        $this->assertStringNotContainsString(self::KNOWN_STUDENT_ID, $unknownEmail->getContent());
        $this->assertStringNotContainsString('SQLSTATE', $knownEmail->getContent());
        $this->assertStringNotContainsString('SQLSTATE', $unknownEmail->getContent());
    }

    /**
     * @param list<string> $unknownQueries Queries issued for the unknown email.
     * @param list<string> $knownQueries Queries issued for the known student email.
     */
    private function assertStudentViewWasNotRead(array $unknownQueries, array $knownQueries): void
    {
        $message = 'The student view was queried for an email without read_student_data.';

        $this->assertSame([], $unknownQueries, $message);
        $this->assertSame([], $knownQueries, $message);
    }

    private function postEmail(string $path, string $email): TestResponse
    {
        $credentials = self::PLACEHOLDER_CLIENT_ID . ':' . self::PLACEHOLDER_CLIENT_KEY;

        return $this->withHeaders([
            'Authorization' => 'Basic ' . base64_encode($credentials),
        ])->postJson($path, [
            'email' => $email,
        ]);
    }

    /**
     * SQL Server procedures cannot run on the test database. After the
     * application has already resolved the student id, replace that statement
     * so the write can return success.
     */
    private function allowEvaluationProcedureToSucceed(): void
    {
        DB::connection('evalforms')->beforeExecuting(function (&$query, &$bindings): void {
            if (! is_string($query) || ! str_contains($query, 'usp_InsertInto')) {
                return;
            }

            $query = 'SELECT 1';
            $bindings = [];
        });
    }

    private function recordStudentViewQueries(): void
    {
        DB::connection('ods')->listen(function (QueryExecuted $query): void {
            $this->studentViewQueries[] = $query->sql;
        });
    }

    private function configureIsolatedEnvironment(): void
    {
        putenv('APP_ENV=testing');
        putenv('APP_DEBUG=false');
        putenv('JWT_SECRET=placeholder-jwt-secret-for-tests-only');
        putenv('APP_KEY=base64:' . base64_encode(str_repeat('a', 32)));
        putenv('CACHE_DRIVER=array');
        putenv('SESSION_DRIVER=array');
        putenv('QUEUE_DRIVER=sync');
        putenv('DEFAULT_DB_DRIVER=sqlite');

        foreach (['DA', 'ODS', 'EVALFORMS'] as $connection) {
            putenv($connection . '_DB_DRIVER=sqlite');
            putenv($connection . '_DB_DATABASE=:memory:');
            putenv($connection . '_DB_HOST=');
            putenv($connection . '_DB_PORT=');
            putenv($connection . '_DB_USERNAME=');
            putenv($connection . '_DB_PASSWORD=');
        }
    }

    private function createClientStore(): void
    {
        Schema::connection('da')->create('clients', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('clientname');
            $table->string('clientid')->unique();
            $table->string('clienturl');
            $table->string('password');
            $table->json('permissions')->nullable();
            $table->timestamps();
        });
    }

    private function createStudentView(): void
    {
        Schema::connection('ods')->create('vw_Student_Unfiltered', function (Blueprint $table): void {
            $table->string('EMPLID')->nullable();
            $table->string('Email')->nullable();
            $table->string('SID')->nullable();
        });
    }

    private function createWriteOnlyClient(): void
    {
        $client = new Client();
        $client->forceFill([
            'clientname' => 'Forms writer',
            'clientid' => self::PLACEHOLDER_CLIENT_ID,
            'clienturl' => 'https://forms.example.test',
            'password' => Hash::make(self::PLACEHOLDER_CLIENT_KEY),
            'permissions' => ['write_transactions'],
        ]);
        $client->save();

        $this->assertFalse($client->hasPermission('read_student_data'));
        $this->assertTrue($client->hasPermission('write_transactions'));
    }

    private function createKnownStudent(): void
    {
        DB::connection('ods')->table('vw_Student_Unfiltered')->insert([
            'EMPLID' => 'emplid-1',
            'Email' => self::KNOWN_STUDENT_EMAIL,
            'SID' => self::KNOWN_STUDENT_ID,
        ]);
    }
}
