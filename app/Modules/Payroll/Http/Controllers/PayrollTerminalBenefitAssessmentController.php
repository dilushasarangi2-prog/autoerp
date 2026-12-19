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

use Illuminate\Http\JsonResponse;
use Modules\Payroll\Http\Requests\PayrollTerminalBenefitAssessmentRequest;
use Modules\Payroll\Services\PayrollTerminalBenefitAssessmentService;

final class PayrollTerminalBenefitAssessmentController
{
    public function __invoke(PayrollTerminalBenefitAssessmentRequest $request, PayrollTerminalBenefitAssessmentService $assessment): JsonResponse
    {
        return response()->json(['data' => $assessment->calculate($request->validated())]);
    }
}
