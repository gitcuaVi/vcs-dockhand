<?php

declare(strict_types=1);

namespace Tests\Unit\CtiAuth;

use App\Services\CtiAuth\CtiAuthException;
use App\Services\CtiAuth\CtiTokenService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CtiTokenServiceTest extends TestCase
{
    private const SECRET = 'unit-test-secret-0123456789abcdef0123456789';

    private const IDENTITY = ['sub' => 7, 'gid' => 1, 'em' => 'a@b.test', 'uid' => '1001', 'role' => 'cti_agent'];

    private int $now = 1_800_000_000;

    private function service(): CtiTokenService
    {
        return new CtiTokenService(self::SECRET, 1800, 43200, fn (): int => $this->now);
    }

    #[Test]
    public function issued_access_token_verifies_and_keeps_identity(): void
    {
        $pair = $this->service()->issuePair(self::IDENTITY);

        $claims = $this->service()->verify($pair['access_token'], CtiTokenService::TYPE_ACCESS);

        $this->assertSame(1, $claims['gid']);
        $this->assertSame('cti_agent', $claims['role']);
        $this->assertSame(1800, $pair['expires_in']);
        $this->assertSame(43200, $pair['refresh_expires_in']);
    }

    #[Test]
    public function refresh_token_is_rejected_where_access_token_is_expected(): void
    {
        $pair = $this->service()->issuePair(self::IDENTITY);

        $this->expectException(CtiAuthException::class);
        $this->service()->verify($pair['refresh_token'], CtiTokenService::TYPE_ACCESS);
    }

    #[Test]
    public function expired_access_token_is_rejected(): void
    {
        $token = $this->service()->issueAccess(self::IDENTITY)['access_token'];
        $this->now += 1800 + CtiTokenService::CLOCK_LEEWAY_SECONDS + 1;

        $this->expectException(CtiAuthException::class);
        $this->service()->verify($token, CtiTokenService::TYPE_ACCESS);
    }

    #[Test]
    public function token_signed_with_another_secret_is_rejected(): void
    {
        $other = new CtiTokenService('another-secret-0123456789abcdef0123456789ab', 1800, 43200, fn (): int => $this->now);
        $token = $other->issueAccess(self::IDENTITY)['access_token'];

        $this->expectException(CtiAuthException::class);
        $this->service()->verify($token, CtiTokenService::TYPE_ACCESS);
    }

    #[Test]
    public function access_token_never_outlives_refresh_deadline(): void
    {
        $access = $this->service()->issueAccess(self::IDENTITY, $this->now + 60);

        $this->assertSame(60, $access['expires_in']);
    }

    #[Test]
    public function missing_identity_field_cannot_be_issued(): void
    {
        $identity = self::IDENTITY;
        unset($identity['role']);

        $this->expectException(CtiAuthException::class);
        $this->service()->issueAccess($identity);
    }

    #[Test]
    public function weak_or_forbidden_secret_is_refused_with_503(): void
    {
        try {
            CtiTokenService::assertStrongSecret('short', []);
            $this->fail('Secret ngắn phải bị từ chối');
        } catch (CtiAuthException $e) {
            $this->assertSame(503, $e->getHttpStatus());
        }

        $this->expectException(CtiAuthException::class);
        CtiTokenService::assertStrongSecret(self::SECRET, [self::SECRET]);
    }
}
