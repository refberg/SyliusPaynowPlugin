<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Integration;

use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentTransitions;
use Symfony\Component\HttpFoundation\Response;
use function array_filter;
use function array_map;
use function array_values;
use function str_ends_with;

final class RefundFlowTest extends IntegrationTestCase
{
    public function test_admin_refund_requests_a_single_full_refund_at_paynow(): void
    {
        [$payment, $paymentId] = $this->paidPayment();

        $this->refundInAdmin($payment);

        $refundCalls = $this->refundCalls();
        self::assertCount(1, $refundCalls);
        self::assertSame('/v3/payments/' . $paymentId . '/refunds', $refundCalls[0]['path']);
        self::assertSame('{"amount":1500,"reason":"RMA"}', $refundCalls[0]['body']);

        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_REFUND);
        self::assertCount(1, $requests);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $requests[0]->getState());
        self::assertSame((string) $requests[0]->getId(), $refundCalls[0]['headers']['idempotency-key']);
        // MySQL JSON columns do not keep the key order.
        self::assertEquals(['payment_id' => $paymentId, 'refund_id' => 'FAKE-REF-000001', 'refund_status' => 'PENDING'], $requests[0]->getResponseData());

        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
        self::assertSame(
            ['FAKE-REF-000001' => ['request_id' => (string) $requests[0]->getId(), 'amount' => 1500, 'status' => 'PENDING']],
            $this->details($payment)->refunds(),
        );
    }

    public function test_refund_request_for_a_payment_that_was_not_refunded_in_sylius_never_reaches_paynow(): void
    {
        [$payment] = $this->paidPayment();

        $this->dispatchPaymentRequest($payment, PaymentRequestInterface::ACTION_REFUND);

        self::assertSame([], $this->refundCalls());
        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_REFUND);
        self::assertCount(1, $requests);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $requests[0]->getState());
        self::assertSame(['error' => 'Payment in state "completed" cannot be refunded.'], $requests[0]->getResponseData());
        self::assertSame('completed', $this->reloadPayment($payment)->getState());
    }

    public function test_refund_rejected_by_paynow_fails_the_request_and_keeps_the_payment_refunded(): void
    {
        [$payment] = $this->paidPayment();
        $this->paynow->failNextRequest(400, 'INSUFFICIENT_BALANCE_FUNDS', '#/refunds$#');

        $this->refundInAdmin($payment);

        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_REFUND);
        self::assertCount(1, $requests);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $requests[0]->getState());
        self::assertIsString(self::at($requests[0]->getResponseData(), 'error'));
        self::assertStringContainsString('INSUFFICIENT_BALANCE_FUNDS', self::at($requests[0]->getResponseData(), 'error'));
        self::assertSame([], $this->paynow->refunds());
        self::assertSame([], $this->details($payment)->refunds());
        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
    }

    public function test_second_refund_request_while_a_refund_is_active_does_not_refund_again(): void
    {
        [$payment, $paymentId] = $this->paidPayment();
        $this->refundInAdmin($payment);

        $this->dispatchPaymentRequest($payment, PaymentRequestInterface::ACTION_REFUND);

        self::assertCount(1, $this->refundCalls());
        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_REFUND);
        self::assertCount(2, $requests);
        self::assertSame(
            [PaymentRequestInterface::STATE_COMPLETED, PaymentRequestInterface::STATE_COMPLETED],
            array_map(static fn (PaymentRequestInterface $request): string => $request->getState(), $requests),
        );
        $second = array_values(array_filter($requests, static fn (PaymentRequestInterface $request): bool => isset($request->getResponseData()['already_requested'])));
        self::assertCount(1, $second);
        self::assertEquals(['payment_id' => $paymentId, 'already_requested' => true], $second[0]->getResponseData());
    }

    /**
     * @return array{PaymentInterface, string}
     */
    private function paidPayment(): array
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId)->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());

        return [$payment, $paymentId];
    }

    /**
     * Same transition the admin "Refund" button applies.
     */
    private function refundInAdmin(PaymentInterface $payment): void
    {
        $payment = $this->reloadPayment($payment);
        $stateMachine = self::service(StateMachineInterface::class, 'sylius_abstraction.state_machine');

        $stateMachine->apply($payment, PaymentTransitions::GRAPH, PaymentTransitions::TRANSITION_REFUND);
        $this->em()->flush();
    }

    /**
     * @return list<array{method: string, path: string, body: string, headers: array<string, string>}>
     */
    private function refundCalls(): array
    {
        return array_values(array_filter(
            $this->paynow->requests('POST'),
            static fn (array $request): bool => str_ends_with($request['path'], '/refunds'),
        ));
    }
}
