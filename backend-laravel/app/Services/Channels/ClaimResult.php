<?php

namespace App\Services\Channels;

enum ClaimResult
{
    case Acquired;
    case InFlight;
    case Confirmed;
    case Blocked;
    case Review;
}
