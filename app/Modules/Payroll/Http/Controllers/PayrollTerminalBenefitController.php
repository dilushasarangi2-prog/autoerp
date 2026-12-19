<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Modules\Finance\Models\FinanceJournalLine;
use Modules\Payroll\Enums\TerminalBenefitAction;
use Modules\Payroll\Enums\TerminalBenefitPayable;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Http\Requests\PayrollTerminalBenefitCreateRequest;
use Modules\Payroll\Http\Requests\PayrollTerminalBenefitMatchRequest;
use Modules\Payroll\Http\Requests\PayrollTerminalBenefitPaymentRequest;
use Modules\Payroll\Http\Requests\PayrollTerminalBenefitTransitionRequest;
use Modules\Payroll\Models\PayrollTerminalBenefit;
use Modules\Payroll\Services\PayrollTerminalBenefitFunding;
use Modules\Payroll\Services\PayrollTerminalBenefitPaymentService;
use Modules\Payroll\Services\PayrollTerminalBenefitService;

final class PayrollTerminalBenefitController
{
    public function __construct(
        private readonly PayrollTerminalBenefitService $benefits,
        private readonly PayrollTerminalBenefitPaymentService $payments,
        private readonly PayrollTerminalBenefitFunding $funding,
    ) {}

    public function employees(PayrollRequest $request): JsonResponse
    {
        $input = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $search = trim($input['search'] ?? '');

        return response()->json($this->benefits
            ->eligibleEmployees($request->tenantId(), $this->workspace($request))
            ->when($search !== '', fn (Builder $query) => $query->where(
                fn (Builder $identity) => $identity->where('employee_number', 'like', '%'.$search.'%')
                    ->orWhere('display_name', 'like', '%'.$search.'%'),
            ))
            ->orderBy('display_name')->orderBy('id')
            ->paginate($request->perPage(), ['id', 'employee_number', 'display_name', 'resigned_date']));
    }

    public function index(PayrollRequest $request): JsonResponse
    {
        return response()->json($this->query($request)
            ->orderByDesc('retention_date')->orderByDesc('id')->paginate($request->perPage()));
    }

    public function fundingAccounts(PayrollRequest $request): JsonResponse
    {
        $input = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $search = trim($input['search'] ?? '');

        return response()->json($this->payments->fundingAccounts($request->tenantId(), $this->workspace($request))
            ->when($search !== '', fn (Builder $query) => $query->where(
                fn (Builder $names) => $names->where('code', 'like', '%'.$search.'%')->orWhere('name', 'like', '%'.$search.'%'),
            ))
            ->orderBy('code')->orderBy('id')->paginate($request->perPage(), ['id', 'code', 'name']));
    }

    public function show(PayrollRequest $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->loadDetails($this->query($request)->findOrFail($id))]);
    }

    public function store(PayrollTerminalBenefitCreateRequest $request): JsonResponse
    {
        $benefit = $this->benefits->create(
            $request->tenantId(), $this->workspace($request), $request->currentUserId(), $request->validated(),
        );

        return response()->json(['data' => $this->loadDetails($benefit)], 201);
    }

    public function transition(PayrollTerminalBenefitTransitionRequest $request, int $id): JsonResponse
    {
        $benefit = $this->benefits->transition(
            $request->tenantId(), $this->workspace($request), $id,
            $request->currentUserId(), $request->action(), $request->validated(),
        );

        return response()->json(['data' => $this->loadDetails($benefit)]);
    }

    public function recordPayment(PayrollTerminalBenefitPaymentRequest $request, int $id): JsonResponse
    {
        $benefit = $this->payments->record(
            $request->tenantId(), $this->workspace($request), $id, $request->currentUserId(), $request->validated(),
        );

        return response()->json(['data' => $this->loadDetails($benefit)], 201);
    }

    public function completeDirectionEvidence(PayrollRequest $request, int $id, int $event): JsonResponse
    {
        $input = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'direction_issued_date' => ['required', 'date_format:Y-m-d'],
        ]);
        $benefit = $this->benefits->completeDirectionEvidence(
            $request->tenantId(), $this->workspace($request), $id, $event, $request->currentUserId(), $input,
        );

        return response()->json(['data' => $this->loadDetails($benefit)], 201);
    }

    public function reversePayment(PayrollTerminalBenefitPaymentRequest $request, int $id, int $payment): JsonResponse
    {
        $benefit = $this->payments->reverse(
            $request->tenantId(), $this->workspace($request), $id, $payment, $request->currentUserId(), $request->validated(),
        );

        return response()->json(['data' => $this->loadDetails($benefit)]);
    }

    public function financeCandidates(PayrollRequest $request, int $id): JsonResponse
    {
        $input = $request->validate([
            'payable' => ['required', Rule::enum(TerminalBenefitPayable::class)],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json($this->payments->financeCandidates(
            $this->query($request)->findOrFail($id), TerminalBenefitPayable::from($input['payable']),
            trim($input['search'] ?? ''), $request->perPage(),
        ));
    }

    public function matchPayment(PayrollTerminalBenefitMatchRequest $request, int $id): JsonResponse
    {
        $benefit = $this->payments->matchPayment(
            $request->tenantId(), $this->workspace($request), $id, $request->currentUserId(), $request->validated(),
        );

        return response()->json(['data' => $this->loadDetails($benefit)], 201);
    }

    public function fundingReceipts(PayrollRequest $request, int $id): JsonResponse
    {
        $input = $request->validate(['search' => ['nullable', 'string', 'max:100']]);

        return response()->json($this->funding->candidates(
            $this->query($request)->findOrFail($id), trim($input['search'] ?? ''), $request->perPage(),
        ));
    }

    public function removeMatch(PayrollTerminalBenefitMatchRequest $request, int $id, int $payment): JsonResponse
    {
        $benefit = $this->payments->removeMatch(
            $request->tenantId(), $this->workspace($request), $id, $payment, $request->currentUserId(), $request->validated(),
        );

        return response()->json(['data' => $this->loadDetails($benefit)]);
    }

    private function query(PayrollRequest $request): Builder
    {
        return PayrollTerminalBenefit::query()->inWorkspace($request->tenantId(), $this->workspace($request));
    }

    private function workspace(PayrollRequest $request): int
    {
        return $request->organizationUnitId() ?? abort(403, 'A payroll workspace is required.');
    }

    private function loadDetails(PayrollTerminalBenefit $benefit): PayrollTerminalBenefit
    {
        $benefit->load([
            'events' => fn ($events) => $events->orderBy('benefit_version'),
            'events.actor:id,first_name,last_name',
            'events.directionEvidence:id,event_id,actor_id,issued_date,created_at',
            'events.directionEvidence.actor:id,first_name,last_name',
            'events.journal:id,journal_number',
            'events.journal.lines' => fn ($lines) => $lines->where('source_line_type', PayrollTerminalBenefitFunding::SOURCE_LINE),
            'payments' => fn ($payments) => $payments->orderBy('payment_date')->orderBy('id'),
            'payments.fundingAccount:id,code,name',
            'payments.journal:id,journal_number',
            'payments.financeMatch.journal:id,journal_number',
            'payments.financeMatch.fundingLine:id,line_number',
        ]);

        $post = $benefit->events->firstWhere('action', TerminalBenefitAction::Post);
        $amounts = $post?->journal?->lines->pluck('debit', 'source_line_id');
        if ($amounts?->isNotEmpty()) {
            $receipts = FinanceJournalLine::query()->forTenant($benefit->tenant_id)->with('journalEntry:id,journal_number,total_credit')
                ->whereKey($amounts->keys()->all())->orderBy('journal_entry_id')->get()
                ->map(fn (FinanceJournalLine $line) => $line->journalEntry->only(['id', 'journal_number', 'total_credit'])
                    + ['allocated_amount' => $amounts[$line->id]]);
            $post->setRelation('fundingReceipts', $receipts);
            if ($receipts->count() === 1) {
                $post->setAttribute('funding_receipt', $receipts->sole());
            }
        }
        foreach ($benefit->events as $event) {
            $event->journal?->unsetRelation('lines');
        }

        return $benefit->setAttribute('payment_balances', $this->payments->balances($benefit));
    }
}
