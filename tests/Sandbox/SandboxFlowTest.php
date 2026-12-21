<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Sandbox;

use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\Model\RefundStatus;
use Refberg\SyliusPaynowPlugin\Api\PaynowClientInterface;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPaynowPlugin\Config\PaynowCredentials;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentTransitions;
use Tests\Refberg\SyliusPaynowPlugin\Integration\IntegrationTestCase;
use Tests\Refberg\SyliusPaynowPlugin\Support\SandboxEnvironment;
use function array_key_first;
use function fwrite;
use function json_encode;
use function sleep;
use function sprintf;
use function time;
use const STDERR;

/**
 * End-to-end checks against the real Paynow sandbox (api.sandbox.paynow.pl). Never part of CI.
 *
 * Run with:
 *   PAYNOW_SANDBOX=1 vendor/bin/phpunit --testsuite=sandbox
 *
 * Add PAYNOW_SANDBOX_MANUAL=1 to also run the tests that wait for the printed sandbox paywall to be
 * paid with a BLIK test code, in a browser or with tests/Sandbox/pay.cjs. Paynow notifications cannot
 * reach a local machine, so the payment state is taken from the Paynow API, like after the customer
 * returns to the shop.
 */
final class SandboxFlowTest extends IntegrationTestCase
{
    private const POLL_SECONDS = 300;

    protected function setUp(): void
    {
        if (!SandboxEnvironment::isEnabled()) {
            self::markTestSkipped('Set PAYNOW_SANDBOX=1 to run tests against the Paynow sandbox.');
        }

        parent::setUp();

        // Paynow rejects continueUrl on some hosts (e.g. shop.example.com); example.com is accepted.
        $this->client->setServerParameters(['HTTP_HOST' => 'example.com', 'HTTPS' => 'on']);
    }

    public function test_payment_is_created_and_its_status_read_back(): void
    {
        $payment = $this->createPlacedOrder();
        self::assertStringStartsWith('https://paywall.sandbox.paynow.pl/', $this->payInShop());

        $details = $this->details($payment);
        $paymentId = $details->getCurrentPaymentId();
        self::assertNotNull($paymentId);
        self::assertSame(1500, $details->getAmount($paymentId));
        self::assertSame('PLN', $details->getCurrency($paymentId));
        self::assertSame(PaymentStatus::STATUS_NEW, $this->paynowClient()->getPaymentStatus($this->credentials($payment), $paymentId)->status);
    }

    public function test_cancelling_the_payment_expires_the_paynow_payment(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $paymentId = $this->details($payment)->getCurrentPaymentId();
        self::assertNotNull($paymentId);

        $this->applyTransition($payment, PaymentTransitions::TRANSITION_CANCEL);

        $cancelRequests = $this->paymentRequests(PaymentRequestInterface::ACTION_CANCEL);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $cancelRequests[0]->getState(), (string) json_encode($cancelRequests[0]->getResponseData()));
        self::assertSame('cancelled', $this->reloadPayment($payment)->getState());
        self::assertSame(PaymentStatus::STATUS_EXPIRED, $this->paynowClient()->getPaymentStatus($this->credentials($payment), $paymentId)->status);
    }

    public function test_paid_order_is_completed_and_can_be_refunded(): void
    {
        $this->requireManualPayment();

        $payment = $this->createPlacedOrder();
        fwrite(STDERR, sprintf("\nPay this sandbox payment with BLIK code 111111 within %d s: %s\n", self::POLL_SECONDS, $this->payInShop()));
        $payment = $this->waitForPaymentState($payment, 'completed');

        self::assertSame('paid', $payment->getOrder()?->getPaymentState());
        self::assertNotNull(PaymentDetails::of($payment)->getCompletedPaymentId());

        $this->applyTransition($payment, PaymentTransitions::TRANSITION_REFUND);

        $refundRequests = $this->paymentRequests(PaymentRequestInterface::ACTION_REFUND);
        self::assertCount(1, $refundRequests);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $refundRequests[0]->getState(), (string) json_encode($refundRequests[0]->getResponseData()));
        $refunds = $this->details($payment)->refunds();
        self::assertCount(1, $refunds);
        $refundId = array_key_first($refunds);
        self::assertSame(1500, $refunds[$refundId]['amount']);
        self::assertContains(
            $this->paynowClient()->getRefundStatus($this->credentials($payment), $refundId)->status,
            [RefundStatus::STATUS_NEW, RefundStatus::STATUS_PENDING, RefundStatus::STATUS_SUCCESSFUL],
        );
    }

    public function test_failed_payment_is_expired_so_the_customer_pays_again_from_the_shop(): void
    {
        $this->requireManualPayment();

        $payment = $this->createPlacedOrder();
        fwrite(STDERR, sprintf("\nPay this sandbox payment with BLIK code 444444 (error) within %d s: %s\n", self::POLL_SECONDS, $this->payInShop()));
        $paymentId = $this->details($payment)->getCurrentPaymentId();
        self::assertNotNull($paymentId);

        $deadline = time() + self::POLL_SECONDS;
        do {
            sleep(5);
            $this->returnToShop();
            $captureState = $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE)[0]->getState();
        } while (PaymentRequestInterface::STATE_FAILED !== $captureState && time() < $deadline);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $captureState);
        self::assertSame('new', $this->reloadPayment($payment)->getState());
        self::assertSame(PaymentStatus::STATUS_ERROR, $this->details($payment)->getStatus($paymentId));
        self::assertSame(PaymentStatus::STATUS_EXPIRED, $this->paynowClient()->getPaymentStatus($this->credentials($payment), $paymentId)->status);
    }

    private function requireManualPayment(): void
    {
        if (!SandboxEnvironment::isManual()) {
            self::markTestSkipped('Set PAYNOW_SANDBOX_MANUAL=1 to pay the sandbox payment yourself.');
        }
    }

    /**
     * Opens the after-pay page (the customer coming back), which makes the plugin ask the Paynow API for the status.
     */
    private function returnToShop(): void
    {
        $captureRequests = $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE);
        self::assertNotEmpty($captureRequests);
        $this->client->request('GET', '/en_US/order/after-pay/' . $captureRequests[0]->getId());
    }

    private function waitForPaymentState(PaymentInterface $payment, string $state): PaymentInterface
    {
        $deadline = time() + self::POLL_SECONDS;
        do {
            $this->returnToShop();
            $payment = $this->reloadPayment($payment);
            if ($state === $payment->getState()) {
                return $payment;
            }

            sleep(5);
        } while (time() < $deadline);

        $details = PaymentDetails::of($payment);
        self::fail(sprintf(
            'Payment did not reach "%s" within %d s; it is "%s", Paynow status "%s".',
            $state,
            self::POLL_SECONDS,
            (string) $payment->getState(),
            (string) $details->getStatus((string) $details->getCurrentPaymentId()),
        ));
    }

    private function credentials(PaymentInterface $payment): PaynowCredentials
    {
        $method = $this->reloadPayment($payment)->getMethod();
        self::assertNotNull($method);

        return self::service(CredentialsResolverInterface::class, CredentialsResolverInterface::class)->resolve($method);
    }

    private function paynowClient(): PaynowClientInterface
    {
        return self::service(PaynowClientInterface::class, PaynowClientInterface::class);
    }

    private function applyTransition(PaymentInterface $payment, string $transition): void
    {
        $payment = $this->reloadPayment($payment);
        self::service(StateMachineInterface::class, 'sylius_abstraction.state_machine')
            ->apply($payment, PaymentTransitions::GRAPH, $transition);
        $this->em()->flush();
    }
}
