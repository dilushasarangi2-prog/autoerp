<?php

declare(strict_types=1);

namespace Modules\Payroll\Enums;

enum ApitCertificateDeliveryMethod: string
{
    case HandDelivery = 'hand_delivery';
    case Post = 'post';
    case SecureDigital = 'secure_digital';
}
