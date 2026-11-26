<?php

namespace App\Enums;

enum LedgerEntryType: string
{
    /** Credits bought by the user (positive). */
    case Purchase = 'purchase';
    /** The maximum possible charge, reserved when a generation is submitted (negative). */
    case Hold = 'hold';
    /** The hold given back when the generation reaches a final state (positive). */
    case Release = 'release';
    /** The actual charge for a succeeded generation (negative). */
    case Settle = 'settle';
}
