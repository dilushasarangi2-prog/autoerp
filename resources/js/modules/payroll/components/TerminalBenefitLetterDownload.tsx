import { useState } from 'react';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { exportReportBlob } from '@/shared/utils/reportExport';

export function TerminalBenefitLetterDownload({ url, number }: { url: string; number: string }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);

    async function download() {
        setBusy(true);
        setError(null);
        try {
            await exportReportBlob({ url, format: 'pdf', filename: `${number}.pdf` });
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    return <div className="min-w-0 space-y-2">
        <Button size="sm" variant="secondary" aria-label={`Download PDF for ${number}`} loading={busy} onClick={() => void download()}>Download PDF</Button>
        {error && <ErrorAlert error={error} title="Unable to download the letter" inline showToast={false} />}
    </div>;
}
