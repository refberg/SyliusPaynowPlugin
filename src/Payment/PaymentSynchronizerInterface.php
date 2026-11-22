<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Payment;

use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowException;
use Refberg\SyliusPaynowPlugin\Config\PaynowCredentials;
use Sylius\Component\Payment\Model\PaymentInterface;

interface PaymentSynchronizerInterface
{
    public const RESULT_INVALID = 'invalid';

    /**
     * @param string|null $notifiedExternalId Paynow externalId from a signed notification, when there is one
     *
     * @throws PaynowException
     *
     * @return string one of PaymentStateApplierInterface::RESULT_* or self::RESULT_INVALID
     */
    public function synchronize(PaymentInterface $payment, string $paymentId, PaynowCredentials $credentials, ?string $notifiedExternalId = null): string;
}
