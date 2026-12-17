<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

enum SettlementResponsibility: string
{
    case Merchant = 'merchant';
    case Network = 'network';
}
