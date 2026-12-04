<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\User;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Contracts\Factory;
use Laravel\Socialite\Socialite;
use Laravel\Socialite\SocialiteManager;
use Tests\TestCase;

/**
 * Admin sign-in must keep the Entra account that was checked for the configured admin group.
 *
 * The Azure provider stores the token response, including group and role claims, and loads the
 * profile from Graph. Graph /me does not include groups. A second driver lookup exchanges the
 * code again, so the session has to belong to the account from the exchange that was allowed.
 */
class AdminEntraGroupCheckTest extends TestCase
{
    private const CONFIGURED_ADMIN_GROUP = '11111111-1111-4111-8111-111111111111';

    private const OTHER_GROUP = '22222222-2222-4222-8222-222222222222';

    private string $databasePath;

    private MockHandler $entraHttp;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $entraHistory = [];

    public function createApplication()
    {
        $this->configureTestEnvironment();

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['dataapi.admin_group' => self::CONFIGURED_ADMIN_GROUP]);
        $this->useSqliteDatabase();
        $this->installEntraHttpDouble();
    }

    protected function tearDown(): void
    {
        Socialite::clearResolvedInstances();
        if (isset($this->databasePath) && is_file($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();
    }

    public function testOrdinaryEntraAccountCannotStartAnAdminSessionOrCreateCredentials(): void
    {
        $account = $this->account('ordinary-user', 'Ordinary User', 'ordinary.user@college.test', [
            'groups' => [self::OTHER_GROUP],
        ]);

        $this->assertCallbackRejects($account);
        $this->assertCannotCreatePrivilegedClient();
    }

    public function testAccountInADifferentGroupCannotStartAnAdminSession(): void
    {
        $account = $this->account('other-group-user', 'Other Group User', 'other.group@college.test', [
            'groups' => [self::OTHER_GROUP, '33333333-3333-4333-8333-333333333333'],
        ]);

        $this->assertCallbackRejects($account);
    }

    public function testUnrelatedAppRoleCannotStartAnAdminSession(): void
    {
        $account = $this->account('role-user', 'Role User', 'role.user@college.test', [
            'roles' => ['Directory.Read'],
        ]);

        $this->assertCallbackRejects($account);
    }

    public function testLoginIsRejectedWhenAdminGroupIsNotConfigured(): void
    {
        config(['dataapi.admin_group' => null]);
        $account = $this->account('unconfigured-user', 'Unconfigured User', 'unconfigured.user@college.test', [
            'groups' => [self::CONFIGURED_ADMIN_GROUP],
            'roles' => [self::CONFIGURED_ADMIN_GROUP],
        ]);

        $this->assertCallbackRejects($account);
    }

    public function testTokenSubjectThatDiffersFromGraphProfileCannotStartAnAdminSession(): void
    {
        $account = $this->account('graph-profile', 'Graph Profile', 'graph.profile@college.test', [
            'groups' => [self::CONFIGURED_ADMIN_GROUP],
            'tokenSubject' => 'token-subject',
        ]);

        $this->assertCallbackRejects($account);
        $this->assertFalse(User::query()->where('azure_id', 'token-subject')->exists());
        $this->assertCannotCreatePrivilegedClient();
    }

    public function testConfiguredAdminGroupMemberBecomesThatSameUser(): void
    {
        $account = $this->memberAccount();

        $callback = $this->finishLogin($account);
        $callback->assertRedirect(route('admin.index'));

        $this->assertSame([$account['id']], User::query()->pluck('azure_id')->all());
        $stored = User::query()->where('azure_id', $account['id'])->firstOrFail();
        $this->assertSame($account['email'], $stored->email);
        $this->assertSame($account['name'], $stored->name);

        $adminPage = $this->openAdminAs($callback);
        $adminPage->assertOk();
        $signedIn = Auth::guard('admin')->user();
        $this->assertSame($account['id'], $signedIn->azure_id);
        $this->assertSame($account['email'], $signedIn->email);
        $this->assertSame($stored->id, $signedIn->getAuthIdentifier());
    }

    public function testSecondEntraLookupCannotReplaceTheAuthorizedAdmin(): void
    {
        $member = $this->memberAccount();
        $outsider = $this->account('second-lookup', 'Second Lookup', 'second.lookup@college.test', [
            'groups' => [self::OTHER_GROUP],
        ]);

        $this->enqueueEntraAccount($member);
        $this->enqueueEntraAccount($outsider);

        $state = $this->beginEntraLogin();
        $callback = $this->get($this->adminUrl('admin/login/callback?'.http_build_query([
            'code' => 'placeholder-authorization-code',
            'state' => $state,
        ])));

        $callback->assertRedirect(route('admin.index'));
        $this->assertCount(2, $this->entraHistory);
        $this->assertSame(2, count($this->entraHttp));
        $this->assertSame([$member['id']], User::query()->pluck('azure_id')->all());
        $this->assertFalse(User::query()->where('azure_id', $outsider['id'])->exists());

        $adminPage = $this->openAdminAs($callback);
        $adminPage->assertOk();
        $this->assertSame($member['id'], Auth::guard('admin')->user()->azure_id);
        $this->assertSame($member['email'], Auth::guard('admin')->user()->email);
    }

    public function testAuthorizedAdminCanIssueStudentEmployeeAndTransactionCredentials(): void
    {
        $account = $this->memberAccount();
        $callback = $this->finishLogin($account);
        $callback->assertRedirect(route('admin.index'));

        $issued = $this->issueClient($callback, [
            'read_student_data',
            'read_employee_data',
            'write_transactions',
        ]);

        $client = Client::query()->where('clientid', $issued['clientid'])->firstOrFail();
        $this->assertSame(
            ['read_student_data', 'read_employee_data', 'write_transactions'],
            $client->permissions
        );
        $this->assertSame(
            User::query()->where('azure_id', $account['id'])->value('id'),
            $client->created_by
        );

        $denied = $this->issueClient($callback, []);
        $this->assertSame([], Client::query()->where('clientid', $denied['clientid'])->firstOrFail()->permissions);

        $token = $this->tokenFor($issued);
        $student = $this->getWithBearer('v1/internal/student/ordinary.user', $token);
        $employee = $this->getWithBearer('v1/internal/employee/ordinary.user', $token);
        $this->assertNotContains($student->getStatusCode(), [401, 403]);
        $this->assertNotContains($employee->getStatusCode(), [401, 403]);

        $payment = $this->postBasic('v1/forms/pci/transaction', ['id' => 1, 'form_id' => 1], $issued);
        $graduation = $this->postBasic('v1/forms/evaluations/graduation-application', [], $issued);
        $transfer = $this->postBasic('v1/forms/evaluations/transfer-credit-evaluation', [], $issued);
        $this->assertNotContains($payment->getStatusCode(), [401, 403]);
        $this->assertNotContains($graduation->getStatusCode(), [401, 403]);
        $this->assertNotContains($transfer->getStatusCode(), [401, 403]);

        $deniedToken = $this->tokenFor($denied);
        $this->getWithBearer('v1/internal/student/ordinary.user', $deniedToken)->assertForbidden();
        $this->getWithBearer('v1/internal/employee/ordinary.user', $deniedToken)->assertForbidden();
        $this->postBasic('v1/forms/pci/transaction', ['id' => 1, 'form_id' => 1], $denied)->assertForbidden();
        $this->postBasic('v1/forms/evaluations/graduation-application', [], $denied)->assertForbidden();
        $this->postBasic('v1/forms/evaluations/transfer-credit-evaluation', [], $denied)->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{id: string, name: string, email: string, groups: array<int, string>, roles: array<int, string>, tokenSubject: string}
     */
    private function account(string $id, string $name, string $email, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'name' => $name,
            'email' => $email,
            'groups' => [],
            'roles' => [],
            'tokenSubject' => $id,
        ], $overrides);
    }

    /**
     * @return array{id: string, name: string, email: string, groups: array<int, string>, roles: array<int, string>, tokenSubject: string}
     */
    private function memberAccount(): array
    {
        return $this->account('admin-member', 'Admin Member', 'admin.member@college.test', [
            'groups' => [self::OTHER_GROUP, self::CONFIGURED_ADMIN_GROUP],
        ]);
    }

    /**
     * @param  array{id: string, name: string, email: string, groups: array<int, string>, roles: array<int, string>, tokenSubject: string}  $account
     */
    private function assertCallbackRejects(array $account): TestResponse
    {
        $callback = $this->finishLogin($account);
        $callback->assertForbidden();
        $this->assertSame(0, User::query()->count());
        $this->assertFalse(User::query()->where('azure_id', $account['id'])->exists());
        $this->assertFalse(User::query()->where('azure_id', $account['tokenSubject'])->exists());
        $this->assertFalse(User::query()->where('email', $account['email'])->exists());

        $adminPage = $this->openAdminAs($callback);
        $this->assertNotSame(200, $adminPage->getStatusCode());

        return $callback;
    }

    private function assertCannotCreatePrivilegedClient(): void
    {
        $this->post($this->adminUrl('admin/client/add'), [
            '_token' => csrf_token(),
            'clientname' => 'Unauthorized client',
            'clienturl' => 'https://unauthorized.example.test',
            'permissions' => ['read_student_data', 'read_employee_data', 'write_transactions'],
        ]);

        $this->assertSame(0, Client::query()->count());
        $this->assertSame(0, User::query()->count());
    }

    /**
     * @param  array{id: string, name: string, email: string, groups: array<int, string>, roles: array<int, string>, tokenSubject: string}  $account
     */
    private function finishLogin(array $account): TestResponse
    {
        $this->enqueueEntraAccount($account);
        $queued = count($this->entraHttp);
        $state = $this->beginEntraLogin();
        $this->assertSame($queued, count($this->entraHttp));

        $callback = $this->get($this->adminUrl('admin/login/callback?'.http_build_query([
            'code' => 'placeholder-authorization-code',
            'state' => $state,
        ])));
        $this->assertEntraExchangeRanOnce();

        return $callback;
    }

    private function beginEntraLogin(): string
    {
        $login = $this->get($this->adminUrl('admin/login'));
        $login->assertRedirect();
        $location = (string) $login->headers->get('Location');
        $this->assertStringContainsString('login.microsoftonline.com', $location);
        $this->assertStringContainsString('/oauth2/v2.0/authorize', $location);

        $query = [];
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('state', $query);
        $this->retainSession($login);

        return $query['state'];
    }

    /**
     * @param  array<int, string>  $permissions
     * @return array{clientid: string, clientkey: string}
     */
    private function issueClient(TestResponse $previous, array $permissions): array
    {
        $adminPage = $this->openAdminAs($previous);
        $adminPage->assertOk();
        $token = csrf_token();
        $this->retainSession($adminPage);

        $created = $this->post($this->adminUrl('admin/client/add'), [
            '_token' => $token,
            'clientname' => 'Records client '.count($permissions),
            'clienturl' => 'https://records.example.test',
            'permissions' => $permissions,
        ]);

        return $this->readIssuedClientCredentials($created);
    }

    /**
     * @return array{clientid: string, clientkey: string}
     */
    private function readIssuedClientCredentials(TestResponse $response): array
    {
        $response->assertOk();
        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR);
        $clientId = $document->getElementById('client-id')?->getAttribute('value');
        $clientKey = $document->getElementById('client-key')?->getAttribute('value');
        $this->assertNotSame('', (string) $clientId);
        $this->assertNotSame('', (string) $clientKey);

        return ['clientid' => $clientId, 'clientkey' => $clientKey];
    }

    /**
     * @param  array{clientid: string, clientkey: string}  $credentials
     */
    private function tokenFor(array $credentials): string
    {
        $this->isolateApiRequest();
        $login = $this->postJson($this->apiUrl('v1/internal/auth/login'), [
            'clientid' => $credentials['clientid'],
            'clientkey' => $credentials['clientkey'],
        ]);
        $login->assertOk();
        $token = $login->json('access_token');
        $this->assertIsString($token);

        return $token;
    }

    /**
     * @param  array{clientid: string, clientkey: string}  $credentials
     */
    private function basicAuthorization(array $credentials): string
    {
        return 'Basic '.base64_encode($credentials['clientid'].':'.$credentials['clientkey']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{clientid: string, clientkey: string}  $credentials
     */
    private function postBasic(string $path, array $data, array $credentials): TestResponse
    {
        $this->isolateApiRequest();

        return $this->post($this->apiUrl($path), $data, [
            'Authorization' => $this->basicAuthorization($credentials),
        ]);
    }

    private function getWithBearer(string $path, string $token): TestResponse
    {
        $this->isolateApiRequest();

        return $this->get($this->apiUrl($path), [
            'Authorization' => 'Bearer '.$token,
        ]);
    }

    /**
     * API calls must not reuse the admin session cookie or a basic-auth user
     * left on the session guard by an earlier request in this process.
     */
    private function isolateApiRequest(): void
    {
        Auth::forgetGuards();
        Auth::shouldUse('api');
        $this->defaultCookies = [];
        $session = app('session');
        if (! $session->isStarted()) {
            $session->start();
        }
        $session->invalidate();
    }

    private function openAdminAs(TestResponse $previous): TestResponse
    {
        $this->retainSession($previous);

        return $this->get($this->adminUrl('admin'));
    }

    private function retainSession(TestResponse $response): void
    {
        Auth::forgetGuards();
        $cookieName = (string) config('session.cookie');
        $cookie = $response->getCookie($cookieName);
        if ($cookie !== null) {
            $this->withCookie($cookieName, $cookie->getValue());
        }

        $session = app('session');
        if ($session->isStarted()) {
            $session->flush();
        }
    }

    private function assertEntraExchangeRanOnce(): void
    {
        $this->assertCount(2, $this->entraHistory);
        $tokenRequest = $this->entraHistory[0]['request'];
        $graphRequest = $this->entraHistory[1]['request'];
        $this->assertSame('POST', $tokenRequest->getMethod());
        $this->assertStringContainsString('/oauth2/v2.0/token', (string) $tokenRequest->getUri());
        $this->assertSame('GET', $graphRequest->getMethod());
        $this->assertSame('https://graph.microsoft.com/v1.0/me', (string) $graphRequest->getUri());
    }

    /**
     * @param  array{id: string, name: string, email: string, groups: array<int, string>, roles: array<int, string>, tokenSubject: string}  $account
     */
    private function enqueueEntraAccount(array $account): void
    {
        $claims = [
            'oid' => $account['tokenSubject'],
            'preferred_username' => $account['email'],
            'groups' => $account['groups'],
            'roles' => $account['roles'],
        ];
        $jwt = $this->unsignedJwt($claims);
        $token = [
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'scope' => 'User.Read',
            'access_token' => $jwt,
            'id_token' => $jwt,
        ];
        $profile = [
            'id' => $account['id'],
            'displayName' => $account['name'],
            'userPrincipalName' => $account['email'],
            'mail' => $account['email'],
        ];

        $this->entraHttp->append(
            new Response(200, ['Content-Type' => 'application/json'], json_encode($token)),
            new Response(200, ['Content-Type' => 'application/json'], json_encode($profile)),
        );
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function unsignedJwt(array $claims): string
    {
        $header = $this->base64Url((string) json_encode(['alg' => 'none', 'typ' => 'JWT']));
        $payload = $this->base64Url((string) json_encode($claims));

        return $header.'.'.$payload.'.unsigned-test-signature';
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function installEntraHttpDouble(): void
    {
        $this->entraHistory = [];
        $this->entraHttp = new MockHandler();
        $stack = HandlerStack::create($this->entraHttp);
        $stack->push(Middleware::history($this->entraHistory));
        $httpClient = new GuzzleClient(['handler' => $stack]);

        $socialite = $this->app->make(Factory::class);
        $this->assertInstanceOf(SocialiteManager::class, $socialite);
        Socialite::swap(new FreshAzureProviderFactory($socialite, $httpClient));
    }

    private function useSqliteDatabase(): void
    {
        $this->databasePath = tempnam(sys_get_temp_dir(), 'data-api-admin-');
        $connection = [
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
            'foreign_key_constraints' => false,
        ];
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => $connection,
            'database.connections.da' => $connection,
        ]);
        DB::purge('sqlite');
        DB::purge('da');

        Schema::create('users', function ($table) {
            $table->id();
            $table->string('azure_id')->unique();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamps();
        });
        Schema::create('clients', function ($table) {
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

    private function configureTestEnvironment(): void
    {
        $values = [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'true',
            'APP_KEY' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'APP_NAME' => 'DataAPI',
            'APP_URL' => 'http://internal.localhost.test',
            'API_INTERNAL_DOMAIN' => 'internal.localhost.test',
            'ADMIN_GROUP' => self::CONFIGURED_ADMIN_GROUP,
            'AZURE_CLIENT_ID' => 'placeholder-azure-client-id',
            'AZURE_CLIENT_SECRET' => 'placeholder-azure-client-secret',
            'AZURE_TENANT_ID' => 'placeholder-tenant',
            'AZURE_REDIRECT_URI' => 'http://internal.localhost.test/admin/login/callback',
            'SESSION_DRIVER' => 'array',
            'CACHE_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'JWT_SECRET' => 'placeholder-jwt-secret-for-tests-only',
            'BCRYPT_ROUNDS' => '4',
        ];

        foreach ($values as $name => $value) {
            putenv($name.'='.$value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }

    private function adminUrl(string $path): string
    {
        return 'http://'.config('dataapi.api_internal_domain').'/'.ltrim($path, '/');
    }

    private function apiUrl(string $path): string
    {
        return 'http://'.config('dataapi.api_internal_domain').'/api/'.ltrim($path, '/');
    }
}

/**
 * Builds a new Azure provider for every driver() call and points it at the test HTTP handler.
 *
 * Socialite caches a driver for the process. A second lookup has to exchange the code again
 * instead of reusing the first profile.
 */
final class FreshAzureProviderFactory implements Factory
{
    public function __construct(
        private SocialiteManager $socialite,
        private GuzzleClient $httpClient,
    ) {
    }

    public function driver($driver = null)
    {
        $this->socialite->forgetDrivers();
        $provider = $this->socialite->driver($driver);
        $provider->setHttpClient($this->httpClient);

        return $provider;
    }
}
