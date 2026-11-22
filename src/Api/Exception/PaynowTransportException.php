<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Api\Exception;

/**
 * Network-level failure (timeout, DNS, TLS). Always safe to retry.
 */
final class PaynowTransportException extends PaynowException
{
}
