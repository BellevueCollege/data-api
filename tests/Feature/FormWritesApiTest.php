<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\ApiFeatureTestCase;

/**
 * Copilot write endpoints with HTTP basic auth and client permissions.
 */
class FormWritesApiTest extends ApiFeatureTestCase
{
    /**
     * @param  list<string>  $expectedParams  SQL Server @Name values (e.g. Question)
     */
    private function assertStoredProcedureCall(string $sql, string $procedure, array $expectedParams): void
    {
        $this->assertStringStartsWith('EXEC ['.$procedure.']', $sql);
        $this->assertSame(1, substr_count($sql, ';'));
        $this->assertStringEndsWith(';', $sql);
        $this->assertStringNotContainsString(',;', $sql);

        preg_match_all('/@([A-Za-z0-9_]+)\s*=\s*:([A-Za-z0-9_]+)/', $sql, $matches, PREG_SET_ORDER);

        $actualNames = array_map(fn (array $match): string => $match[1], $matches);
        sort($actualNames);
        $expectedSorted = $expectedParams;
        sort($expectedSorted);

        $this->assertSame($expectedSorted, $actualNames);
    }

    /**
     * @param  list<string>  $expectedParams
     * @param  array<string, mixed>  $expectedBindings
     */
    private function expectStoredProcedureUpdate(
        string $connectionName,
        string $procedure,
        array $expectedParams,
        array $expectedBindings,
    ): void {
        $connection = Mockery::mock();
        $connection->shouldReceive('update')
            ->once()
            ->with(
                Mockery::on(function (string $sql) use ($procedure, $expectedParams): bool {
                    $this->assertStoredProcedureCall($sql, $procedure, $expectedParams);

                    return true;
                }),
                Mockery::on(function (array $bindings) use ($expectedBindings): bool {
                    foreach ($expectedBindings as $key => $value) {
                        $this->assertArrayHasKey($key, $bindings);
                        $this->assertSame($value, $bindings[$key], "Binding [{$key}] mismatch");
                    }

                    return true;
                })
            )
            ->andReturn(1);

        DB::shouldReceive('connection')->with($connectionName)->andReturn($connection);
    }

    public function test_copilot_user_question_returns_403_without_write_user_questions_permission(): void
    {
        $client = $this->createApiClient(['read_directory_data']);

        $this->withBasicAuth($client->clientid, self::DEFAULT_CLIENT_KEY)
            ->postJson('/api/v1/copilot/userquestion', ['question' => 'Hello'])
            ->assertForbidden();
    }

    public function test_copilot_user_question_writes_question_via_stored_procedure(): void
    {
        $client = $this->createApiClient(['write_user_questions']);

        $this->expectStoredProcedureUpdate(
            'copilot',
            'usp_InsertUserQuestions',
            ['Question'],
            ['Question' => 'Hello from Copilot']
        );

        $this->withBasicAuth($client->clientid, self::DEFAULT_CLIENT_KEY)
            ->postJson('/api/v1/copilot/userquestion', ['question' => 'Hello from Copilot'])
            ->assertOk()
            ->assertJsonFragment(['message' => 'Transaction successfully written to database.']);
    }

    public function test_copilot_user_question_test_endpoint_does_not_write_to_database(): void
    {
        $client = $this->createApiClient(['write_user_questions']);

        DB::shouldReceive('connection')->with('copilot')->never();

        $this->withBasicAuth($client->clientid, self::DEFAULT_CLIENT_KEY)
            ->postJson('/api/v1/copilot/userquestion/test', ['question' => 'Hello'])
            ->assertOk()
            ->assertJsonFragment(['NOTHING ACTUALLY WRITTEN TO DATABASE!'])
            ->assertJsonPath('data.question', 'Hello');
    }

    public function test_copilot_user_question_test_endpoint_returns_422_when_question_is_too_long(): void
    {
        $client = $this->createApiClient(['write_user_questions']);

        $this->withBasicAuth($client->clientid, self::DEFAULT_CLIENT_KEY)
            ->postJson('/api/v1/copilot/userquestion/test', [
                'question' => str_repeat('a', 4001),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['question']);
    }

    public function test_copilot_user_question_returns_422_when_question_is_too_long(): void
    {
        $client = $this->createApiClient(['write_user_questions']);

        $this->withBasicAuth($client->clientid, self::DEFAULT_CLIENT_KEY)
            ->postJson('/api/v1/copilot/userquestion', [
                'question' => str_repeat('a', 4001),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['question']);
    }

    public function test_copilot_user_question_returns_503_when_stored_procedure_fails(): void
    {
        Log::spy();
        $client = $this->createApiClient(['write_user_questions']);

        $connection = Mockery::mock();
        $connection->shouldReceive('update')->once()->andThrow(new \RuntimeException('procedure failed'));
        DB::shouldReceive('connection')->with('copilot')->andReturn($connection);

        $response = $this->withBasicAuth($client->clientid, self::DEFAULT_CLIENT_KEY)
            ->postJson('/api/v1/copilot/userquestion', ['question' => 'Hello'])
            ->assertStatus(503)
            ->assertExactJson(['message' => 'Database Error']);

        $this->assertStringNotContainsString('procedure failed', $response->getContent());

        Log::shouldHaveReceived('warning')
            ->once()
            ->with(
                'Copilot user question write failed',
                [
                    'connection' => 'copilot',
                    'message' => 'procedure failed',
                ]
            );
    }
}
