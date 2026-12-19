<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Notification;

use Refberg\SyliusPaynowPlugin\Config\PaynowCredentials;

/**
 * parse() and parseStoredPayload() return null for anything that is not a correctly signed, well-formed notification.
 */
interface NotificationParserInterface
{
    public function parse(string $rawBody, ?string $signature, PaynowCredentials $credentials): Notification|RefundNotification|null;

    public function parseStoredPayload(mixed $payload, PaynowCredentials $credentials): Notification|RefundNotification|null;
}
