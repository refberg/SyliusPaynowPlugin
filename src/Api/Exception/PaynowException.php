<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Api\Exception;

use RuntimeException;

/**
 * Base exception for Paynow communication problems.
 *
 * Messages never contain credentials, signatures or raw request bodies,
 * so they are safe to log and to store in PaymentRequest::$responseData.
 */
class PaynowException extends RuntimeException
{
}
