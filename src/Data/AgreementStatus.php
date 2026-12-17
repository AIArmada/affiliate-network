<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

enum AgreementStatus: string
{
    case Proposed = 'proposed';
    case Accepted = 'accepted';
    case Superseded = 'superseded';
    case Rejected = 'rejected';
    case Terminated = 'terminated';
}
