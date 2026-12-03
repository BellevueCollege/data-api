<?php

namespace Tests\Feature;

use App\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * TrimStrings and ConvertEmptyStringsToNull copy each input key once per nested value.
 * A single long key holding a modest array has to be rejected before the route runs.
 */
class AmplifiedJsonKeyTest extends TestCase
{
    /**
     * U+00E8 is two UTF-8 bytes, so the decoded key is 394,998 bytes.
     * One hundred child indexes then push the copied key bytes past 20 MiB.
     */
    private const KEY_CHARACTER_COUNT = 197499;

    private const ARRAY_ITEM_COUNT = 100;

    /**
     * Largest body, in bytes, that still counts as an ordinary request.
     * The default nginx client_max_body_size is 1 MiB, and this payload stays under it.
     */
    private const ORDINARY_BODY_BYTE_LIMIT = 1048576;

    /**
     * @return array<string, array{0: class-string}>
     */
    public static function globalTransformMiddlewareProvider(): array
    {
        return [
            'trim strings' => [TrimStrings::class],
            'convert empty strings to null' => [ConvertEmptyStringsToNull::class],
        ];
    }

    #[DataProvider('globalTransformMiddlewareProvider')]
    public function testGlobalMiddlewareRejectsAmplifiedJson(string $middlewareClass): void
    {
        $body = $this->amplifiedJsonBody();
        $request = $this->jsonRequest('/api/v1/auth/login', $body);
        $reachedNext = false;

        try {
            (new $middlewareClass())->handle($request, function () use (&$reachedNext) {
                $reachedNext = true;

                return null;
            });
        } catch (PostTooLargeException $exception) {
            $this->assertFalse($reachedNext);
            $this->assertSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $exception->getStatusCode());

            return;
        }

        $this->fail($middlewareClass.' accepted a JSON body that amplifies key copies.');
    }

    #[DataProvider('globalTransformMiddlewareProvider')]
    public function testGlobalMiddlewareAllowsOrdinaryJson(string $middlewareClass): void
    {
        $body = json_encode([
            'clientid' => 'example-client',
            'clientkey' => 'example-key',
        ]);
        $request = $this->jsonRequest('/api/v1/auth/login', $body);
        $reachedNext = false;

        (new $middlewareClass())->handle($request, function () use (&$reachedNext) {
            $reachedNext = true;

            return null;
        });

        $this->assertTrue($reachedNext);
    }

    #[DataProvider('globalTransformMiddlewareProvider')]
    public function testGlobalMiddlewareRejectsAmplifiedFormBody(string $middlewareClass): void
    {
        $this->assertAmplifiedParameterBagIsRejected($middlewareClass, 'POST');
    }

    #[DataProvider('globalTransformMiddlewareProvider')]
    public function testGlobalMiddlewareRejectsAmplifiedQueryString(string $middlewareClass): void
    {
        $this->assertAmplifiedParameterBagIsRejected($middlewareClass, 'GET');
    }

    /**
     * Anonymous clients can post this body to the public login route.
     * TrimStrings and ConvertEmptyStringsToNull run before the route throttle,
     * so this body has to be refused with 413 before routing continues.
     */
    public function testUnauthenticatedLoginRejectsAmplifiedJson(): void
    {
        $body = $this->amplifiedJsonBody();

        $response = $this->call(
            'POST',
            '/api/v1/auth/login',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_LENGTH' => (string) strlen($body),
            ],
            $body
        );

        $response->assertStatus(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
    }

    /**
     * A normal login body must keep moving through the same middleware.
     */
    public function testOrdinaryLoginJsonIsNotRejectedForKeySize(): void
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'clientid' => 'example-client',
            'clientkey' => 'example-key',
        ]);

        $this->assertNotSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $response->getStatusCode());
    }

    private function amplifiedJsonBody(): string
    {
        $key = str_repeat("\u{00E8}", self::KEY_CHARACTER_COUNT);
        $body = json_encode(
            [$key => array_fill(0, self::ARRAY_ITEM_COUNT, 0)],
            JSON_UNESCAPED_UNICODE
        );

        $this->assertIsString($body);
        $this->assertLessThan(self::ORDINARY_BODY_BYTE_LIMIT, strlen($body));

        return $body;
    }

    /**
     * Form and query values reach the same key walk once PHP has parsed them.
     */
    private function assertAmplifiedParameterBagIsRejected(string $middlewareClass, string $method): void
    {
        $key = str_repeat("\u{00E8}", self::KEY_CHARACTER_COUNT);
        $parameters = [$key => array_fill(0, self::ARRAY_ITEM_COUNT, 0)];
        $request = Request::create('/api/v1/auth/login', $method, $parameters);
        $reachedNext = false;

        try {
            (new $middlewareClass())->handle($request, function () use (&$reachedNext) {
                $reachedNext = true;

                return null;
            });
        } catch (PostTooLargeException $exception) {
            $this->assertFalse($reachedNext);
            $this->assertSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $exception->getStatusCode());

            return;
        }

        $this->fail($middlewareClass.' accepted an amplified '.$method.' parameter bag.');
    }

    private function jsonRequest(string $uri, string $body): Request
    {
        return Request::create(
            $uri,
            'POST',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_LENGTH' => (string) strlen($body),
            ],
            $body
        );
    }
}
