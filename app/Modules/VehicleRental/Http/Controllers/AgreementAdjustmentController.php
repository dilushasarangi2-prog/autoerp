<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Hr\Models\HrEmployee;
use Modules\Vehicle\Models\Vehicle;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementAdjustmentCategory;
use Modules\VehicleRental\Enums\AgreementAdjustmentPartyScope;
use Modules\VehicleRental\Enums\AgreementAdjustmentStatus;
use Modules\VehicleRental\Enums\AgreementAdjustmentType;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\AgreementStatus;
use Modules\VehicleRental\Enums\RunningChartEntryType;
use Modules\VehicleRental\Enums\RunningChartStatus;
use Modules\VehicleRental\Http\Requests\AgreementAdjustmentRequest;
use Modules\VehicleRental\Http\Resources\AgreementAdjustmentResource;
use Modules\VehicleRental\Models\AgreementAdjustment;
use Modules\VehicleRental\Models\AgreementAdjustmentHistory;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\OwnerAgreement;
use Modules\VehicleRental\Models\RentalIncident;
use Modules\VehicleRental\Models\RunningChart;
use Modules\VehicleRental\Models\VehicleUse;
use Modules\VehicleRental\Services\RentalAuthorization;
use Modules\VehicleRental\Services\RentalCalendar;
use Modules\VehicleRental\Services\RentalInvoiceQuery;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

final class AgreementAdjustmentController
{
    public function __construct(
        private readonly RentalAuthorization $authorization,
        private readonly RentalInvoiceQuery $documents,
        private readonly RentalCalendar $calendar,
    ) {}

    public function index(AgreementAdjustmentRequest $request): AnonymousResourceCollection
    {
        $context = $request->context();
        $agreementId = $request->query('agreement_id');
        $kind = $request->query('kind');
        $hasOperationalScope = $request->filled('running_chart_id')
            || $request->filled('vehicle_use_id')
            || $request->filled('vehicle_id')
            || $request->filled('driver_employee_id')
            || $request->filled('incident_id')
            || $request->filled('correlation_group_id')
            || $request->filled('party_scope');

        $query = AgreementAdjustment::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->with([
                'invoice',
                'customerAgreement.customer',
                'ownerAgreement.supplier',
                'runningChart',
                'vehicleUse',
                'vehicle',
                'driverEmployee',
                'incident',
                'authorizedBy',
            ])
            ->orderByDesc('id');

        if ($kind === 'owner') {
            $this->authorization->assert($context, AgreementKind::Owner, false);
            $query->whereNotNull('owner_agreement_id');
            if ($agreementId !== null) {
                $query->where('owner_agreement_id', (int) $agreementId);
            }
        } elseif ($kind === 'both') {
            $this->authorization->assert($context, AgreementKind::Customer, false);
            $this->authorization->assert($context, AgreementKind::Owner, false);
            if ($agreementId !== null) {
                $query->where(fn ($q) => $q->where('customer_agreement_id', (int) $agreementId)
                    ->orWhere('owner_agreement_id', (int) $agreementId));
            }
        } elseif ($kind === 'customer' || ! $hasOperationalScope) {
            $this->authorization->assert($context, AgreementKind::Customer, false);
            $query->whereNotNull('customer_agreement_id');
            if ($agreementId !== null) {
                $query->where('customer_agreement_id', (int) $agreementId);
            }
        } else {
            $canCustomer = $this->canAccess($context, AgreementKind::Customer, false);
            $canOwner = $this->canAccess($context, AgreementKind::Owner, false);
            if (! $canCustomer && ! $canOwner) {
                $this->authorization->assert($context, AgreementKind::Customer, false);
            }
            if ($canCustomer && ! $canOwner) {
                $query->whereNotNull('customer_agreement_id');
            } elseif ($canOwner && ! $canCustomer) {
                $query->whereNotNull('owner_agreement_id');
            }
            if ($agreementId !== null) {
                $query->where(fn ($q) => $q->where('customer_agreement_id', (int) $agreementId)
                    ->orWhere('owner_agreement_id', (int) $agreementId));
            }
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('party_scope')) {
            $query->where('party_scope', $request->query('party_scope'));
        }

        if ($request->filled('running_chart_id')) {
            $query->where('running_chart_id', (int) $request->query('running_chart_id'));
        }

        if ($request->filled('vehicle_use_id')) {
            $query->where('vehicle_use_id', (int) $request->query('vehicle_use_id'));
        }

        if ($request->filled('vehicle_id')) {
            $query->where('vehicle_id', (int) $request->query('vehicle_id'));
        }

        if ($request->filled('driver_employee_id')) {
            $query->where('driver_employee_id', (int) $request->query('driver_employee_id'));
        }

        if ($request->filled('incident_id')) {
            $query->where('incident_id', (int) $request->query('incident_id'));
        }

        if ($request->filled('correlation_group_id')) {
            $query->where('correlation_group_id', trim((string) $request->query('correlation_group_id')));
        }

        if ($request->filled('search')) {
            $rawSearch = trim((string) $request->query('search'));
            $term = '%'.$rawSearch.'%';
            $parsedId = preg_match('/\AADJ-0*(\d+)\z/i', $rawSearch, $matches) ? (int) $matches[1] : null;
            $query->where(function ($q) use ($term, $parsedId): void {
                $q->where('reason', 'like', $term)
                    ->orWhere('id', 'like', $term);
                if ($parsedId !== null && $parsedId > 0) {
                    $q->orWhere('id', $parsedId);
                }
            });
        }

        return AgreementAdjustmentResource::collection($query->paginate($request->perPage()));
    }

    public function store(AgreementAdjustmentRequest $request): JsonResponse
    {
        $context = $request->context();
        $data = $request->validated();

        $chart = null;
        if (! empty($data['running_chart_id'])) {
            $chart = RunningChart::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->with('vehicleUse')
                ->findOrFail((int) $data['running_chart_id']);
            if (in_array($chart->status, [RunningChartStatus::Reversed, RunningChartStatus::Discarded], true)) {
                throw ValidationException::withMessages([
                    'running_chart_id' => ["Cannot link an adjustment to a {$chart->status->value} running chart."],
                ]);
            }
        }

        $vehicleUse = null;
        if (! empty($data['vehicle_use_id'])) {
            $vehicleUse = VehicleUse::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->findOrFail((int) $data['vehicle_use_id']);
            if ($chart !== null && (int) $chart->vehicle_use_id !== (int) $vehicleUse->id) {
                throw ValidationException::withMessages([
                    'vehicle_use_id' => ['Vehicle use must match the selected running chart.'],
                ]);
            }
        } elseif ($chart !== null) {
            $vehicleUse = $chart->vehicleUse;
        }

        $incident = null;
        if (! empty($data['incident_id'])) {
            $incident = RentalIncident::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->findOrFail((int) $data['incident_id']);
            if ($chart !== null && $incident->running_chart_id !== null && (int) $incident->running_chart_id !== (int) $chart->id) {
                throw ValidationException::withMessages([
                    'incident_id' => ['Incident does not belong to the selected running chart.'],
                ]);
            }
            if ($vehicleUse !== null && $incident->vehicle_use_id !== null && (int) $incident->vehicle_use_id !== (int) $vehicleUse->id) {
                throw ValidationException::withMessages([
                    'incident_id' => ['Incident does not belong to the selected vehicle use.'],
                ]);
            }
        }

        $vehicleId = ! empty($data['vehicle_id']) ? (int) $data['vehicle_id'] : $vehicleUse?->vehicle_id;
        if ($vehicleId !== null) {
            Vehicle::query()->forTenant($context->tenantId, $context->organizationUnitId)->findOrFail($vehicleId);
            if ($vehicleUse !== null && (int) $vehicleUse->vehicle_id !== $vehicleId) {
                throw ValidationException::withMessages([
                    'vehicle_id' => ['Selected vehicle must match the selected vehicle use.'],
                ]);
            }
        }

        $driverEmployeeId = ! empty($data['driver_employee_id']) ? (int) $data['driver_employee_id'] : $chart?->driver_employee_id;
        if ($driverEmployeeId !== null) {
            HrEmployee::query()->forTenant($context->tenantId, $context->organizationUnitId)->findOrFail($driverEmployeeId);
        }

        $customerAgId = ! empty($data['customer_agreement_id']) ? (int) $data['customer_agreement_id'] : null;
        $ownerAgId = ! empty($data['owner_agreement_id']) ? (int) $data['owner_agreement_id'] : null;
        $partyScope = isset($data['party_scope'])
            ? AgreementAdjustmentPartyScope::from((string) $data['party_scope'])
            : ($ownerAgId !== null ? AgreementAdjustmentPartyScope::Owner : AgreementAdjustmentPartyScope::Customer);

        if ($partyScope === AgreementAdjustmentPartyScope::Customer && $customerAgId === null) {
            $customerAgId = $vehicleUse?->customer_agreement_id;
        }
        if ($partyScope === AgreementAdjustmentPartyScope::Owner && $ownerAgId === null) {
            $ownerAgId = $vehicleUse?->owner_agreement_id;
        }
        if ($partyScope === AgreementAdjustmentPartyScope::Both) {
            $customerAgId ??= $vehicleUse?->customer_agreement_id;
            $ownerAgId ??= $vehicleUse?->owner_agreement_id;
        }

        if ($chart !== null) {
            if ($partyScope === AgreementAdjustmentPartyScope::Both && $chart->entry_type !== RunningChartEntryType::Combined) {
                throw ValidationException::withMessages([
                    'party_scope' => ['Adjustments affecting both customer and owner require a Combined running chart.'],
                ]);
            }
            if ($partyScope === AgreementAdjustmentPartyScope::Customer && $chart->entry_type === RunningChartEntryType::Owner) {
                throw ValidationException::withMessages([
                    'party_scope' => ['Cannot create a customer adjustment against an Owner-only running chart.'],
                ]);
            }
            if ($partyScope === AgreementAdjustmentPartyScope::Owner && $chart->entry_type === RunningChartEntryType::Customer) {
                throw ValidationException::withMessages([
                    'party_scope' => ['Cannot create an owner adjustment against a Customer-only running chart.'],
                ]);
            }
        }

        if ($partyScope === AgreementAdjustmentPartyScope::Customer && $ownerAgId !== null) {
            throw ValidationException::withMessages(['owner_agreement_id' => ['Owner agreement cannot be set for a Customer-only adjustment.']]);
        }
        if ($partyScope === AgreementAdjustmentPartyScope::Owner && $customerAgId !== null) {
            throw ValidationException::withMessages(['customer_agreement_id' => ['Customer agreement cannot be set for an Owner-only adjustment.']]);
        }

        $customerAg = null;
        $ownerAg = null;
        if ($partyScope === AgreementAdjustmentPartyScope::Both) {
            if ($customerAgId === null || $ownerAgId === null) {
                throw ValidationException::withMessages([
                    'party_scope' => ['Both customer agreement and owner agreement are required when party_scope is both.'],
                ]);
            }
            $this->authorization->assert($context, AgreementKind::Customer, true);
            $this->authorization->assert($context, AgreementKind::Owner, true);
            $customerAg = CustomerAgreement::query()->forContext($context->tenantId, $context->organizationUnitId)->findOrFail($customerAgId);
            $ownerAg = OwnerAgreement::query()->forContext($context->tenantId, $context->organizationUnitId)->findOrFail($ownerAgId);
        } elseif ($partyScope === AgreementAdjustmentPartyScope::Customer) {
            if ($customerAgId === null) {
                throw ValidationException::withMessages(['customer_agreement_id' => ['Specify a customer agreement.']]);
            }
            $this->authorization->assert($context, AgreementKind::Customer, true);
            $customerAg = CustomerAgreement::query()->forContext($context->tenantId, $context->organizationUnitId)->findOrFail($customerAgId);
        } else {
            if ($ownerAgId === null) {
                throw ValidationException::withMessages(['owner_agreement_id' => ['Specify an owner agreement.']]);
            }
            $this->authorization->assert($context, AgreementKind::Owner, true);
            $ownerAg = OwnerAgreement::query()->forContext($context->tenantId, $context->organizationUnitId)->findOrFail($ownerAgId);
        }

        if ($vehicleUse !== null) {
            if ($customerAg !== null && (int) $vehicleUse->customer_agreement_id !== (int) $customerAg->id) {
                throw ValidationException::withMessages(['customer_agreement_id' => ['Customer agreement does not match the linked vehicle use.']]);
            }
            if ($ownerAg !== null && (int) $vehicleUse->owner_agreement_id !== (int) $ownerAg->id) {
                throw ValidationException::withMessages(['owner_agreement_id' => ['Owner agreement does not match the linked vehicle use.']]);
            }
        }

        if ($customerAg?->status === AgreementStatus::Closed || $ownerAg?->status === AgreementStatus::Closed) {
            throw ValidationException::withMessages(['agreement' => ['Cannot create adjustments for a closed agreement.']]);
        }

        $primaryAgreement = $customerAg ?? $ownerAg;
        if (! empty($data['invoice_id']) && $primaryAgreement !== null) {
            $this->documents->forAgreement($context, $primaryAgreement)
                ->findOrFail((int) $data['invoice_id']);
        }

        $defaultDate = $this->resolveDefaultBusinessDate($context, $data, $chart, $incident, $customerAg, $ownerAg);

        if ($partyScope === AgreementAdjustmentPartyScope::Both) {
            $customerSpec = $this->resolveSideSpec($data, 'customer');
            $ownerSpec = $this->resolveSideSpec($data, 'owner');
            $correlationGroupId = (string) Str::uuid();

            [$custAdj, $ownerAdj] = DB::transaction(function () use (
                $context,
                $customerAg,
                $ownerAg,
                $chart,
                $vehicleUse,
                $vehicleId,
                $driverEmployeeId,
                $incident,
                $defaultDate,
                $correlationGroupId,
                $customerSpec,
                $ownerSpec,
            ): array {
                $custAdj = $this->createAuthorizedRow(
                    $context,
                    $customerAg->id,
                    null,
                    AgreementAdjustmentPartyScope::Both,
                    $correlationGroupId,
                    $chart?->id,
                    $vehicleUse?->id,
                    $vehicleId,
                    $driverEmployeeId,
                    $incident?->id,
                    null,
                    $defaultDate,
                    $customerSpec,
                );
                $ownerAdj = $this->createAuthorizedRow(
                    $context,
                    null,
                    $ownerAg->id,
                    AgreementAdjustmentPartyScope::Both,
                    $correlationGroupId,
                    $chart?->id,
                    $vehicleUse?->id,
                    $vehicleId,
                    $driverEmployeeId,
                    $incident?->id,
                    null,
                    $defaultDate,
                    $ownerSpec,
                );

                return [$custAdj, $ownerAdj];
            });

            $relations = ['customerAgreement.customer', 'ownerAgreement.supplier', 'runningChart', 'vehicleUse', 'vehicle', 'driverEmployee', 'incident', 'invoice', 'authorizedBy'];
            $custAdj->load($relations);
            $ownerAdj->load($relations);

            return response()->json([
                'data' => new AgreementAdjustmentResource($custAdj),
                'correlation_group_id' => $correlationGroupId,
                'customer_adjustment' => new AgreementAdjustmentResource($custAdj),
                'owner_adjustment' => new AgreementAdjustmentResource($ownerAdj),
                'paired_adjustments' => AgreementAdjustmentResource::collection([$custAdj, $ownerAdj]),
            ], Response::HTTP_CREATED);
        }

        $spec = [
            'adjustment_type' => AgreementAdjustmentType::from((string) $data['adjustment_type']),
            'category' => AgreementAdjustmentCategory::from((string) $data['category']),
            'amount' => (string) $data['amount'],
            'reason' => trim((string) $data['reason']),
        ];

        $adjustment = DB::transaction(fn (): AgreementAdjustment => $this->createAuthorizedRow(
            $context,
            $customerAg?->id,
            $ownerAg?->id,
            $partyScope,
            null,
            $chart?->id,
            $vehicleUse?->id,
            $vehicleId,
            $driverEmployeeId,
            $incident?->id,
            ! empty($data['invoice_id']) ? (int) $data['invoice_id'] : null,
            $defaultDate,
            $spec,
        ));

        return (new AgreementAdjustmentResource($adjustment->load([
            'customerAgreement.customer',
            'ownerAgreement.supplier',
            'runningChart',
            'vehicleUse',
            'vehicle',
            'driverEmployee',
            'incident',
            'invoice',
            'authorizedBy',
        ])))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(AgreementAdjustmentRequest $request, int $adjustment): AgreementAdjustmentResource
    {
        $context = $request->context();
        $record = AgreementAdjustment::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->with(['customerAgreement.customer', 'ownerAgreement.supplier', 'runningChart', 'vehicleUse', 'vehicle', 'driverEmployee', 'incident', 'invoice', 'history.user', 'authorizedBy'])
            ->findOrFail($adjustment);

        if ($record->owner_agreement_id !== null) {
            $this->authorization->assert($context, AgreementKind::Owner, false);
        } else {
            $this->authorization->assert($context, AgreementKind::Customer, false);
        }

        return new AgreementAdjustmentResource($record);
    }

    public function void(AgreementAdjustmentRequest $request, int $adjustment): AgreementAdjustmentResource
    {
        $context = $request->context();

        $updated = DB::transaction(function () use ($context, $request, $adjustment): AgreementAdjustment {
            $record = AgreementAdjustment::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->lockForUpdate()
                ->findOrFail($adjustment);

            if ($record->owner_agreement_id !== null) {
                $this->authorization->assert($context, AgreementKind::Owner, true);
            } else {
                $this->authorization->assert($context, AgreementKind::Customer, true);
            }

            if ((int) $record->row_version !== (int) $request->validated('expected_version')) {
                throw new ConflictHttpException('Agreement adjustment was modified by another request. Reload before voiding.');
            }

            if (! in_array($record->status, [AgreementAdjustmentStatus::Draft, AgreementAdjustmentStatus::Authorized], true)) {
                throw new ConflictHttpException("Only draft or authorized adjustments can be voided. Current status is {$record->status->value}.");
            }

            $fromStatus = $record->status;
            $record->status = AgreementAdjustmentStatus::Voided;
            $record->row_version += 1;
            $record->save();

            $history = new AgreementAdjustmentHistory;
            $history->tenant_id = $context->tenantId;
            $history->adjustment_id = $record->id;
            $history->from_status = $fromStatus;
            $history->to_status = AgreementAdjustmentStatus::Voided;
            $history->reason = 'Voided: '.trim((string) $request->validated('reason'));
            $history->user_id = $context->actorId;
            $history->save();

            return $record;
        });

        return new AgreementAdjustmentResource($updated->load(['customerAgreement.customer', 'ownerAgreement.supplier', 'invoice', 'history.user', 'authorizedBy']));
    }

    public function destroy(?int $adjustment = null): JsonResponse
    {
        throw new MethodNotAllowedHttpException([], 'Rental agreement adjustments cannot be deleted to preserve financial audit history. Void the adjustment instead.');
    }

    private function canAccess(AgreementContext $context, AgreementKind $kind, bool $write): bool
    {
        try {
            $this->authorization->assert($context, $kind, $write);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    private function resolveDefaultBusinessDate(
        AgreementContext $context,
        array $data,
        ?RunningChart $chart,
        ?RentalIncident $incident,
        ?CustomerAgreement $customerAg,
        ?OwnerAgreement $ownerAg,
    ): string {
        if (! empty($data['business_date'])) {
            return (string) $data['business_date'];
        }
        if ($chart !== null) {
            return $this->calendar->civilDate($context, $chart->starts_at);
        }
        if ($incident !== null && $incident->occurred_on !== null) {
            return $incident->occurred_on->toDateString();
        }

        $today = $this->calendar->today($context)->toDateString();
        $agreement = $customerAg ?? $ownerAg;
        if ($agreement !== null) {
            $startsOn = $agreement->starts_on?->toDateString();
            $endsOn = $agreement->ends_on?->toDateString();
            if ($endsOn !== null && $endsOn < $today) {
                return $endsOn;
            }
            if ($startsOn !== null && $startsOn > $today) {
                return $startsOn;
            }
        }

        return $today;
    }

    /** @return array{adjustment_type: AgreementAdjustmentType, category: AgreementAdjustmentCategory, amount: string, reason: string} */
    private function resolveSideSpec(array $data, string $side): array
    {
        $nested = is_array($data[$side] ?? null) ? $data[$side] : [];
        $type = $nested['adjustment_type'] ?? ($data['adjustment_type'] ?? null);
        $category = $nested['category'] ?? ($data['category'] ?? null);
        $amount = $nested['amount'] ?? ($data['amount'] ?? null);
        $reason = $nested['reason'] ?? ($data['reason'] ?? null);

        $errors = [];
        if (empty($type)) {
            $errors["{$side}.adjustment_type"] = ["Select adjustment type for {$side}."];
        }
        if (empty($category)) {
            $errors["{$side}.category"] = ["Select category for {$side}."];
        }
        if ($amount === null || $amount === '') {
            $errors["{$side}.amount"] = ["Enter a positive amount for {$side}."];
        }
        if (empty($reason) || mb_strlen(trim((string) $reason)) < 3) {
            $errors["{$side}.reason"] = ["Enter a reason for {$side}."];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'adjustment_type' => AgreementAdjustmentType::from((string) $type),
            'category' => AgreementAdjustmentCategory::from((string) $category),
            'amount' => (string) $amount,
            'reason' => trim((string) $reason),
        ];
    }

    /** @param array{adjustment_type: AgreementAdjustmentType, category: AgreementAdjustmentCategory, amount: string, reason: string} $spec */
    private function createAuthorizedRow(
        AgreementContext $context,
        ?int $customerAgId,
        ?int $ownerAgId,
        AgreementAdjustmentPartyScope $partyScope,
        ?string $correlationGroupId,
        ?int $runningChartId,
        ?int $vehicleUseId,
        ?int $vehicleId,
        ?int $driverEmployeeId,
        ?int $incidentId,
        ?int $invoiceId,
        string $businessDate,
        array $spec,
    ): AgreementAdjustment {
        $adjustment = new AgreementAdjustment;
        $adjustment->tenant_id = $context->tenantId;
        $adjustment->organization_unit_id = $context->organizationUnitId;
        $adjustment->customer_agreement_id = $customerAgId;
        $adjustment->owner_agreement_id = $ownerAgId;
        $adjustment->party_scope = $partyScope;
        $adjustment->correlation_group_id = $correlationGroupId;
        $adjustment->running_chart_id = $runningChartId;
        $adjustment->vehicle_use_id = $vehicleUseId;
        $adjustment->vehicle_id = $vehicleId;
        $adjustment->driver_employee_id = $driverEmployeeId;
        $adjustment->incident_id = $incidentId;
        $adjustment->invoice_id = $invoiceId;
        $adjustment->business_date = $businessDate;
        $adjustment->adjustment_type = $spec['adjustment_type'];
        $adjustment->category = $spec['category'];
        $adjustment->status = AgreementAdjustmentStatus::Authorized;
        $adjustment->amount = $spec['amount'];
        $adjustment->original_amount = $spec['amount'];
        $adjustment->tax_amount = '0.000000';
        $adjustment->reason = $spec['reason'];
        $adjustment->actor_id = $context->actorId;
        $adjustment->authorized_by_user_id = $context->actorId;
        $adjustment->authorized_at = now();
        $adjustment->row_version = AgreementFields::INITIAL_VERSION;
        $adjustment->save();

        $history = new AgreementAdjustmentHistory;
        $history->tenant_id = $context->tenantId;
        $history->adjustment_id = $adjustment->id;
        $history->from_status = AgreementAdjustmentStatus::Draft;
        $history->to_status = AgreementAdjustmentStatus::Authorized;
        $history->reason = 'Adjustment created and authorized';
        $history->user_id = $context->actorId;
        $history->save();

        return $adjustment;
    }
}
