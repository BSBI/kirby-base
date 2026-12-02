<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use RuntimeException;

/**
 * Cloudflare's API couldn't be called, or answered with an error. The message
 * never includes the API token.
 */
final class CloudflareApiException extends RuntimeException
{
}
