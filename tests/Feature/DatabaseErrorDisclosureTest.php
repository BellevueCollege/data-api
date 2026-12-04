<?php

namespace Tests\Feature;

use App\Models\Client;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PDO;
use Tests\TestCase;

/**
 * Rejected form writes must not return database connection details.
 *
 * The sqlsrv driver is not required here. Laravel builds the exception text
 * from the connection configuration when the statement fails, so each write
 * connection keeps its configured host, port, and database while a local PDO
 * rejects the stored-procedure statement.
 */
class DatabaseErrorDisclosureTest extends TestCase
{
    private const CLIENT_ID = 'form-writer-client';

    private const CLIENT_KEY = 'placeholder-client-key';

    private const PAYMENT_HOST = 'payments.internal.example';

    private const PAYMENT_PORT = '14331';

    private const PAYMENT_DATABASE = 'PaymentRows';

    private const EVALUATION_HOST = 'evaluations.internal.example';

    private const EVALUATION_PORT = '14332';

    private const EVALUATION_DATABASE = 'EvaluationRows';

    private const COPILOT_HOST = 'copilot.internal.example';

    private const COPILOT_PORT = '14333';

    private const COPILOT_DATABASE = 'CopilotQuestions';

    protected function setUp(): void
    {
        parent::setUp();

        // The api middleware group resolves the default jwt guard before basic auth.
        // The signing secret is only needed so that guard can be constructed.
        config(['jwt.secret' => 'placeholder-jwt-secret']);

        $this->useSqliteForClientRecords();
        $this->createFormWriterClient();
        $this->rejectWritesOn('pciforms', [
            'host' => self::PAYMENT_HOST,
            'port' => self::PAYMENT_PORT,
            'database' => self::PAYMENT_DATABASE,
        ]);
        $this->rejectWritesOn('evalforms', [
            'host' => self::EVALUATION_HOST,
            'port' => self::EVALUATION_PORT,
            'database' => self::EVALUATION_DATABASE,
        ]);
        $this->rejectWritesOn('copilot', [
            'host' => self::COPILOT_HOST,
            'port' => self::COPILOT_PORT,
            'database' => self::COPILOT_DATABASE,
        ]);
    }

    public function testPaymentTransactionWriteHidesDatabaseConnectionDetails(): void
    {
        $response = $this->withBasicAuth(self::CLIENT_ID, self::CLIENT_KEY)
            ->postJson('/api/v1/forms/pci/transaction', [
                'id' => 1001,
                'form_id' => 10,
                'status' => 'settled',
                'amount' => 25,
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'email' => 'ada@example.edu',
            ]);

        $this->assertRejectedWriteHidesConnection($response->getStatusCode(), $response->getContent(), [
            'connection' => 'pciforms',
            'host' => self::PAYMENT_HOST,
            'port' => self::PAYMENT_PORT,
            'database' => self::PAYMENT_DATABASE,
            'procedure' => 'usp_InsertTransactionDetails',
        ]);
    }

    public function testGraduationApplicationWriteHidesDatabaseConnectionDetails(): void
    {
        $response = $this->withBasicAuth(self::CLIENT_ID, self::CLIENT_KEY)
            ->postJson('/api/v1/forms/evaluations/graduation-application', [
                'sid' => 123456789,
                'quarter' => 'B901',
                'program_code' => '5AA',
                'diploma_name' => 'Ada Lovelace',
                'requirements_year' => '2019-2020',
                'entry_id' => 'entry-1',
                'is_update' => false,
            ]);

        $this->assertRejectedWriteHidesConnection($response->getStatusCode(), $response->getContent(), [
            'connection' => 'evalforms',
            'host' => self::EVALUATION_HOST,
            'port' => self::EVALUATION_PORT,
            'database' => self::EVALUATION_DATABASE,
            'procedure' => 'usp_InsertIntoGradApps',
        ]);
    }

    public function testTransferCreditEvaluationWriteHidesDatabaseConnectionDetails(): void
    {
        $response = $this->withBasicAuth(self::CLIENT_ID, self::CLIENT_KEY)
            ->postJson('/api/v1/forms/evaluations/transfer-credit-evaluation', [
                'sid' => 123456789,
                'program_code' => '5AA',
                'military' => false,
                'international_transcript' => true,
                'entry_id' => 'entry-2',
            ]);

        $this->assertRejectedWriteHidesConnection($response->getStatusCode(), $response->getContent(), [
            'connection' => 'evalforms',
            'host' => self::EVALUATION_HOST,
            'port' => self::EVALUATION_PORT,
            'database' => self::EVALUATION_DATABASE,
            'procedure' => 'usp_InsertIntoCreditReviews',
        ]);
    }

    public function testCopilotQuestionWriteHidesDatabaseConnectionDetails(): void
    {
        $response = $this->withBasicAuth(self::CLIENT_ID, self::CLIENT_KEY)
            ->postJson('/api/v1/copilot/userquestion', [
                'question' => 'Where is the registrar?',
            ]);

        $this->assertRejectedWriteHidesConnection($response->getStatusCode(), $response->getContent(), [
            'connection' => 'copilot',
            'host' => self::COPILOT_HOST,
            'port' => self::COPILOT_PORT,
            'database' => self::COPILOT_DATABASE,
            'procedure' => 'usp_InsertUserQuestions',
        ]);
    }

    /**
     * A rejected write is an error response that omits connection details and SQL.
     *
     * @param  array{connection: string, host: string, port: string, database: string, procedure: string}  $connection
     */
    private function assertRejectedWriteHidesConnection(int $statusCode, string $body, array $connection): void
    {
        $this->assertContains($statusCode, [500, 503], $body);

        $this->assertStringNotContainsString($connection['host'], $body);
        $this->assertStringNotContainsString($connection['port'], $body);
        $this->assertStringNotContainsString($connection['database'], $body);
        $this->assertStringNotContainsString('Connection: '.$connection['connection'], $body);
        $this->assertStringNotContainsString($connection['procedure'], $body);
    }

    /**
     * Client records live on the da connection. Tests keep that store local.
     */
    private function useSqliteForClientRecords(): void
    {
        config([
            'database.default' => 'da',
            'database.connections.da' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ]);

        DB::purge('da');

        Schema::connection('da')->create('clients', function (Blueprint $table) {
            $table->increments('id');
            $table->string('clientname');
            $table->string('clientid')->unique();
            $table->string('clienturl');
            $table->string('password');
            $table->json('permissions')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Basic-auth client allowed to post payment, evaluation, and copilot writes.
     */
    private function createFormWriterClient(): void
    {
        $client = new Client();
        $client->clientname = 'Form writer';
        $client->clientid = self::CLIENT_ID;
        $client->clienturl = 'https://forms.example';
        $client->password = Hash::make(self::CLIENT_KEY);
        $client->permissions = ['write_transactions', 'write_user_questions'];
        $client->save();
    }

    /**
     * Keep the configured sqlsrv target, and reject the statement locally.
     *
     * @param  array{host: string, port: string, database: string}  $target
     */
    private function rejectWritesOn(string $connectionName, array $target): void
    {
        config([
            "database.connections.{$connectionName}" => [
                'driver' => 'sqlsrv',
                'host' => $target['host'],
                'port' => $target['port'],
                'database' => $target['database'],
                'username' => 'placeholder-user',
                'password' => 'placeholder-password',
                'prefix' => '',
                'charset' => 'utf8',
            ],
        ]);

        DB::purge($connectionName);

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $connection = DB::connection($connectionName);
        $connection->setPdo($pdo);
        $connection->setReadPdo($pdo);
    }
}
