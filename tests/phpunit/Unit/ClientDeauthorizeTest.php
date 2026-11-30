<?php

declare(strict_types=1);

namespace Acms\Plugins\Zoho\Tests\Unit;

use Acms\Plugins\Zoho\Services\Zoho\Client;
use Acms\Plugins\Zoho\Services\Zoho\Store\CustomFileStore;
use Acms\TestingFramework\TestCase;
use com\zoho\api\authenticator\OAuthToken;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use ReflectionClass;
use RuntimeException;

/**
 * 認証解除は SDK の初期化に依存せず、ストアのトークン削除だけで完結することを固定する。
 *
 * Zoho 側で API クライアント（Sandbox 等）を先に削除するとリフレッシュトークンが無効になり
 * SDK の初期化が失敗する。それでも CMS 側の認証を解除できなければならない。
 */
final class ClientDeauthorizeTest extends TestCase
{
    private string $path = '';

    protected function setUp(): void
    {
        parent::setUp();
        $path = tempnam(sys_get_temp_dir(), 'zoho_tokens_');
        $this->assertIsString($path);
        $this->path = $path;
    }

    protected function tearDown(): void
    {
        if ($this->path !== '' && is_file($this->path)) {
            unlink($this->path);
        }
        parent::tearDown();
    }

    private function client(?int $tokenId): Client
    {
        /** @var Client $client */
        $client = (new ReflectionClass(Client::class))->newInstanceWithoutConstructor();
        $ref = new ReflectionClass(Client::class);
        $ref->getProperty('tokenPresistencePath')->setValue($client, $this->path);
        if ($tokenId !== null) {
            $client->setTokenId($tokenId);
        }
        return $client;
    }

    private function saveToken(CustomFileStore $store): string
    {
        /** @var OAuthToken<mixed> $token */
        $token = (new ReflectionClass(OAuthToken::class))->newInstanceWithoutConstructor();
        $token->setClientId('client');
        $token->setClientSecret('secret');
        $token->setRefreshToken('refresh');
        $token->setAccessToken('access');
        $store->saveToken($token);
        return (string)$token->getId();
    }

    #[Test]
    #[TestDox('SDK が未初期化でも、トークン ID を指定してストアから削除できる')]
    public function removesTokenWithoutSdkInitialization(): void
    {
        $store = new CustomFileStore($this->path);
        $id = $this->saveToken($store);

        $this->assertTrue($this->client((int)$id)->deauthorize());

        $this->assertSame([], (new CustomFileStore($this->path))->getTokens());
    }

    #[Test]
    #[TestDox('既にストアから消えているトークンでも解除は成功扱いになる')]
    public function treatsMissingTokenAsAlreadyDeauthorized(): void
    {
        new CustomFileStore($this->path);

        $this->assertTrue($this->client(999)->deauthorize());
    }

    #[Test]
    #[TestDox('削除対象を特定できない場合は例外を投げる')]
    public function throwsWhenTargetUnknown(): void
    {
        new CustomFileStore($this->path);

        $this->expectException(RuntimeException::class);
        $this->client(null)->deauthorize();
    }
}
