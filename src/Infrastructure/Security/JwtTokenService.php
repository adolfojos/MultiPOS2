<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Security;

use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Exception\AuthorizationException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\TokenServiceInterface;
use MultiPOS\Domain\Tenancy\Entity\User;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;

final readonly class JwtTokenService implements TokenServiceInterface
{
    public function __construct(
        private string $secretKey,
        private ClockInterface $clock,
        private int $ttlSeconds = 28800,
    ) {}

    public function issueForUser(User $user): string
    {
        $now = $this->clock->now()->getTimestamp();

        $header = $this->base64UrlEncode((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $payload = $this->base64UrlEncode((string) json_encode([
            'sub' => $user->id()->value,
            'role' => $user->role()->value,
            'tid' => $user->tenantId()?->value(),
            'iat' => $now,
            'exp' => $now + $this->ttlSeconds,
        ]));

        $signature = $this->sign($header . '.' . $payload);

        return $header . '.' . $payload . '.' . $signature;
    }

    public function parseContext(string $token): RequestTenantContext
    {
        $parts = explode('.', trim($token));

        if (count($parts) !== 3) {
            throw new AuthorizationException('Token JWT con formato invalido.');
        }

        [$headerPart, $payloadPart, $signaturePart] = $parts;
        $expectedSignature = $this->sign($headerPart . '.' . $payloadPart);

        if (!hash_equals($expectedSignature, $signaturePart)) {
            throw new AuthorizationException('Firma JWT invalida.');
        }

        $decoded = json_decode($this->base64UrlDecode($payloadPart), true);

        if (!is_array($decoded)) {
            throw new AuthorizationException('Carga util JWT corrupta.');
        }

        $exp = $decoded['exp'] ?? null;

        if (!is_int($exp) || $exp < $this->clock->now()->getTimestamp()) {
            throw new AuthorizationException('El token de sesion ha expirado.');
        }

        $sub = $decoded['sub'] ?? null;
        $roleValue = $decoded['role'] ?? null;
        $tid = $decoded['tid'] ?? null;

        if (!is_string($sub) || !is_string($roleValue)) {
            throw new AuthorizationException('Claims obligatorios faltantes en JWT.');
        }

        $role = UserRole::tryFrom($roleValue);

        if ($role === null) {
            throw new AuthorizationException('Rol de usuario invalido en JWT.');
        }

        $tenantId = is_string($tid) && $tid !== '' ? TenantId::fromString($tid) : null;

        return new RequestTenantContext(
            userId: Uuid::fromString($sub),
            role: $role,
            tenantId: $tenantId,
        );
    }

    private function sign(string $signingInput): string
    {
        return $this->base64UrlEncode(hash_hmac('sha256', $signingInput, $this->secretKey, true));
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string
    {
        $padded = strtr($data, '-_', '+/');
        $remainder = strlen($padded) % 4;

        if ($remainder > 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($padded, true);

        if ($decoded === false) {
            throw new AuthorizationException('Error al decodificar token JWT.');
        }

        return $decoded;
    }
}
