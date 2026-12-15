<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

enum SettlementStatus: string
{
    case Draft = 'draft';
    case Issued = 'issued';
    case Paid = 'paid';
    case CreditSettled = 'credit_settled';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Issued => 'Issued',
            self::Paid => 'Paid',
            self::CreditSettled => 'Credit settled',
            self::Void => 'Void',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Issued => 'info',
            self::Paid => 'success',
            self::CreditSettled => 'info',
            self::Void => 'danger',
        };
    }
}
