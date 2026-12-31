<?php

namespace App\Ai\Files;

use RuntimeException;

/** Why something cannot be read, in words for the model. */
class FilesProblem extends RuntimeException {}
