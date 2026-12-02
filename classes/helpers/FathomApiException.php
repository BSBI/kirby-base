<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use RuntimeException;

/**
 * The Fathom Analytics API could not be called, or answered with an error.
 * Messages never contain the API token.
 */
final class FathomApiException extends RuntimeException
{
}
