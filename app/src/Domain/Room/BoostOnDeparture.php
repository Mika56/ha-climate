<?php

declare(strict_types=1);

namespace App\Domain\Room;

/**
 * What happens to a boost when everybody leaves the room while it runs.
 */
enum BoostOnDeparture: string
{
    /** The boost goes on until its end. */
    case Keep = 'keep';

    /** The boost ends: the room is treated as any vacant room. */
    case End = 'end';

    /** A notification asks whether to keep or end it; without an answer it goes on. */
    case Ask = 'ask';
}
