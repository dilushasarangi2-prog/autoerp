<?php

declare(strict_types=1);

namespace Modules\Payroll\DTOs;

final readonly class ApitEmployerYear
{
    public function __construct(
        public int $tenant,
        public int $workspace,
        public string $start,
        public string $tin,
        public string $legalName,
        public ?int $reviewRevisionId = null,
    ) {}
}
