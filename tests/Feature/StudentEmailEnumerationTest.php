<?php

namespace Tests\Feature;

use App\Models\Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Testing\TestResponse;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Forms clients may submit transfer-credit and graduation forms.
 * They must not be able to learn which email addresses belong to students.
 */
class StudentEmailEnumerationTest extends TestCase
{
    private const FORMS_CLIENT_ID = 'forms-client-id';

    private const FORMS_CLIENT_KEY = 'client-key-placeholder';

    private const ENROLLED_EMAIL = 'enrolled.student@example.test';

    private const UNKNOWN_EMAIL = 'unknown.person@example.test';

    private const ENROLLED_STUDENT_ID = '100000001';

    private const TRANSFER_CREDIT_PATH = '/api/v1/forms/evaluations/transfer-credit-evaluation';

    private const GRADUATION_PATH = '/api/v1/forms/evaluations/graduation-application';

    protected function setUp(): void
    {
        $this->configureTestingEnvironment();

        parent::setUp();

        $this->createClientsTable();
        $this->createStudentView();
        $this->createFormsClient();
        $this->insertEnrolledStudent();
        $this->keepEvaluationWritesInMemory();
    }

    /**
     * An enrolled email is saved. An unknown email must look the same to the caller and must not be saved.
     */
    public function testTransferCreditFormDoesNotRevealWhetherAnEmailBelongsToAStudent(): void
    {
        $this->assertEmailLookupIsNotAnOracle(
            self::TRANSFER_CREDIT_PATH,
            'crSID',
            'usp_InsertIntoCreditReviews'
        );
    }

    /**
     * Graduation applications use the same email lookup and must not reveal enrollment either.
     */
    public function testGraduationFormDoesNotRevealWhetherAnEmailBelongsToAStudent(): void
    {
        $this->assertEmailLookupIsNotAnOracle(
            self::GRADUATION_PATH,
            'grSID',
            'usp_InsertIntoGradApps'
        );
    }

    /**
     * A later read of the same email must not replace the student already found for this submission.
     */
    public function testTransferCreditSubmissionKeepsTheStudentFromTheFirstLookup(): void
    {
        $this->assertFirstLookupIsTheStudentThatIsSaved(
            self::TRANSFER_CREDIT_PATH,
            'crSID',
            'usp_InsertIntoCreditReviews'
        );
    }

    /**
     * Graduation applications must save the student from the first lookup as well.
     */
    public function testGraduationSubmissionKeepsTheStudentFromTheFirstLookup(): void
    {
        $this->assertFirstLookupIsTheStudentThatIsSaved(
            self::GRADUATION_PATH,
            'grSID',
            'usp_InsertIntoGradApps'
        );
    }

    private function assertEmailLookupIsNotAnOracle(string $path, string $studentIdBinding, string $procedureName): void
    {
        $enrolled = $this->postForm($path, self::ENROLLED_EMAIL);
        $enrolledStudentIds = $this->storedStudentIds($procedureName, $studentIdBinding);

        $unknown = $this->postForm($path, self::UNKNOWN_EMAIL);
        $unknownStudentIds = $this->storedStudentIds($procedureName, $studentIdBinding);

        $this->assertSame([self::ENROLLED_STUDENT_ID], $enrolledStudentIds);
        $this->assertSame([], $unknownStudentIds);
        $this->assertTrue($enrolled->isSuccessful());
        $this->assertSame(
            $this->clientVisibleResult($enrolled),
            $this->clientVisibleResult($unknown)
        );
    }

    private function assertFirstLookupIsTheStudentThatIsSaved(
        string $path,
        string $studentIdBinding,
        string $procedureName
    ): void {
        $stable = $this->postForm($path, self::ENROLLED_EMAIL);
        $this->insertEnrolledStudent();

        $this->removeStudentAfterNextRead();
        $racy = $this->postForm($path, self::ENROLLED_EMAIL);

        $this->assertSame(
            $this->clientVisibleResult($stable),
            $this->clientVisibleResult($racy)
        );
        $this->assertSame(
            [self::ENROLLED_STUDENT_ID],
            $this->storedStudentIds($procedureName, $studentIdBinding)
        );
    }

    private function postForm(string $path, string $email): TestResponse
    {
        DB::connection('evalforms')->flushQueryLog();

        return $this->withBasicAuth(self::FORMS_CLIENT_ID, self::FORMS_CLIENT_KEY)
            ->post($path, [
                'email' => $email,
                'received' => '2026-01-15',
            ]);
    }

    /**
     * @return array<int, string|null>
     */
    private function storedStudentIds(string $procedureName, string $studentIdBinding): array
    {
        $studentIds = [];

        foreach (DB::connection('evalforms')->getQueryLog() as $query) {
            if (! str_contains($query['query'], $procedureName)) {
                continue;
            }

            $studentIds[] = $query['bindings'][$studentIdBinding] ?? null;
        }

        return $studentIds;
    }

    private function clientVisibleResult(TestResponse $response): string
    {
        return $response->getStatusCode()."\n".$response->getContent();
    }

    private function removeStudentAfterNextRead(): void
    {
        $awaitingRead = true;

        DB::connection('ods')->listen(function ($query) use (&$awaitingRead) {
            if (! $awaitingRead || ! str_contains($query->sql, 'vw_Student_Unfiltered')) {
                return;
            }

            if (! str_starts_with(strtolower($query->sql), 'select')) {
                return;
            }

            $awaitingRead = false;
            DB::connection('ods')->table('vw_Student_Unfiltered')->delete();
        });
    }

    /**
     * Record the procedure call the controllers send, without SQL Server.
     * Connection::update still runs; pretend mode returns before the driver executes the procedure.
     */
    private function keepEvaluationWritesInMemory(): void
    {
        $connection = DB::connection('evalforms');
        $connection->enableQueryLog();

        $pretending = new ReflectionProperty($connection, 'pretending');
        $pretending->setValue($connection, true);
    }

    private function configureTestingEnvironment(): void
    {
        $variables = [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'JWT_SECRET' => 'jwt-secret-placeholder-not-a-real-secret',
            'CACHE_DRIVER' => 'array',
            'SESSION_DRIVER' => 'array',
            'DA_DB_DRIVER' => 'sqlite',
            'DA_DB_DATABASE' => ':memory:',
            'ODS_DB_DRIVER' => 'sqlite',
            'ODS_DB_DATABASE' => ':memory:',
            'EVALFORMS_DB_DRIVER' => 'sqlite',
            'EVALFORMS_DB_DATABASE' => ':memory:',
        ];

        foreach ($variables as $name => $value) {
            putenv($name.'='.$value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }

    private function createClientsTable(): void
    {
        Schema::connection('da')->create('clients', function (Blueprint $table) {
            $table->increments('id');
            $table->string('clientname');
            $table->string('clientid')->unique();
            $table->string('clienturl');
            $table->string('password');
            $table->json('permissions')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    private function createStudentView(): void
    {
        Schema::connection('ods')->create('vw_Student_Unfiltered', function (Blueprint $table) {
            $table->string('EMPLID')->primary();
            $table->string('Email')->nullable();
            $table->string('SID')->nullable();
        });
    }

    private function createFormsClient(): void
    {
        $client = new Client();
        $client->clientname = 'Forms client';
        $client->clienturl = 'https://forms.example.test';
        $client->clientid = self::FORMS_CLIENT_ID;
        $client->password = Hash::make(self::FORMS_CLIENT_KEY);
        $client->permissions = ['write_transactions'];
        $client->save();
    }

    private function insertEnrolledStudent(): void
    {
        DB::connection('ods')->table('vw_Student_Unfiltered')->updateOrInsert(
            ['EMPLID' => 'empl-100000001'],
            [
                'Email' => self::ENROLLED_EMAIL,
                'SID' => self::ENROLLED_STUDENT_ID,
            ]
        );
    }
}
