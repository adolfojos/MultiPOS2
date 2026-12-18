<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Controller;

use DateTimeInterface;
use MultiPOS\Application\Platform\UseCase\GetPlatformOverviewUseCase;
use MultiPOS\Application\Platform\UseCase\ListPlatformAuditLogsUseCase;
use MultiPOS\Interfaces\Http\JsonResponder;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;

final readonly class PlatformController
{
    public function __construct(
        private GetPlatformOverviewUseCase $overviewUseCase,
        private ListPlatformAuditLogsUseCase $auditLogsUseCase,
    ) {}

    public function overview(Request $request): Response
    {
        $overview = $this->overviewUseCase->execute();

        return JsonResponder::ok([
            'tenants' => [
                'total' => $overview->totalTenants,
                'active' => $overview->activeTenants,
                'trial' => $overview->trialTenants,
                'suspended' => $overview->suspendedTenants,
            ],
            'licenses' => [
                'active' => $overview->activeLicenses,
                'expiring_soon' => $overview->expiringSoonLicenses,
                'expired_or_revoked' => $overview->expiredOrRevokedLicenses,
            ],
            'master_catalog' => [
                'total' => $overview->totalMasterProducts,
                'verified' => $overview->verifiedMasterProducts,
                'pending' => $overview->pendingMasterProducts,
                'rejected' => $overview->rejectedMasterProducts,
            ],
            'latest_bcv_rate' => $overview->latestBcvRate !== null ? [
                'id' => $overview->latestBcvRate->id->value,
                'rate' => $overview->latestBcvRate->rate->toDecimalString(),
                'source' => $overview->latestBcvRate->source->value,
                'effective_at' => $overview->latestBcvRate->effectiveAt->format(DateTimeInterface::ATOM),
                'notes' => $overview->latestBcvRate->notes,
            ] : null,
            'recent_audit_logs' => array_map(
                static fn($l): array => JsonResponder::auditLog($l),
                $overview->recentAuditLogs,
            ),
        ]);
    }

    public function auditLogs(Request $request): Response
    {
        $limit = max(1, min(200, (int) ($request->queryParam('limit') ?? '100')));
        $offset = max(0, (int) ($request->queryParam('offset') ?? '0'));
        $logs = $this->auditLogsUseCase->execute($limit, $offset);

        return JsonResponder::ok(array_map(
            static fn($l): array => JsonResponder::auditLog($l),
            $logs,
        ));
    }
}
