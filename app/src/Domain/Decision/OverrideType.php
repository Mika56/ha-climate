<?php

declare(strict_types=1);

namespace App\Domain\Decision;

enum OverrideType: string
{
    case Boost = 'boost';
    case Manual = 'manual';
    /** The user switched the room off until a given time (a fire is burning...). */
    case Stop = 'stop';
}
