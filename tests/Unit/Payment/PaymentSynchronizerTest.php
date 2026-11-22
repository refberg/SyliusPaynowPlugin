<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\Payment;

use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowException;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\PaynowClient;
use Refberg\SyliusPaynowPlugin\Config\Environment;
use Refberg\SyliusPaynowPlugin\Config\PaynowCredentials;
use Refberg\SyliusPaynowPlugin\Order\PaymentValidator;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\Payment\PaymentStateApplier;
use Refberg\SyliusPaynowPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentSynchronizer;
use Refberg\SyliusPaynowPlugin\Payment\PaymentSynchronizerInterface;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifier;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Payment\Model\PaymentInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Tests\Refberg\SyliusPaynowPlugin\Support\FakePaynow;
use Tests\Refberg\SyliusPaynowPlugin\Support\MemoryLogger;
use Tests\Refberg\SyliusPaynowPlugin\Support\PaymentStateMachine;

final class PaymentSynchronizerTest extends TestCase
{
    private const EXTERNAL_ID = 'order-1-3f2504e04f89';

    private FakePaynow $paynow;

    private PaynowClient $client;

    private MemoryLogger $logger;

    protected function setUp(): void
    {
        $this->paynow = new FakePaynow();
        $this->client = new PaynowClient(new MockHttpClient($this->paynow, 'https://' . FakePaynow::HOST), new SignatureVerifier());
        $this->logger = new MemoryLogger();
    }

    public function test_confirmed_payment_completes_the_sylius_payment(): void
    {
        [$payment, $paymentId] = $this->createdPayment();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);

        self::assertSame(PaymentStateApplierInterface::RESULT_COMPLETED, $this->synchronizer()->synchronize($payment, $paymentId, self::credentials(), self::EXTERNAL_ID));

        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame($paymentId, PaymentDetails::of($payment)->getCompletedPaymentId());
        self::assertSame([], $this->logger->records);
    }

    public function test_payment_with_a_changed_amount_is_not_applied(): void
    {
        [$payment, $paymentId] = $this->createdPayment();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
        $payment->setAmount(1501);
        $details = $payment->getDetails();

        self::assertSame(PaymentSynchronizerInterface::RESULT_INVALID, $this->synchronizer()->synchronize($payment, $paymentId, self::credentials()));

        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
        self::assertSame($details, $payment->getDetails());
        self::assertSame([[
            'level' => 'error',
            'message' => 'Paynow payment does not match the Sylius payment; state not changed.',
            'context' => ['payment_id' => null, 'paynow_payment_id' => $paymentId, 'errors' => ['amount does not match']],
        ]], $this->logger->records);
    }

    public function test_payment_with_another_notified_external_id_is_not_applied(): void
    {
        [$payment, $paymentId] = $this->createdPayment();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);

        self::assertSame(PaymentSynchronizerInterface::RESULT_INVALID, $this->synchronizer()->synchronize($payment, $paymentId, self::credentials(), 'order-1-000000000000'));

        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
    }

    public function test_api_failure_leaves_the_payment_unchanged(): void
    {
        [$payment, $paymentId] = $this->createdPayment();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
        $this->paynow->failNextRequest(500);
        $details = $payment->getDetails();

        try {
            $this->synchronizer()->synchronize($payment, $paymentId, self::credentials());
            self::fail('Expected an exception.');
        } catch (PaynowException) {
        }

        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
        self::assertSame($details, $payment->getDetails());
    }

    private function synchronizer(): PaymentSynchronizer
    {
        return new PaymentSynchronizer($this->client, new PaymentValidator(), new PaymentStateApplier(new PaymentStateMachine()), $this->logger);
    }

    /**
     * @return array{Payment, string}
     */
    private function createdPayment(): array
    {
        $paymentId = $this->client->createPayment(self::credentials(), [
            'amount' => 1500, 'currency' => 'PLN', 'externalId' => self::EXTERNAL_ID, 'description' => 'Order', 'buyer' => ['email' => 'buyer@example.com'],
        ], self::EXTERNAL_ID)->paymentId;

        $payment = new Payment();
        $payment->setAmount(1500);
        $payment->setCurrencyCode('PLN');
        $payment->setState(PaymentInterface::STATE_NEW);
        $details = PaymentDetails::of($payment);
        $details->addPayment($paymentId, self::EXTERNAL_ID, 1500, 'PLN', PaymentStatus::STATUS_NEW);
        $details->save();

        return [$payment, $paymentId];
    }

    private static function credentials(): PaynowCredentials
    {
        return new PaynowCredentials(FakePaynow::API_KEY, FakePaynow::SIGNATURE_KEY, Environment::Sandbox);
    }
}
