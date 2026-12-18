<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Middleware;

use MultiPOS\Domain\Tenancy\Contract\LicenseValidatorInterface;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;

final readonly class LicenseValidationMiddleware implements MiddlewareInterface
{
    public function __construct(
        private LicenseValidatorInterface $licenseValidator,
    ) {}

    public function handle(Request $request, callable $next): Response
    {
        $context = $request->requireContext();
        $tenantId = $context->tenantId();

        if ($tenantId !== null) {
            $this->licenseValidator->validateOrFail($tenantId);
        }

        return $next($request);
    }
}
