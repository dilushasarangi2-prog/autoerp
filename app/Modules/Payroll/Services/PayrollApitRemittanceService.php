<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Core\Services\DecimalMath;
use Modules\Finance\Enums\JournalStatus;
use Modules\Finance\Models\FinanceJournalLine;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\Enums\PayRunStatus;
use Modules\Payroll\Enums\PayslipStatus;
use Modules\Payroll\Models\PayrollApitRemittance;
use Modules\Payroll\Models\PayrollPayRun;
use Modules\Payroll\Models\PayrollPayslip;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PayrollApitRemittanceService
{
    public function __construct(
        private readonly PayrollFinancePaymentMatching $matching,
        private readonly TimezoneResolverInterface $timezones,
        private readonly DecimalMath $math,
    ) {}

    public function employees(PayrollPayRun $run, string $search, int $perPage): LengthAwarePaginator
    {
        return $run->payslips()->where(fn (Builder $pay) => $pay->where('tax_deduction', '>', 0)
            ->orWhereHas('employerPaidApit', fn (Builder $tax) => $tax->where('amount', '>', 0)))
            ->select(['id', 'employee_id', 'payslip_number', 'tax_deduction'])
            ->with(['employee:'.HrEmployee::DISPLAY_COLUMNS, 'employerPaidApit:id,payslip_id,amount'])
            ->withSum(['apitRemittances as remitted' => fn ($records) => $records->active()], 'amount')
            ->when($search !== '', fn ($slips) => $slips->whereHas('employee', fn (Builder $employee) => $employee->where(
                fn (Builder $identity) => $identity->where('display_name', 'like', '%'.$search.'%')->orWhere('employee_number', 'like', '%'.$search.'%'),
            )))
            ->orderBy('employee_id')->orderBy('id')->paginate($perPage)
            ->through(function (PayrollPayslip $payslip): array {
                $due = $this->due($payslip);
                $remitted = $this->math->normalize((string) ($payslip->remitted ?? '0'));

                return [
                    'id' => $payslip->id,
                    'payslip_number' => $payslip->payslip_number,
                    'employee' => $payslip->employee,
                    'due' => $due,
                    'remitted' => $remitted,
                    'outstanding' => $this->math->sub($due, $remitted),
                ];
            });
    }

    public function candidates(PayrollPayRun $run, string $search, int $perPage): LengthAwarePaginator
    {
        return $this->matching->candidates($this->payableLine($run), $this->today($run), $search, $perPage, DecimalMath::SCALE);
    }

    public function history(PayrollPayRun $run, int $perPage): LengthAwarePaginator
    {
        return $run->apitRemittances()
            ->with(['payslip:id,payslip_number,employee_id', 'payslip.employee:'.HrEmployee::DISPLAY_COLUMNS, 'journal:id,journal_number', 'actor:id,first_name,last_name'])
            ->withExists('removal')->orderByDesc('payroll_apit_remittances.id')->paginate($perPage);
    }

    public function match(int $tenantId, int $workspaceId, int $runId, int $actorId, array $data): int
    {
        return DB::transaction(function () use ($tenantId, $workspaceId, $runId, $actorId, $data): int {
            $run = $this->lockRun($tenantId, $workspaceId, $runId, (int) $data['expected_version']);
            $allocations = array_column($data['allocations'], 'amount', 'payslip_id');
            [$debit, $funding] = $this->matching->lockCandidate(
                $this->payableLine($run), $this->today($run), (int) $data['liability_line_id'], (int) $data['funding_line_id'],
                $this->math->sum($allocations), DecimalMath::SCALE,
            );
            $payslips = $run->payslips()->where('status', PayslipStatus::Paid)->whereKey(array_keys($allocations))
                ->with('employerPaidApit')->orderBy('id')->get()->keyBy('id');
            $previous = PayrollApitRemittance::lockActive(PayrollApitRemittance::query()->forTenant($tenantId)
                ->whereIn('payslip_id', $payslips->modelKeys()))->groupBy('payslip_id');

            foreach ($data['allocations'] as $index => $allocation) {
                $payslip = $payslips->get($allocation['payslip_id']) ?? abort(404, 'This payslip does not belong to the posted run.');
                $history = $previous->get($payslip->id, collect());
                if ($history->contains(fn (PayrollApitRemittance $remittance) => (int) $remittance->liability_line_id === $debit->id
                    && (int) $remittance->funding_line_id === $funding->id)) {
                    throw new ConflictHttpException("This Finance payment is already matched to {$payslip->payslip_number}. Remove that match before replacing it.");
                }
                $amount = $allocation['amount'];
                $remaining = $this->math->sub($this->due($payslip), $this->math->sum($history->pluck('amount')));
                if (! $this->math->isPositive($amount) || $this->math->compare($amount, $remaining) > 0) {
                    throw ValidationException::withMessages(["allocations.{$index}.amount" => "The allocation exceeds the APIT remaining for {$payslip->payslip_number}."]);
                }
                $payslip->apitRemittances()->create([
                    'tenant_id' => $tenantId,
                    'journal_id' => $debit->journal_entry_id,
                    'liability_line_id' => $debit->id,
                    'funding_line_id' => $funding->id,
                    'actor_id' => $actorId,
                    'remittance_date' => $debit->journalEntry->journal_date->toDateString(),
                    'amount' => $amount,
                    'reference' => $data['reference'],
                ]);
            }

            return $this->advance($run);
        }, 3);
    }

    public function remove(int $tenantId, int $workspaceId, int $runId, int $remittanceId, int $actorId, array $data): int
    {
        return DB::transaction(function () use ($tenantId, $workspaceId, $runId, $remittanceId, $actorId, $data): int {
            $run = $this->lockRun($tenantId, $workspaceId, $runId, (int) $data['expected_version']);
            $remittance = $run->apitRemittances()->whereNull('removal_of_id')
                ->findOrFail($remittanceId, ['payroll_apit_remittances.*']);
            $remittance->journal()->lockForUpdate()->firstOrFail(['id']);
            if ($remittance->removal()->exists()) {
                throw new ConflictHttpException('This APIT remittance match has already been removed.');
            }
            $remittance->payslip()->firstOrFail()->apitRemittances()->create($remittance->only([
                'tenant_id', 'journal_id', 'liability_line_id', 'funding_line_id', 'remittance_date', 'amount', 'reference',
            ]) + [
                'actor_id' => $actorId,
                'removal_of_id' => $remittance->id,
                'removal_reason' => $data['reason'],
            ]);

            return $this->advance($run);
        }, 3);
    }

    private function payableLine(PayrollPayRun $run): FinanceJournalLine
    {
        $journal = $run->financeJournal()->where('tenant_id', $run->tenant_id)
            ->where('organization_unit_id', $run->organization_unit_id)
            ->where('source_type', 'payroll_pay_run')->where('source_id', $run->id)
            ->where('status', JournalStatus::Posted)
            ->whereRelation('currency', 'code', 'LKR')->first();
        $lines = $journal?->lines()->where('credit', '>', 0)->where('debit', 0)
            ->where(fn (Builder $line) => $line->where('source_line_type', PayrollJournalPostingService::APIT_PAYABLE_LINE)
                ->orWhere(fn (Builder $legacy) => $legacy->whereNull('source_line_type')->where('description', 'APIT payable for Run '.$run->pay_run_number)))
            ->limit(2)->get();
        if ($lines?->count() !== 1) {
            throw ValidationException::withMessages(['finance' => 'This pay run needs one verifiable APIT liability in its posted LKR Finance journal.']);
        }
        $line = $lines->sole();
        $due = $this->math->add($run->total_tax, (string) $run->employerPaidApitItems()->sum('amount'));
        if ($this->math->compare($line->credit, $due) !== 0) {
            throw ValidationException::withMessages(['finance' => 'The posted APIT liability differs from the payroll total. Review the original journal.']);
        }

        return $line->setRelation('journalEntry', $journal);
    }

    private function due(PayrollPayslip $payslip): string
    {
        return $this->math->add($payslip->tax_deduction, $payslip->employerPaidApit?->amount ?? '0');
    }

    private function lockRun(int $tenantId, int $workspaceId, int $runId, int $expectedVersion): PayrollPayRun
    {
        $run = PayrollPayRun::query()->ownedByWorkspace($tenantId, $workspaceId)->lockForUpdate()->findOrFail($runId);
        if ($run->status !== PayRunStatus::Paid || $run->row_version !== $expectedVersion) {
            throw new ConflictHttpException('The pay run status or version changed. Refresh before matching the payment.');
        }

        return $run;
    }

    private function today(PayrollPayRun $run): string
    {
        return $this->timezones->todayDateString($run->tenant_id, $run->organization_unit_id);
    }

    private function advance(PayrollPayRun $run): int
    {
        $run->increment('row_version');

        return $run->row_version;
    }
}
