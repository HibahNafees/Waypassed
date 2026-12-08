<?php

namespace App\Ai;

use RuntimeException;

/** Fire's upstream provider refused the model (502 PROVIDER_UNAVAILABLE). Not run, not billed. */
class ProviderUnavailable extends RuntimeException {}
