<?php

declare(strict_types=1);

namespace MultiPOS\Tests\Unit\Interfaces\Http;

use MultiPOS\Interfaces\Http\Request;
use PHPUnit\Framework\TestCase;

final class RequestPathNormalizationTest extends TestCase
{
    public function testStripsSubdirectoryCaseInsensitivelyOnWindowsXampp(): void
    {
        self::assertSame(
            '/api/v1/auth/login',
            Request::normalizePath('/MultiPos2/public/api/v1/auth/login', '/MultiPOS2/public/index.php'),
        );

        self::assertSame(
            '/api/v1/auth/login',
            Request::normalizePath('/MultiPOS2/public/index.php/api/v1/auth/login', '/MultiPOS2/public/index.php'),
        );

        self::assertSame(
            '/',
            Request::normalizePath('/MultiPos2/public', '/MultiPOS2/public/index.php'),
        );

        self::assertSame(
            '/api/v1/health',
            Request::normalizePath('/api/v1/health', '/index.php'),
        );
    }
}
