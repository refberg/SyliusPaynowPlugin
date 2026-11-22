<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\CommandProvider;

use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Command\CapturePaymentRequest;
use Refberg\SyliusPaynowPlugin\CommandProvider\PaymentRequestCommandProvider;
use Sylius\Component\Payment\Model\PaymentRequestInterface;

final class PaymentRequestCommandProviderTest extends TestCase
{
    public function test_command_of_the_configured_class_carries_the_payment_request_id(): void
    {
        $paymentRequest = self::createStub(PaymentRequestInterface::class);
        $paymentRequest->method('getId')->willReturn('3f2504e0-4f89-11d3-9a0c-0305e82c3301');
        $provider = new PaymentRequestCommandProvider(CapturePaymentRequest::class);

        $command = $provider->provide($paymentRequest);

        self::assertTrue($provider->supports($paymentRequest));
        self::assertInstanceOf(CapturePaymentRequest::class, $command);
        self::assertSame('3f2504e0-4f89-11d3-9a0c-0305e82c3301', $command->getHash());
    }
}
