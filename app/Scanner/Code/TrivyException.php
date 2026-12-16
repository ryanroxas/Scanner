<?php

declare(strict_types=1);

namespace App\Scanner\Code;

use RuntimeException;

/** Trivy could not be run, or its output could not be understood. */
final class TrivyException extends RuntimeException {}
