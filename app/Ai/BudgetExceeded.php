<?php

namespace App\Ai;

use RuntimeException;

/** Thrown before a Fire call that could push spending past a cap. Nothing was sent or charged. */
class BudgetExceeded extends RuntimeException {}
