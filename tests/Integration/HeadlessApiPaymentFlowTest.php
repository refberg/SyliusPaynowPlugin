<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Integration;

use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Symfony\Component\HttpFoundation\Response;
use Tests\Refberg\SyliusPaynowPlugin\HeadlessApplication\HeadlessKernel;

final class HeadlessApiPaymentFlowTest extends IntegrationTestCase
{
    public function test_api_checkout_is_paid_by_a_signed_notification_without_the_shop(): void
    {
        $payment = $this->createPlacedOrder();

        $created = $this->postPaymentRequest([
            'paymentId' => $payment->getId(),
            'paymentMethodCode' => self::METHOD_CODE,
            'payload' => ['continue_url' => 'https://app.example/payment/return'],
        ]);

        self::assertSame('processing', $created['state'], (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $this->paynow->requests('POST'));
        [$paymentId] = $this->paynow->paymentIds();
        self::assertSame('https://app.example/payment/return', $this->paynow->payment($paymentId)['request']['continueUrl'] ?? null);

        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId)->getStatusCode());
        self::assertSame('completed', $this->reloadPayment($payment)->getState());
    }

    public function test_capture_without_continue_url_fails_without_calling_paynow(): void
    {
        $payment = $this->createPlacedOrder();

        $created = $this->postPaymentRequest([
            'paymentId' => $payment->getId(),
            'paymentMethodCode' => self::METHOD_CODE,
        ]);

        self::assertSame('failed', $created['state'], (string) $this->client->getResponse()->getContent());
        self::assertIsString(self::at($created, 'responseData', 'error'));
        self::assertStringContainsString('continue_url', self::at($created, 'responseData', 'error'));
        self::assertSame([], $this->paynow->requests());
    }

    protected static function getKernelClass(): string
    {
        return HeadlessKernel::class;
    }
}
