<?php

declare(strict_types=1);

namespace App\Services\CtiAuth;

use Closure;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Throwable;

/**
 * Cấp và kiểm tra token CTI (HS256) bằng secret riêng CTI_JWT_SECRET.
 * Định dạng token giữ nguyên như bản trong mibe để token đã cấp vẫn dùng được khi chuyển hệ thống.
 */
final class CtiTokenService
{
    public const TYPE_ACCESS = 'access';

    public const TYPE_REFRESH = 'refresh';

    public const ISSUER = 'mibe-cti';

    public const ALGORITHM = 'HS256';

    public const MIN_SECRET_LENGTH = 32;

    public const CLOCK_LEEWAY_SECONDS = 30;

    public const IDENTITY_KEYS = ['sub', 'gid', 'em', 'uid', 'role'];

    private readonly Closure $clock;

    public function __construct(
        private readonly string $secret,
        private readonly int $accessTtl,
        private readonly int $refreshTtl,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Từ chối chạy khi secret thiếu, quá ngắn hoặc trùng giá trị bị cấm.
     *
     * @param  array<int, string|null>  $forbiddenValues
     */
    public static function assertStrongSecret(?string $secret, array $forbiddenValues): void
    {
        $value = (string) $secret;
        if (strlen($value) < self::MIN_SECRET_LENGTH) {
            throw new CtiAuthException('CTI auth chưa được cấu hình secret hợp lệ.', 503);
        }
        foreach ($forbiddenValues as $forbidden) {
            if ($forbidden !== null && hash_equals((string) $forbidden, $value)) {
                throw new CtiAuthException('CTI auth đang dùng secret không được phép.', 503);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $identity
     * @return array{access_token: string, expires_in: int, refresh_token: string, refresh_expires_in: int}
     */
    public function issuePair(array $identity): array
    {
        $now = $this->now();
        $refreshExp = $now + $this->refreshTtl;
        $access = $this->issueAccess($identity, $refreshExp);

        return [
            'access_token' => $access['access_token'],
            'expires_in' => $access['expires_in'],
            'refresh_token' => $this->encode($identity, self::TYPE_REFRESH, $now, $refreshExp),
            'refresh_expires_in' => $this->refreshTtl,
        ];
    }

    /**
     * Cấp access token; hạn dùng không vượt quá $notAfter (hạn tuyệt đối của refresh token).
     *
     * @param  array<string, mixed>  $identity
     * @return array{access_token: string, expires_in: int}
     */
    public function issueAccess(array $identity, ?int $notAfter = null): array
    {
        $now = $this->now();
        $exp = $now + $this->accessTtl;
        if ($notAfter !== null) {
            $exp = min($exp, $notAfter);
        }

        return [
            'access_token' => $this->encode($identity, self::TYPE_ACCESS, $now, $exp),
            'expires_in' => max(0, $exp - $now),
        ];
    }

    /**
     * @return array<string, mixed> claims đã kiểm chứng
     *
     * @throws CtiAuthException 401 khi token không hợp lệ, hết hạn hoặc sai loại
     */
    public function verify(string $token, string $expectedType): array
    {
        $previousTimestamp = JWT::$timestamp;
        $previousLeeway = JWT::$leeway;
        JWT::$timestamp = $this->now();
        JWT::$leeway = self::CLOCK_LEEWAY_SECONDS;
        try {
            $claims = (array) JWT::decode($token, new Key($this->secret, self::ALGORITHM));
        } catch (Throwable $e) {
            throw new CtiAuthException('Token không hợp lệ hoặc đã hết hạn.', 401, $e);
        } finally {
            JWT::$timestamp = $previousTimestamp;
            JWT::$leeway = $previousLeeway;
        }

        $this->assertClaims($claims, $expectedType);

        return $claims;
    }

    /**
     * @param  array<string, mixed>  $identity
     */
    private function encode(array $identity, string $type, int $issuedAt, int $expiresAt): string
    {
        $payload = [...$this->pickIdentity($identity), ...[
            'iss' => self::ISSUER,
            'typ' => $type,
            'iat' => $issuedAt,
            'nbf' => $issuedAt,
            'exp' => $expiresAt,
        ]];

        return JWT::encode($payload, $this->secret, self::ALGORITHM);
    }

    /**
     * @param  array<string, mixed>  $identity
     * @return array<string, mixed>
     */
    private function pickIdentity(array $identity): array
    {
        $picked = [];
        foreach (self::IDENTITY_KEYS as $key) {
            if (! isset($identity[$key]) || $identity[$key] === '') {
                throw new CtiAuthException("Thiếu thông tin định danh '{$key}' khi cấp token.", 500);
            }
            $picked[$key] = $identity[$key];
        }

        return $picked;
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function assertClaims(array $claims, string $expectedType): void
    {
        if (($claims['iss'] ?? null) !== self::ISSUER || ($claims['typ'] ?? null) !== $expectedType) {
            throw new CtiAuthException('Token không đúng loại.', 401);
        }
        foreach (self::IDENTITY_KEYS as $key) {
            if (! isset($claims[$key]) || $claims[$key] === '') {
                throw new CtiAuthException('Token thiếu thông tin định danh.', 401);
            }
        }
    }

    private function now(): int
    {
        return (int) ($this->clock)();
    }
}
