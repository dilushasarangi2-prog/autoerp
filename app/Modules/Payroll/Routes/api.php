<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

use Illuminate\Support\Facades\Route;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Finance\Constants\FinancePermission;
use Modules\Payroll\Enums\TerminalBenefitAction;
use Modules\Payroll\Http\Controllers\PayrollAdjustmentController;
use Modules\Payroll\Http\Controllers\PayrollApitAnnualEmployerController;
use Modules\Payroll\Http\Controllers\PayrollApitAnnualReviewController;
use Modules\Payroll\Http\Controllers\PayrollApitCertificateIssuanceController;
use Modules\Payroll\Http\Controllers\PayrollApitCertificatePortalController;
use Modules\Payroll\Http\Controllers\PayrollApitCertificateReviewController;
use Modules\Payroll\Http\Controllers\PayrollApitPaymentReviewController;
use Modules\Payroll\Http\Controllers\PayrollApitRemittanceController;
use Modules\Payroll\Http\Controllers\PayrollAssignmentController;
use Modules\Payroll\Http\Controllers\PayrollComponentController;
use Modules\Payroll\Http\Controllers\PayrollEmployeeLookupController;
use Modules\Payroll\Http\Controllers\PayrollLoanController;
use Modules\Payroll\Http\Controllers\PayrollPayRunController;
use Modules\Payroll\Http\Controllers\PayrollPayslipController;
use Modules\Payroll\Http\Controllers\PayrollPeriodController;
use Modules\Payroll\Http\Controllers\PayrollStatutoryRuleController;
use Modules\Payroll\Http\Controllers\PayrollStructureController;
use Modules\Payroll\Http\Controllers\PayrollTaxTableController;
use Modules\Payroll\Http\Controllers\PayrollTerminalBenefitAnnualReviewController;
use Modules\Payroll\Http\Controllers\PayrollTerminalBenefitAssessmentController;
use Modules\Payroll\Http\Controllers\PayrollTerminalBenefitController;
use Modules\Payroll\Http\Controllers\PayrollTerminalBenefitEmployerController;
use Modules\Payroll\Http\Controllers\PayrollTerminalBenefitLetterController;
use Modules\Payroll\Http\Controllers\PayrollTerminalBenefitScheduleController;
use Modules\Payroll\Http\Controllers\PayrollWithholdingAssignmentController;
use Modules\Payroll\Services\PayrollAuthorizationService;

$tenantMiddleware = [
    'api',
    'auth:'.(string) config('module-auth.protected_route_guard', 'auth-api'),
    (string) config('core.current_user.middleware_alias', 'current.user'),
    (string) config('core.current_tenant.middleware_alias', 'current.tenant'),
];
$hrFeature = (string) config('tenant.entitlements.middleware_alias', 'tenant.feature').':'.TenantFeature::HR;
$middleware = [...$tenantMiddleware, (string) config('core.current_organization_unit.middleware_alias', 'current.organization-unit').':required', $hrFeature];
$permissionMiddleware = (string) config('user.tenant.permission_middleware_alias', 'tenant.permission');
$requires = static fn (string $permission): string => $permissionMiddleware.':'.$permission;

Route::prefix('api/v1/payroll/my-tax-certificates')->middleware([...$tenantMiddleware, $hrFeature])->group(function (): void {
    Route::get('', [PayrollApitCertificatePortalController::class, 'index']);
    Route::get('{id}/file', [PayrollApitCertificatePortalController::class, 'download'])->whereNumber('id');
    Route::post('{id}/acknowledge', [PayrollApitCertificatePortalController::class, 'acknowledge'])->whereNumber('id');
    Route::get('terminal-benefit-letters', [PayrollTerminalBenefitLetterController::class, 'myLetters']);
    Route::get('terminal-benefit-letters/{id}/file', [PayrollTerminalBenefitLetterController::class, 'downloadMyLetter'])->whereNumber('id');
});

Route::prefix('api/v1/payroll')->middleware($middleware)->name('api.v1.payroll.')->group(function () use ($requires): void {
    Route::get('employees/lookup', PayrollEmployeeLookupController::class)
        ->middleware($requires(implode(',', [PayrollAuthorizationService::MANAGE_LOANS, PayrollAuthorizationService::MANAGE_ADJUSTMENTS, PayrollAuthorizationService::CALCULATE_PAY_RUN, PayrollAuthorizationService::ASSIGN_SALARY, PayrollAuthorizationService::MANAGE_TAX_TABLES])));

    // Salary Components
    Route::get('components', [PayrollComponentController::class, 'index'])
        ->middleware($requires(PayrollAuthorizationService::VIEW_PAYROLL.','.PayrollAuthorizationService::MANAGE_COMPONENTS.','.PayrollAuthorizationService::MANAGE_STRUCTURES));
    Route::post('components', [PayrollComponentController::class, 'store'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_COMPONENTS));
    Route::get('components/{id}', [PayrollComponentController::class, 'show'])
        ->middleware($requires(PayrollAuthorizationService::VIEW_PAYROLL.','.PayrollAuthorizationService::MANAGE_COMPONENTS));
    Route::put('components/{id}', [PayrollComponentController::class, 'update'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_COMPONENTS));
    Route::delete('components/{id}', [PayrollComponentController::class, 'destroy'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_COMPONENTS));

    // Salary Structures
    Route::get('structures', [PayrollStructureController::class, 'index'])
        ->middleware($requires(PayrollAuthorizationService::VIEW_PAYROLL.','.PayrollAuthorizationService::MANAGE_STRUCTURES.','.PayrollAuthorizationService::ASSIGN_SALARY));
    Route::post('structures', [PayrollStructureController::class, 'store'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_STRUCTURES));
    Route::get('structures/{id}', [PayrollStructureController::class, 'show'])
        ->middleware($requires(PayrollAuthorizationService::VIEW_PAYROLL.','.PayrollAuthorizationService::MANAGE_STRUCTURES));
    Route::put('structures/{id}', [PayrollStructureController::class, 'update'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_STRUCTURES));
    Route::delete('structures/{id}', [PayrollStructureController::class, 'destroy'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_STRUCTURES));

    // Employee Assignments
    Route::get('assignments', [PayrollAssignmentController::class, 'index'])
        ->middleware($requires(PayrollAuthorizationService::VIEW_PAYROLL.','.PayrollAuthorizationService::ASSIGN_SALARY));
    Route::post('assignments', [PayrollAssignmentController::class, 'store'])
        ->middleware($requires(PayrollAuthorizationService::ASSIGN_SALARY));
    Route::get('assignments/{id}', [PayrollAssignmentController::class, 'show'])
        ->middleware($requires(PayrollAuthorizationService::VIEW_PAYROLL.','.PayrollAuthorizationService::ASSIGN_SALARY));
    Route::put('assignments/{id}', [PayrollAssignmentController::class, 'update'])
        ->middleware($requires(PayrollAuthorizationService::ASSIGN_SALARY));

    // Tax Tables
    Route::get('tax-tables', [PayrollTaxTableController::class, 'index'])
        ->middleware($requires(implode(',', [PayrollAuthorizationService::VIEW_PAYROLL, PayrollAuthorizationService::MANAGE_TAX_TABLES, PayrollAuthorizationService::CALCULATE_PAY_RUN])));
    Route::post('tax-tables', [PayrollTaxTableController::class, 'store'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_TAX_TABLES));
    Route::get('tax-tables/{id}', [PayrollTaxTableController::class, 'show'])
        ->middleware($requires(PayrollAuthorizationService::VIEW_PAYROLL.','.PayrollAuthorizationService::MANAGE_TAX_TABLES));
    Route::put('tax-tables/{id}', [PayrollTaxTableController::class, 'update'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_TAX_TABLES));
    Route::get('withholding-assignments', [PayrollWithholdingAssignmentController::class, 'index'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_TAX_TABLES));
    Route::post('withholding-assignments', [PayrollWithholdingAssignmentController::class, 'store'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_TAX_TABLES));
    Route::put('withholding-assignments/{id}', [PayrollWithholdingAssignmentController::class, 'update'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_TAX_TABLES));

    // Statutory Rules
    Route::get('statutory-rules', [PayrollStatutoryRuleController::class, 'index'])
        ->middleware($requires(PayrollAuthorizationService::VIEW_PAYROLL.','.PayrollAuthorizationService::MANAGE_STATUTORY_RULES));
    Route::post('statutory-rules', [PayrollStatutoryRuleController::class, 'store'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_STATUTORY_RULES));
    Route::put('statutory-rules/{id}', [PayrollStatutoryRuleController::class, 'update'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_STATUTORY_RULES));

    // Pay Periods
    Route::get('periods', [PayrollPeriodController::class, 'index'])
        ->middleware($requires(implode(',', [...PayrollAuthorizationService::PAY_RUN_ACCESS, PayrollAuthorizationService::MANAGE_PERIODS, PayrollAuthorizationService::MANAGE_LOANS, PayrollAuthorizationService::MANAGE_ADJUSTMENTS])));
    Route::post('periods', [PayrollPeriodController::class, 'store'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_PERIODS));
    Route::get('periods/{id}', [PayrollPeriodController::class, 'show'])
        ->middleware($requires(PayrollAuthorizationService::VIEW_PAYROLL.','.PayrollAuthorizationService::MANAGE_PERIODS));
    Route::get('periods/{id}/events', [PayrollPeriodController::class, 'events'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_PERIODS));
    Route::post('periods/{id}/close', [PayrollPeriodController::class, 'close'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_PERIODS));
    Route::post('periods/{id}/reopen', [PayrollPeriodController::class, 'reopen'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_PERIODS));

    // Pay Runs
    Route::get('pay-runs', [PayrollPayRunController::class, 'index'])
        ->middleware($requires(implode(',', PayrollAuthorizationService::PAY_RUN_ACCESS)));
    Route::post('pay-runs', [PayrollPayRunController::class, 'store'])
        ->middleware($requires(PayrollAuthorizationService::CALCULATE_PAY_RUN));
    Route::post('pay-runs/off-cycle', [PayrollPayRunController::class, 'storeOffCycle'])
        ->middleware($requires(PayrollAuthorizationService::CALCULATE_PAY_RUN));
    Route::delete('pay-runs/{id}/off-cycle', [PayrollPayRunController::class, 'discardOffCycle'])
        ->middleware($requires(PayrollAuthorizationService::CALCULATE_PAY_RUN));
    Route::post('pay-runs/{id}/cancel', [PayrollPayRunController::class, 'cancel'])
        ->middleware($requires(PayrollAuthorizationService::CALCULATE_PAY_RUN));
    Route::get('pay-runs/{id}', [PayrollPayRunController::class, 'show'])
        ->middleware($requires(PayrollAuthorizationService::VIEW_PAYROLL));
    Route::post('pay-runs/{id}/calculate', [PayrollPayRunController::class, 'calculate'])
        ->middleware($requires(PayrollAuthorizationService::CALCULATE_PAY_RUN));
    Route::post('pay-runs/{id}/approve', [PayrollPayRunController::class, 'approve'])
        ->middleware($requires(PayrollAuthorizationService::APPROVE_PAY_RUN));
    Route::post('pay-runs/{id}/pay', [PayrollPayRunController::class, 'pay'])
        ->middleware($requires(PayrollAuthorizationService::PAY_PAY_RUN));
    Route::post('pay-runs/{id}/reverse', [PayrollPayRunController::class, 'reverse'])
        ->middleware($requires(PayrollAuthorizationService::REVERSE_PAY_RUN));
    Route::post('pay-runs/{id}/replacement', [PayrollPayRunController::class, 'replace'])
        ->middleware($requires(PayrollAuthorizationService::CALCULATE_PAY_RUN));

    Route::prefix('pay-runs/{id}/apit-remittances')->whereNumber('id')->group(function () use ($requires): void {
        $finance = (string) config('tenant.entitlements.middleware_alias', 'tenant.feature').':'.TenantFeature::FINANCE;
        $read = [$finance, $requires(implode(',', PayrollAuthorizationService::PAY_RUN_ACCESS)), $requires(FinancePermission::JOURNALS_VIEW)];
        Route::get('employees', [PayrollApitRemittanceController::class, 'employees'])->middleware($read);
        Route::get('history', [PayrollApitRemittanceController::class, 'history'])->middleware($read);
        Route::get('finance-payments', [PayrollApitRemittanceController::class, 'candidates'])->middleware($read);
        Route::post('', [PayrollApitRemittanceController::class, 'store'])->middleware([...$read, $requires(PayrollAuthorizationService::PAY_PAY_RUN)]);
        Route::post('{remittance}/remove', [PayrollApitRemittanceController::class, 'remove'])->whereNumber('remittance')
            ->middleware([...$read, $requires(PayrollAuthorizationService::REVERSE_PAY_RUN)]);
    });

    Route::prefix('terminal-benefits')->group(function () use ($requires): void {
        $access = $requires(implode(',', PayrollAuthorizationService::PAY_RUN_ACCESS));
        $finance = (string) config('tenant.entitlements.middleware_alias', 'tenant.feature').':'.TenantFeature::FINANCE;
        $canPostPayment = [$finance, $requires(PayrollAuthorizationService::PAY_PAY_RUN), $requires(FinancePermission::JOURNALS_POST)];
        $canMatchPayment = [$finance, $requires(PayrollAuthorizationService::PAY_PAY_RUN), $requires(FinancePermission::JOURNALS_VIEW)];
        Route::get('', [PayrollTerminalBenefitController::class, 'index'])->middleware($access);
        Route::get('annual-review', PayrollTerminalBenefitAnnualReviewController::class)
            ->middleware($requires(PayrollAuthorizationService::VIEW_PAYROLL));
        Route::get('annual-review/schedule02', [PayrollTerminalBenefitAnnualReviewController::class, 'download'])
            ->middleware([$requires(PayrollAuthorizationService::VIEW_PAYROLL), $requires(PayrollAuthorizationService::PAY_PAY_RUN)]);
        Route::get('employees', [PayrollTerminalBenefitController::class, 'employees'])
            ->middleware($requires(PayrollAuthorizationService::CALCULATE_PAY_RUN));
        Route::get('{id}', [PayrollTerminalBenefitController::class, 'show'])->whereNumber('id')->middleware($access);
        Route::get('{id}/employer-evidence', [PayrollTerminalBenefitEmployerController::class, 'index'])->whereNumber('id')
            ->middleware($requires(PayrollAuthorizationService::PAY_PAY_RUN));
        Route::post('{id}/employer-evidence', [PayrollTerminalBenefitEmployerController::class, 'store'])->whereNumber('id')
            ->middleware($requires(PayrollAuthorizationService::PAY_PAY_RUN));
        Route::get('{id}/schedule02-evidence', [PayrollTerminalBenefitScheduleController::class, 'index'])->whereNumber('id')
            ->middleware($requires(PayrollAuthorizationService::PAY_PAY_RUN));
        Route::post('{id}/schedule02-evidence', [PayrollTerminalBenefitScheduleController::class, 'store'])->whereNumber('id')
            ->middleware($requires(PayrollAuthorizationService::PAY_PAY_RUN));
        Route::prefix('{id}/letters')->where(['id' => '[0-9]+'])->middleware($requires(PayrollAuthorizationService::PAY_PAY_RUN))
            ->group(function (): void {
                Route::get('', [PayrollTerminalBenefitLetterController::class, 'index']);
                Route::post('prepare', [PayrollTerminalBenefitLetterController::class, 'prepare']);
                Route::post('', [PayrollTerminalBenefitLetterController::class, 'store']);
                Route::post('{letter}/share', [PayrollTerminalBenefitLetterController::class, 'share'])->whereNumber('letter');
                Route::get('{letter}/file', [PayrollTerminalBenefitLetterController::class, 'download'])->whereNumber('letter');
            });
        Route::post('', [PayrollTerminalBenefitController::class, 'store'])
            ->middleware($requires(PayrollAuthorizationService::CALCULATE_PAY_RUN));
        Route::post('assessment', PayrollTerminalBenefitAssessmentController::class)
            ->middleware($requires(PayrollAuthorizationService::CALCULATE_PAY_RUN));
        Route::get('funding-accounts', [PayrollTerminalBenefitController::class, 'fundingAccounts'])->middleware($canPostPayment);
        Route::post('{id}/payments', [PayrollTerminalBenefitController::class, 'recordPayment'])->whereNumber('id')->middleware($canPostPayment);
        Route::post('{id}/payments/{payment}/reverse', [PayrollTerminalBenefitController::class, 'reversePayment'])
            ->whereNumber('id')->whereNumber('payment')
            ->middleware([$finance, $requires(PayrollAuthorizationService::REVERSE_PAY_RUN), $requires(FinancePermission::JOURNALS_REVERSE)]);
        Route::get('{id}/finance-payments', [PayrollTerminalBenefitController::class, 'financeCandidates'])->whereNumber('id')->middleware($canMatchPayment);
        Route::get('{id}/funding-receipts', [PayrollTerminalBenefitController::class, 'fundingReceipts'])->whereNumber('id')->middleware($canMatchPayment);
        Route::post('{id}/post-funded', [PayrollTerminalBenefitController::class, 'transition'])->whereNumber('id')
            ->defaults('action', TerminalBenefitAction::Post->value)->defaults('uses_funding_receipt', true)->middleware($canMatchPayment);
        Route::post('{id}/directions/{event}/issue-evidence', [PayrollTerminalBenefitController::class, 'completeDirectionEvidence'])
            ->whereNumber(['id', 'event'])->middleware($requires(PayrollAuthorizationService::PAY_PAY_RUN));
        Route::post('{id}/payment-matches', [PayrollTerminalBenefitController::class, 'matchPayment'])->whereNumber('id')->middleware($canMatchPayment);
        Route::post('{id}/payments/{payment}/remove-match', [PayrollTerminalBenefitController::class, 'removeMatch'])
            ->whereNumber('id')->whereNumber('payment')
            ->middleware([$finance, $requires(PayrollAuthorizationService::REVERSE_PAY_RUN), $requires(FinancePermission::JOURNALS_VIEW)]);

        foreach (TerminalBenefitAction::cases() as $action) {
            $permission = match ($action) {
                TerminalBenefitAction::Approve => PayrollAuthorizationService::APPROVE_PAY_RUN,
                TerminalBenefitAction::Cancel => PayrollAuthorizationService::CALCULATE_PAY_RUN,
                TerminalBenefitAction::Post, TerminalBenefitAction::Direction, TerminalBenefitAction::Expiry => PayrollAuthorizationService::PAY_PAY_RUN,
                TerminalBenefitAction::Reverse, TerminalBenefitAction::ReverseResolution => PayrollAuthorizationService::REVERSE_PAY_RUN,
            };
            Route::post('{id}/'.$action->value, [PayrollTerminalBenefitController::class, 'transition'])
                ->whereNumber('id')->defaults('action', $action->value)->middleware($requires($permission));
        }
    });

    // Payslips
    Route::get('payslips', [PayrollPayslipController::class, 'index'])
        ->middleware($requires(PayrollAuthorizationService::VIEW_PAYSLIPS.','.PayrollAuthorizationService::VIEW_PAYROLL));
    Route::get('payslips/{id}', [PayrollPayslipController::class, 'show'])
        ->middleware($requires(PayrollAuthorizationService::VIEW_PAYSLIPS.','.PayrollAuthorizationService::VIEW_PAYROLL));
    Route::get('payslips/{id}/apit-annual-review', PayrollApitAnnualReviewController::class)->whereNumber('id')
        ->middleware([
            $requires(PayrollAuthorizationService::VIEW_PAYSLIPS.','.PayrollAuthorizationService::VIEW_PAYROLL),
            $requires(PayrollAuthorizationService::REVIEW_APIT_CERTIFICATES),
        ]);
    Route::get('payslips/{id}/apit-annual-review/worksheet', [PayrollApitAnnualReviewController::class, 'download'])->whereNumber('id')
        ->middleware([
            $requires(PayrollAuthorizationService::VIEW_PAYSLIPS.','.PayrollAuthorizationService::VIEW_PAYROLL),
            $requires(PayrollAuthorizationService::REVIEW_APIT_CERTIFICATES),
            $requires(PayrollAuthorizationService::PAY_PAY_RUN),
        ]);
    Route::prefix('payslips/{id}/apit-annual-review/statement')->whereNumber('id')->middleware([
        $requires(PayrollAuthorizationService::VIEW_PAYSLIPS.','.PayrollAuthorizationService::VIEW_PAYROLL),
        $requires(PayrollAuthorizationService::REVIEW_APIT_CERTIFICATES),
    ])->group(function () use ($requires): void {
        Route::get('', [PayrollApitAnnualReviewController::class, 'statement']);
        Route::get('worksheet', [PayrollApitAnnualReviewController::class, 'downloadStatement'])
            ->middleware($requires(PayrollAuthorizationService::PAY_PAY_RUN));
    });
    $externalRegisters = static function (): void {
        Route::get('employees', [PayrollApitCertificateReviewController::class, 'externalEmployees'])->name('external-employees');
        Route::get('{employeeId}', [PayrollApitCertificateReviewController::class, 'externalReview'])->whereNumber('employeeId')->name('external-review');
        Route::put('{employeeId}', [PayrollApitCertificateReviewController::class, 'recordEvidence'])->whereNumber('employeeId')->name('external-record');
        Route::get('{employeeId}/history', [PayrollApitCertificateReviewController::class, 'evidenceHistory'])->whereNumber('employeeId')->name('external-history');
    };
    Route::prefix('payslips/{id}/apit-annual-review/external-register')->whereNumber('id')->name('payslip-annual.')
        ->middleware([
            $requires(PayrollAuthorizationService::VIEW_PAYSLIPS.','.PayrollAuthorizationService::VIEW_PAYROLL),
            $requires(PayrollAuthorizationService::REVIEW_APIT_CERTIFICATES),
            $requires(PayrollAuthorizationService::MANAGE_APIT_CERTIFICATE_EVIDENCE),
        ])->group($externalRegisters);
    Route::prefix('apit-annual-employers')->name('apit-annual-employers.')->middleware([
        $requires(PayrollAuthorizationService::VIEW_PAYSLIPS.','.PayrollAuthorizationService::VIEW_PAYROLL),
        $requires(PayrollAuthorizationService::REVIEW_APIT_CERTIFICATES),
    ])->group(function () use ($requires, $externalRegisters): void {
        Route::get('', [PayrollApitAnnualEmployerController::class, 'index'])->name('index');
        Route::get('{id}/history', [PayrollApitAnnualEmployerController::class, 'history'])->whereNumber('id')->name('history');
        Route::middleware($requires(PayrollAuthorizationService::CONFIRM_APIT_CERTIFICATE_EMPLOYER))->group(function (): void {
            Route::post('', [PayrollApitAnnualEmployerController::class, 'confirm'])->name('confirm');
            Route::put('{id}', [PayrollApitAnnualEmployerController::class, 'confirm'])->whereNumber('id')->name('revise');
            Route::post('{id}/withdraw', [PayrollApitAnnualEmployerController::class, 'withdraw'])->whereNumber('id')->name('withdraw');
        });
        Route::get('{id}/review', PayrollApitAnnualReviewController::class)->whereNumber('id')->name('review');
        Route::get('{id}/review/worksheet', [PayrollApitAnnualReviewController::class, 'download'])->whereNumber('id')->name('worksheet')
            ->middleware($requires(PayrollAuthorizationService::PAY_PAY_RUN));
        Route::get('{id}/review/statement', [PayrollApitAnnualReviewController::class, 'statement'])->whereNumber('id')->name('statement');
        Route::get('{id}/review/statement/worksheet', [PayrollApitAnnualReviewController::class, 'downloadStatement'])->whereNumber('id')->name('statement-worksheet')
            ->middleware($requires(PayrollAuthorizationService::PAY_PAY_RUN));
        Route::prefix('{id}/review/statement/payments')->whereNumber('id')->middleware($requires(PayrollAuthorizationService::VIEW_PAYROLL))
            ->group(function () use ($requires): void {
                Route::get('history', [PayrollApitPaymentReviewController::class, 'history'])->name('payment-history');
                Route::middleware($requires(PayrollAuthorizationService::PAY_PAY_RUN))->group(function (): void {
                    Route::put('', [PayrollApitPaymentReviewController::class, 'record'])->name('record-payment');
                    Route::post('withdraw', [PayrollApitPaymentReviewController::class, 'withdraw'])->name('withdraw-payment');
                });
            });
        Route::prefix('{id}/review/external-register')->whereNumber('id')
            ->middleware($requires(PayrollAuthorizationService::MANAGE_APIT_CERTIFICATE_EVIDENCE))->group($externalRegisters);
    });
    Route::prefix('payslips/{id}/apit-certificate-review')->whereNumber('id')
        ->middleware([
            $requires(PayrollAuthorizationService::VIEW_PAYSLIPS.','.PayrollAuthorizationService::VIEW_PAYROLL),
            $requires(PayrollAuthorizationService::REVIEW_APIT_CERTIFICATES),
        ])->group(function () use ($requires): void {
            Route::get('', PayrollApitCertificateReviewController::class);
            Route::get('evidence/history', [PayrollApitCertificateReviewController::class, 'evidenceHistory']);
            Route::middleware($requires(PayrollAuthorizationService::ISSUE_APIT_CERTIFICATES))->group(function (): void {
                Route::post('issuance/prepare', [PayrollApitCertificateIssuanceController::class, 'prepare']);
                Route::post('issuance', [PayrollApitCertificateIssuanceController::class, 'issue']);
            });
            Route::get('employer/history', [PayrollApitCertificateReviewController::class, 'employerHistory']);
            Route::put('employer', [PayrollApitCertificateReviewController::class, 'confirmEmployer'])
                ->middleware($requires(PayrollAuthorizationService::CONFIRM_APIT_CERTIFICATE_EMPLOYER));
            Route::put('evidence', [PayrollApitCertificateReviewController::class, 'recordEvidence'])
                ->middleware($requires(PayrollAuthorizationService::MANAGE_APIT_CERTIFICATE_EVIDENCE));
            Route::post('evidence/withdraw', [PayrollApitCertificateReviewController::class, 'withdrawEvidence'])
                ->middleware($requires(PayrollAuthorizationService::MANAGE_APIT_CERTIFICATE_EVIDENCE));
        });
    Route::prefix('apit-certificates')->middleware([
        $requires(PayrollAuthorizationService::VIEW_PAYSLIPS.','.PayrollAuthorizationService::VIEW_PAYROLL),
        $requires(PayrollAuthorizationService::REVIEW_APIT_CERTIFICATES),
        $requires(PayrollAuthorizationService::ISSUE_APIT_CERTIFICATES),
    ])->group(function (): void {
        Route::get('', [PayrollApitCertificateIssuanceController::class, 'index']);
        Route::get('external/employees', [PayrollApitCertificateIssuanceController::class, 'externalEmployees']);
        Route::post('external/prepare', [PayrollApitCertificateIssuanceController::class, 'prepareExternal']);
        Route::post('external/issue', [PayrollApitCertificateIssuanceController::class, 'issueExternal']);
        Route::prefix('external/employers/{employerId}/employees/{employeeId}')->whereNumber(['employerId', 'employeeId'])->group(function (): void {
            Route::get('', [PayrollApitCertificateIssuanceController::class, 'historicalDraft']);
            Route::post('prepare', [PayrollApitCertificateIssuanceController::class, 'prepareHistorical']);
            Route::post('issue', [PayrollApitCertificateIssuanceController::class, 'issueHistorical']);
        });
        Route::get('{id}/file', [PayrollApitCertificateIssuanceController::class, 'download'])->whereNumber('id');
        Route::post('{id}/delivery', [PayrollApitCertificateIssuanceController::class, 'deliver'])->whereNumber('id');
        Route::post('{id}/publish', [PayrollApitCertificateIssuanceController::class, 'publish'])->whereNumber('id');
    });

    // Adjustments
    Route::get('adjustments', [PayrollAdjustmentController::class, 'index'])
        ->middleware($requires(implode(',', [PayrollAuthorizationService::VIEW_PAYROLL, PayrollAuthorizationService::MANAGE_ADJUSTMENTS, PayrollAuthorizationService::CALCULATE_PAY_RUN])));
    Route::post('adjustments', [PayrollAdjustmentController::class, 'store'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_ADJUSTMENTS));
    Route::get('adjustments/retroactive-employees', [PayrollAdjustmentController::class, 'retroactiveEmployees'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_ADJUSTMENTS));
    Route::post('adjustments/calculate-retro-arrears', [PayrollAdjustmentController::class, 'calculateRetroArrears'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_ADJUSTMENTS));
    Route::patch('adjustments/{id}/cancel', [PayrollAdjustmentController::class, 'cancel'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_ADJUSTMENTS));

    // Loans and Advances
    Route::get('loans', [PayrollLoanController::class, 'index'])
        ->middleware($requires(PayrollAuthorizationService::VIEW_PAYROLL.','.PayrollAuthorizationService::MANAGE_LOANS));
    Route::post('loans', [PayrollLoanController::class, 'store'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_LOANS));
    Route::get('loans/{id}', [PayrollLoanController::class, 'show'])
        ->middleware($requires(PayrollAuthorizationService::VIEW_PAYROLL.','.PayrollAuthorizationService::MANAGE_LOANS));
    Route::post('loans/{id}/approve', [PayrollLoanController::class, 'approve'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_LOANS));
    Route::post('loans/{id}/disburse', [PayrollLoanController::class, 'disburse'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_LOANS));
    Route::post('loans/{id}/cancel', [PayrollLoanController::class, 'cancel'])
        ->middleware($requires(PayrollAuthorizationService::MANAGE_LOANS));
});
