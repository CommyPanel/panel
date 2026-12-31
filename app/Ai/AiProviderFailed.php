<?php

namespace App\Ai;

use RuntimeException;

/** A provider could not be used. The message is for the person and never holds the key or the provider's raw answer. */
class AiProviderFailed extends RuntimeException {}
