<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

enum PayoutOperator: string
{
    case HostManual = 'host-manual';
    case AffiliateLedger = 'affiliate-ledger';
}
