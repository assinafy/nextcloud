<?php

declare(strict_types=1);

namespace OCA\Assinafy\Tests\Unit;

use OCA\Assinafy\Exception\AssinafyException;
use OCA\Assinafy\Listener\UserDeletedListener;
use OCA\Assinafy\Service\ConfigService;
use OCA\Assinafy\Service\OAuthService;
use OCA\Assinafy\Service\SessionStore;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Http\Client\LocalServerException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\Security\ICrypto;
use OCP\Security\ISecureRandom;
use OCP\User\Events\BeforeUserDeletedEvent;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

final class OAuthServiceTest extends TestCase
{
    private const NOW = 1800000000;

    /** @var array<string, string> */
    private array $userValues;
    private bool $failWrites;
    private bool $failReload;
    /** @var list<array{string, string, array<string, mixed>}> */
    private array $requests;
    /** @var list<string> */
    private array $events;
    private IClient $client;
    private OAuthService $oauth;

    protected function setUp(): void
    {
        $this->userValues = [];
        $this->failWrites = false;
        $this->failReload = false;
        $this->requests = [];
        $this->events = [];

        $appConfig = $this->createStub(IAppConfig::class);
        $appConfig->method('getValueString')->willReturn('public-client');

        $userConfig = $this->createStub(IUserConfig::class);
        $userConfig->method('clearCache')->willReturnCallback(function (): void {
            if ($this->failReload) {
                throw new RuntimeException('Synthetic cache failure.');
            }
        });
        $userConfig->method('getValueString')->willReturnCallback(
            fn (string $userId, string $app, string $key, string $default = ''): string => $this->userValues["{$userId}:{$app}:{$key}"] ?? $default,
        );
        $userConfig->method('setValueString')->willReturnCallback(
            function (string $userId, string $app, string $key, string $value): void {
                if ($this->failWrites) {
                    throw new RuntimeException('Synthetic storage failure.');
                }
                $this->events[] = 'write:' . $key;
                $this->userValues["{$userId}:{$app}:{$key}"] = $value;
            },
        );
        $userConfig->method('deleteUserConfig')->willReturnCallback(
            function (string $userId, string $app, string $key): void {
                $this->events[] = 'delete:' . $key;
                unset($this->userValues["{$userId}:{$app}:{$key}"]);
            },
        );
        $userConfig->method('isSensitive')->willReturn(true);
        $crypto = $this->createStub(ICrypto::class);
        $crypto->method('encrypt')->willReturnArgument(0);
        $crypto->method('decrypt')->willReturnArgument(0);

        $user = $this->createStub(IUser::class);
        $user->method('getUID')->willReturn('nextcloud-user');
        $userSession = $this->createStub(IUserSession::class);
        $userSession->method('getUser')->willReturn($user);

        $locking = $this->createStub(ILockingProvider::class);
        $locking->method('acquireLock')->willReturnCallback(function (string $path): void {
            // Nextcloud's file_locks.key column holds 64 characters.
            self::assertLessThanOrEqual(64, strlen($path));
            $this->events[] = 'lock';
        });
        $locking->method('releaseLock')->willReturnCallback(function (): void {
            $this->events[] = 'unlock';
        });

        $this->client = $this->createStub(IClient::class);
        $clients = $this->createStub(IClientService::class);
        $clients->method('newClient')->willReturn($this->client);
        $timeFactory = $this->createStub(ITimeFactory::class);
        $timeFactory->method('getTime')->willReturn(self::NOW);

        $urlGenerator = $this->createStub(IURLGenerator::class);
        $urlGenerator->method('linkToRouteAbsolute')->willReturn('https://cloud.example.invalid/apps/assinafy/oauth/callback');
        $secureRandom = $this->createStub(ISecureRandom::class);
        $secureRandom->method('generate')->willReturnCallback(static fn (int $length): string => str_repeat('A', $length));

        $this->oauth = new OAuthService(
            new ConfigService($appConfig),
            new SessionStore($this->createStub(IConfig::class), $crypto, $userConfig),
            $clients,
            $urlGenerator,
            $userSession,
            $locking,
            $timeFactory,
            $secureRandom,
        );
    }

    #[Test]
    public function authorizationUsesOnlyRequiredScopesAndThePinnedResourceIssuer(): void
    {
        $this->respondWith([
            $this->response(200, [
                'issuer' => OAuthService::ISSUER,
                'authorization_endpoint' => OAuthService::ISSUER . '/oauth/authorize',
                'token_endpoint' => OAuthService::API_BASE . '/oauth/token',
                'revocation_endpoint' => OAuthService::API_BASE . '/oauth/revoke',
            ]),
            $this->response(200, [
                'resource' => OAuthService::API_ORIGIN,
                'authorization_servers' => [OAuthService::ISSUER],
            ]),
        ]);

        parse_str((string) parse_url($this->oauth->authorizationUrl(), PHP_URL_QUERY), $query);

        self::assertSame(implode(' ', OAuthService::SCOPES), $query['scope']);
        self::assertStringNotContainsString('templates:', $query['scope']);
        self::assertSame(OAuthService::API_ORIGIN, $query['resource']);
    }

    #[Test]
    public function resourceDiscoveryRejectsAnUntrustedAuthorizationServer(): void
    {
        $this->respondWith([
            $this->response(200, [
                'issuer' => OAuthService::ISSUER,
                'authorization_endpoint' => OAuthService::ISSUER . '/oauth/authorize',
                'token_endpoint' => OAuthService::API_BASE . '/oauth/token',
                'revocation_endpoint' => OAuthService::API_BASE . '/oauth/revoke',
            ]),
            $this->response(200, [
                'resource' => OAuthService::API_ORIGIN,
                'authorization_servers' => ['https://identity.example.invalid'],
            ]),
        ]);

        $this->expectException(AssinafyException::class);
        $this->oauth->authorizationUrl();
    }

    #[Test]
    public function cacheReloadFailureReleasesTheUserLock(): void
    {
        $this->failReload = true;
        try {
            $this->oauth->invalidate();
            self::fail('Cache reload failure was hidden.');
        } catch (RuntimeException $error) {
            self::assertSame('Synthetic cache failure.', $error->getMessage());
            self::assertSame(['lock', 'unlock'], $this->events);
        }
    }

    #[Test]
    public function anOldUnauthorizedResponseCannotRefreshOrDeleteAReplacementSession(): void
    {
        $this->put('oauth_session', ['accessToken' => 'new-access'] + $this->session());
        self::assertSame('new-access', $this->oauth->refresh(true, 'old-access')['accessToken']);
        $this->oauth->invalidate('old-access');
        self::assertArrayHasKey($this->key('oauth_session'), $this->userValues);
        self::assertSame([], $this->requests);
        self::assertSame(['lock', 'unlock', 'lock', 'unlock'], $this->events);
    }

    private function pendingAttempt(): void
    {
        $this->put('oauth_attempt', [
            'state' => 'expected-state',
            'verifier' => 'verifier',
            'createdAt' => self::NOW,
            'redirectUri' => 'https://cloud.example.invalid/apps/assinafy/oauth/callback',
            'resource' => OAuthService::API_ORIGIN,
            'tokenEndpoint' => OAuthService::API_ORIGIN . '/oauth/token',
            'revocationEndpoint' => OAuthService::API_ORIGIN . '/oauth/revoke',
        ]);
    }

    #[Test]
    public function connectionRefreshAndDisconnectUseTheLatestGrant(): void
    {
        $this->pendingAttempt();
        $tokens = ['token_type' => 'Bearer', 'expires_in' => 3600, 'scope' => 'openid documents:read account:read'];
        $this->respondWith([
            $this->response(200, ['access_token' => 'initial', 'refresh_token' => 'first'] + $tokens),
            $this->response(200, ['sub' => 'example', 'name' => 'Example User', 'email' => 'user@example.invalid']),
            $this->response(200, ['status' => 200, 'data' => [['id' => 'account', 'name' => 'Example Workspace']]]),
            $this->response(200, ['access_token' => 'replacement', 'refresh_token' => 'second'] + $tokens),
            $this->response(200, []),
        ]);
        $session = $this->oauth->complete('expected-state', 'authorization-code', OAuthService::ISSUER);
        self::assertSame('account', $session['accountId']);
        self::assertSame(['openid', 'documents:read', 'account:read'], $session['scopes']);
        self::assertArrayNotHasKey($this->key('oauth_attempt'), $this->userValues);
        self::assertSame('initial', $this->oauth->accessToken());
        $this->oauth->refresh(true, 'initial');
        self::assertSame('replacement', $this->oauth->accessToken());
        $this->oauth->disconnect();
        self::assertNull($this->oauth->session());
        parse_str($this->requests[3][2]['body'], $refresh);
        parse_str($this->requests[4][2]['body'], $revoke);
        self::assertSame('first', $refresh['refresh_token']);
        self::assertSame('second', $revoke['token']);
    }

    #[Test]
    public function malformedWorkspaceIdentityCannotCreateASession(): void
    {
        $this->pendingAttempt();
        $this->respondWith([
            $this->response(200, ['access_token' => 'access', 'refresh_token' => 'refresh', 'expires_in' => 3600, 'token_type' => 'Bearer']),
            $this->response(200, ['sub' => 'example']),
            $this->response(200, ['status' => 200, 'data' => [['id' => ['unexpected']]]]),
            $this->response(200, []),
        ]);
        try {
            $this->oauth->complete('expected-state', 'authorization-code', OAuthService::ISSUER);
            self::fail('Invalid workspace identity was accepted.');
        } catch (AssinafyException $error) {
            self::assertSame('invalid_response', $error->errorCode());
            self::assertNull($this->oauth->session());
            self::assertStringEndsWith('/oauth/revoke', $this->requests[3][1]);
        }
    }

    #[Test]
    public function failedConnectionRevokesTheUnusedRefreshGrant(): void
    {
        $this->pendingAttempt();
        $responses = [
            $this->response(200, ['access_token' => 'access', 'refresh_token' => 'refresh', 'expires_in' => 3600, 'token_type' => 'Bearer']),
            $this->response(200, ['status' => 200, 'data' => []]),
            $this->response(200, ['status' => 200, 'data' => [['id' => 'account']]]),
            $this->response(200, []),
        ];
        $this->respondWith($responses);

        try {
            $this->oauth->complete('expected-state', 'authorization-code', OAuthService::ISSUER);
            self::fail('Invalid profile was accepted.');
        } catch (AssinafyException) {
            self::assertSame('unlock', $this->events[array_key_last($this->events)]);
        }

        parse_str((string) $this->requests[3][2]['body'], $revocation);
        self::assertSame('refresh', $revocation['token']);
        self::assertSame('refresh_token', $revocation['token_type_hint']);
        self::assertArrayNotHasKey($this->key('oauth_session'), $this->userValues);
    }

    #[Test]
    public function unreadableRefreshBodyRetiresTheGrantWithoutReplay(): void
    {
        $this->put('oauth_session', $this->session());
        $response = $this->createStub(IResponse::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getBody')->willThrowException(new RuntimeException('Interrupted response'));
        $this->respondWith([$response]);
        try {
            $this->oauth->accessToken();
            self::fail('An interrupted response kept a rotating grant.');
        } catch (AssinafyException $error) {
            self::assertSame('session_expired', $error->errorCode());
            self::assertNull($this->oauth->session());
            self::assertCount(1, $this->requests);
        }
    }

    #[Test]
    public function aRefreshThatWasNeverSentKeepsTheGrant(): void
    {
        $this->put('oauth_session', $this->session());
        $response = $this->createStub(IResponse::class);
        $response->method('getStatusCode')->willThrowException(new LocalServerException('No DNS record found'));
        $this->respondWith([$response]);
        try {
            $this->oauth->accessToken();
            self::fail('An unsent refresh was reported as successful.');
        } catch (AssinafyException $error) {
            self::assertSame('unreachable', $error->errorCode());
            self::assertSame(503, $error->httpStatus());
            self::assertNotNull($this->oauth->session());
            self::assertSame('unlock', $this->events[array_key_last($this->events)]);
        }
    }

    #[Test]
    public function invalidRotatedTokensAreRevokedAndTheSessionIsRemoved(): void
    {
        $this->put('oauth_session', $this->session());
        $this->respondWith([
            $this->response(200, ['access_token' => 'replacement-access', 'refresh_token' => 'replacement-refresh', 'expires_in' => '3600', 'token_type' => 'Bearer']),
            $this->response(200, []),
        ]);

        try {
            $this->oauth->refresh(true);
            self::fail('Malformed rotated tokens were accepted.');
        } catch (AssinafyException $error) {
            self::assertSame('session_expired', $error->errorCode());
        }

        parse_str((string) $this->requests[1][2]['body'], $revocation);
        self::assertSame('replacement-refresh', $revocation['token']);
        self::assertArrayNotHasKey($this->key('oauth_session'), $this->userValues);
        self::assertSame('unlock', $this->events[array_key_last($this->events)]);
    }

    #[Test]
    public function storageFailureAfterRotationStaysOperationalAndRetiresTheNewGrant(): void
    {
        $this->put('oauth_session', $this->session());
        $this->failWrites = true;
        $this->respondWith([
            $this->response(200, ['access_token' => 'replacement-access', 'refresh_token' => 'replacement-refresh', 'expires_in' => 3600, 'token_type' => 'Bearer']),
            $this->response(200, []),
        ]);

        try {
            $this->oauth->refresh(true);
            self::fail('A storage failure was hidden.');
        } catch (AssinafyException $error) {
            self::fail('A storage failure was reported as ' . $error->errorCode() . '.');
        } catch (RuntimeException $error) {
            self::assertSame('Synthetic storage failure.', $error->getMessage());
        }

        parse_str((string) $this->requests[1][2]['body'], $revocation);
        self::assertSame('replacement-refresh', $revocation['token']);
        self::assertSame('unlock', $this->events[array_key_last($this->events)]);
    }

    #[Test]
    public function disconnectDeletesStateUnderTheUserLockBeforeRevocation(): void
    {
        $this->put('oauth_session', $this->session());
        $this->put('oauth_attempt', ['state' => 'unused']);
        $this->respondWith([$this->response(200, [])]);

        $this->oauth->disconnect();

        self::assertSame(['lock', 'delete:oauth_session', 'delete:oauth_attempt', 'unlock', 'request'], $this->events);
        self::assertArrayNotHasKey($this->key('oauth_session'), $this->userValues);
        self::assertArrayNotHasKey($this->key('oauth_attempt'), $this->userValues);
    }

    #[Test]
    public function deletingAUserDisconnectsTheirOAuthGrant(): void
    {
        $this->put('oauth_session', $this->session());
        $this->respondWith([$this->response(200, [])]);
        $user = $this->createStub(IUser::class);
        $user->method('getUID')->willReturn('nextcloud-user');

        (new UserDeletedListener($this->oauth, $this->createStub(LoggerInterface::class)))->handle(new BeforeUserDeletedEvent($user));

        self::assertArrayNotHasKey($this->key('oauth_session'), $this->userValues);
        parse_str((string) $this->requests[0][2]['body'], $revocation);
        self::assertSame('refresh', $revocation['token']);
        self::assertSame('public-client', $revocation['client_id']);
    }

    #[Test]
    public function aGrantKeepsTheClientItWasIssuedTo(): void
    {
        $this->put('oauth_session', ['clientId' => 'earlier-client'] + $this->session());
        $this->respondWith([$this->response(200, [])]);

        $this->oauth->disconnect();

        parse_str((string) $this->requests[0][2]['body'], $revocation);
        self::assertSame('earlier-client', $revocation['client_id']);
    }

    #[Test]
    public function aFailedDisconnectDoesNotBlockUserDeletion(): void
    {
        $this->failReload = true;
        $user = $this->createStub(IUser::class);
        $user->method('getUID')->willReturn('nextcloud-user');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        (new UserDeletedListener($this->oauth, $logger))->handle(new BeforeUserDeletedEvent($user));
    }

    /** @param list<IResponse> $responses */
    private function respondWith(array $responses): void
    {
        $this->client->method('request')->willReturnCallback(
            function (string $method, string $url, array $options) use (&$responses): IResponse {
                $this->events[] = 'request';
                $this->requests[] = [$method, $url, $options];
                $response = array_shift($responses);
                self::assertInstanceOf(IResponse::class, $response);
                return $response;
            },
        );
    }

    /** @param array<string, mixed> $body */
    private function response(int $status, array $body): IResponse
    {
        $response = $this->createStub(IResponse::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getBody')->willReturn(json_encode($body, JSON_THROW_ON_ERROR));
        return $response;
    }

    /** @param array<string, mixed> $value */
    private function put(string $key, array $value): void
    {
        $this->userValues[$this->key($key)] = 'assinafy-v1:' . json_encode($value, JSON_THROW_ON_ERROR);
    }

    private function key(string $key): string
    {
        return 'nextcloud-user:assinafy:' . $key;
    }

    /** @return array<string, mixed> */
    private function session(): array
    {
        return [
            'accessToken' => 'access',
            'refreshToken' => 'refresh',
            'expiresAt' => self::NOW - 1,
            'tokenEndpoint' => OAuthService::API_ORIGIN . '/oauth/token',
            'revocationEndpoint' => OAuthService::API_ORIGIN . '/oauth/revoke',
        ];
    }
}
