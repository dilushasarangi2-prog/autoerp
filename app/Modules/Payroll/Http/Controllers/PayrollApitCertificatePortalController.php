<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\Payroll\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\Payroll\Services\PayrollApitCertificateIssuance;
use Modules\Payroll\Services\PayrollApitCertificatePortal;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PayrollApitCertificatePortalController
{
    public function __construct(
        private readonly PayrollApitCertificatePortal $portal,
        private readonly PayrollApitCertificateIssuance $certificates,
    ) {}

    public function index(TenantScopedRequest $request): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:1000000']]);
        $rows = $this->portal->visibleTo($request->tenantId(), (int) $request->currentUserId())
            ->with(['certificate' => static fn ($records) => $records->withExists('replacement')])
            ->orderByDesc('id')->paginate($request->perPage())->through($this->portal->summary(...));

        return response()->json($rows)->header('Cache-Control', 'private, no-store');
    }

    public function download(TenantScopedRequest $request, int $id): StreamedResponse
    {
        $publication = $this->portal->visibleTo($request->tenantId(), (int) $request->currentUserId())->with('certificate')->findOrFail($id);

        return $this->certificates->download($publication->certificate);
    }

    public function acknowledge(TenantScopedRequest $request, int $id): Response
    {
        $values = $request->validate(['expected_version' => ['required', 'integer', 'min:1'], 'received' => ['required', 'accepted']]);
        $this->portal->acknowledge($request->tenantId(), (int) $request->currentUserId(), $id, (int) $values['expected_version']);

        return response()->noContent(headers: ['Cache-Control' => 'private, no-store']);
    }
}
