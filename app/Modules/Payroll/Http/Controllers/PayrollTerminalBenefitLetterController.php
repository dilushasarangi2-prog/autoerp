<?php

declare(strict_types=1);

namespace Modules\Payroll\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollTerminalBenefit;
use Modules\Payroll\Models\PayrollTerminalBenefitLetter;
use Modules\Payroll\Models\PayrollTerminalBenefitLetterShare;
use Modules\Payroll\Services\PayrollTerminalBenefitLetters;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PayrollTerminalBenefitLetterController
{
    public function __construct(private readonly PayrollTerminalBenefitLetters $letters) {}

    public function index(PayrollRequest $request, int $id): JsonResponse
    {
        $benefit = $this->benefit($request, $id);
        $recipient = $this->letters->recipient($benefit);
        $payer = $benefit->employerEvidence()->first();
        $records = $benefit->letters()->withExists(['replacement', 'shares as shared_with_recipient' => fn ($shares) => $shares->where('recipient_id', $recipient['id'] ?? null)])
            ->latest('id')->paginate($request->perPage())->through(static function (PayrollTerminalBenefitLetter $letter) use ($benefit, $payer): array {
                $employerChanged = $letter->employerChanged($payer);

                return [
                    'id' => $letter->id,
                    'number' => $letter->number,
                    'signed_on' => $letter->signed_on->toDateString(),
                    'superseded' => $letter->replacement_exists,
                    'shared_with_recipient' => $letter->shared_with_recipient,
                    'assessment_updated' => $letter->benefit_version !== $benefit->row_version || $employerChanged,
                    'employer_changed' => $employerChanged,
                ];
            });

        return response()->json($records->toArray() + ['recipient' => $recipient])->header('Cache-Control', 'private, no-store');
    }

    public function prepare(PayrollRequest $request, int $id): JsonResponse
    {
        $details = $request->validate($this->detailsRules());
        $details['expected_version'] = (int) $details['expected_version'];

        return response()->json(['data' => $this->letters->prepare($request->tenantId(), $this->workspace($request), $id, $details)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(PayrollRequest $request, int $id): JsonResponse
    {
        $details = $request->validate($this->detailsRules() + [
            'fingerprint' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'replace' => ['sometimes', 'accepted'],
            'signed_and_checked' => ['required', 'accepted'],
            'letter' => ['required', 'file', 'mimetypes:application/pdf', 'max:'.PayrollTerminalBenefitLetters::MAX_PDF_KB],
        ]);
        $details['expected_version'] = (int) $details['expected_version'];
        $letter = $this->letters->record($request->tenantId(), $this->workspace($request), $id, (int) $request->currentUserId(), $details, $request->file('letter'));

        return response()->json(['data' => $letter->only(['id', 'number'])], 201)->header('Cache-Control', 'private, no-store');
    }

    public function share(PayrollRequest $request, int $id, int $letter): Response
    {
        $details = $request->validate([
            'recipient_id' => ['required', 'integer', 'min:1'],
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);
        $this->letters->share($request->tenantId(), $this->workspace($request), $id, $letter, (int) $request->currentUserId(), (int) $details['recipient_id'], (int) $details['expected_version']);

        return response()->noContent(headers: ['Cache-Control' => 'private, no-store']);
    }

    public function download(PayrollRequest $request, int $id, int $letter): StreamedResponse
    {
        return $this->letters->download($this->benefit($request, $id)->letters()->findOrFail($letter));
    }

    public function myLetters(TenantScopedRequest $request): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:1000000']]);
        $records = $this->letters->sharedWith($request->tenantId(), (int) $request->currentUserId())->with(['letter.benefit:id,row_version', 'letter.benefit.employerEvidence'])
            ->latest('id')->paginate($request->perPage())->through(static function (PayrollTerminalBenefitLetterShare $share): array {
                $letter = $share->letter;
                $evidence = $letter->evidence;

                return [
                    'id' => $share->id,
                    'number' => $letter->number,
                    'employer_name' => $evidence['employer']['name'],
                    'signed_on' => $letter->signed_on->toDateString(),
                    'assessment_updated' => $letter->benefit_version !== $letter->benefit->row_version || $letter->employerChanged($letter->benefit->employerEvidence),
                ];
            });

        return response()->json($records)->header('Cache-Control', 'private, no-store');
    }

    public function downloadMyLetter(TenantScopedRequest $request, int $id): StreamedResponse
    {
        $share = $this->letters->sharedWith($request->tenantId(), (int) $request->currentUserId())->with('letter')->findOrFail($id);

        return $this->letters->download($share->letter);
    }

    private function detailsRules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:1'],
            'service_from' => ['required', 'date_format:Y-m-d'],
            'signed_on' => ['required', 'date_format:Y-m-d'],
            'gratuity_basis' => ['nullable', 'string', 'max:200'],
            'gratuity_uniform' => ['nullable', Rule::in(['yes', 'no'])],
            'pension_uniform' => ['nullable', Rule::in(['yes', 'no'])],
            'other_cash_description' => ['nullable', 'string', 'max:200'],
        ];
    }

    private function benefit(PayrollRequest $request, int $id): PayrollTerminalBenefit
    {
        return PayrollTerminalBenefit::query()->inWorkspace($request->tenantId(), $this->workspace($request))->findOrFail($id);
    }

    private function workspace(PayrollRequest $request): int
    {
        return $request->organizationUnitId() ?? abort(403, 'A payroll workspace is required.');
    }
}
