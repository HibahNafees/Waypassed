<?php

namespace App\Planner;

use RuntimeException;

/** The model could not write a usable plan within the allowed rounds. $problems: why the last tries were rejected. */
class PlanRejected extends RuntimeException
{
    /** @param list<string> $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('The planner could not produce a plan that passes its own checks. Try a simpler or more specific request.');
    }
}
