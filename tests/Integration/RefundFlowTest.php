<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Integration;

use Doctrine\ORM\OptimisticLockException;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\Model\RefundStatus;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentTransitions;
use Symfony\Component\HttpFoundation\Response;
use Tests\Refberg\SyliusPaynowPlugin\Support\FakePaynow;
use function array_filter;
use function array_key_first;
use function array_map;
use function array_values;
use function count;
use function json_encode;
use function str_ends_with;
use const JSON_THROW_ON_ERROR;

final class RefundFlowTest extends IntegrationTestCase
{
    public function test_admin_refund_requests_a_single_full_refund_at_paynow(): void
    {
        [$payment, $paymentId] = $this->paidPayment();

        $this->refundInAdmin($payment);

        $refundCalls = $this->refundCalls();
        self::assertCount(1, $refundCalls);
        self::assertSame('/v3/payments/' . $paymentId . '/refunds', $refundCalls[0]['path']);
        self::assertSame(
            '{"amount":1500,"reason":"RMA","notificationUrl":"http://localhost/payment-methods/PAYNOW?externalId=' . $this->externalId($paymentId) . '"}',
            $refundCalls[0]['body'],
        );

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

    public function test_refund_notification_records_the_final_status_read_from_the_api(): void
    {
        [$payment] = $this->paidPayment();
        $this->refundInAdmin($payment);
        $refundId = $this->refundId();
        $this->paynow->setRefundStatus($refundId, RefundStatus::STATUS_SUCCESSFUL);
        $body = FakePaynow::refundNotificationBody($refundId, RefundStatus::STATUS_SUCCESSFUL);

        self::assertSame(Response::HTTP_OK, $this->notifyRefund($body, self::signNotification($body))->getStatusCode());
        // Duplicate delivery.
        self::assertSame(Response::HTTP_OK, $this->notifyRefund($body, self::signNotification($body))->getStatusCode());

        self::assertSame(RefundStatus::STATUS_SUCCESSFUL, $this->details($payment)->getRefundStatus($refundId));
        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
        $notifies = $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY);
        self::assertCount(3, $notifies);
        $refundNotifies = array_values(array_filter($notifies, static fn (PaymentRequestInterface $request): bool => 'refund' === ($request->getResponseData()['type'] ?? null)));
        self::assertCount(2, $refundNotifies);
        foreach ($refundNotifies as $notify) {
            self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notify->getState());
            self::assertEquals(['type' => 'refund', 'refund_id' => $refundId, 'refund_status' => 'SUCCESSFUL'], $notify->getResponseData());
        }
    }

    public function test_final_refund_notification_ahead_of_the_paynow_api_is_retried_until_the_api_shows_it(): void
    {
        [$payment] = $this->paidPayment();
        $this->refundInAdmin($payment);
        $refundId = $this->refundId();
        $body = FakePaynow::refundNotificationBody($refundId, RefundStatus::STATUS_SUCCESSFUL);

        self::assertGreaterThanOrEqual(500, $this->notifyRefund($body, self::signNotification($body))->getStatusCode());
        self::assertSame(RefundStatus::STATUS_PENDING, $this->details($payment)->getRefundStatus($refundId));

        $this->paynow->setRefundStatus($refundId, RefundStatus::STATUS_SUCCESSFUL);
        self::assertSame(Response::HTTP_OK, $this->notifyRefund($body, self::signNotification($body))->getStatusCode());
        self::assertSame(RefundStatus::STATUS_SUCCESSFUL, $this->details($payment)->getRefundStatus($refundId));
    }

    public function test_cancelled_refund_is_recorded_and_the_payment_stays_refunded(): void
    {
        [$payment] = $this->paidPayment();
        $this->refundInAdmin($payment);
        $refundId = $this->refundId();
        $this->paynow->setRefundStatus($refundId, RefundStatus::STATUS_CANCELLED);
        $body = FakePaynow::refundNotificationBody($refundId, RefundStatus::STATUS_CANCELLED);

        self::assertSame(Response::HTTP_OK, $this->notifyRefund($body, self::signNotification($body))->getStatusCode());

        self::assertSame(RefundStatus::STATUS_CANCELLED, $this->details($payment)->getRefundStatus($refundId));
        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
    }

    public function test_refund_notification_with_a_wrong_signature_is_rejected_before_it_is_stored(): void
    {
        [$payment] = $this->paidPayment();
        $this->refundInAdmin($payment);
        $refundId = $this->refundId();
        $this->paynow->setRefundStatus($refundId, RefundStatus::STATUS_SUCCESSFUL);
        $body = FakePaynow::refundNotificationBody($refundId, RefundStatus::STATUS_SUCCESSFUL);
        $notifies = $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notifyRefund($body, self::signNotification('other'))->getStatusCode());

        self::assertCount(count($notifies), $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY));
        self::assertSame(RefundStatus::STATUS_PENDING, $this->details($payment)->getRefundStatus($refundId));
    }

    public function test_refund_notification_without_the_external_id_parameter_matches_no_payment(): void
    {
        [$payment] = $this->paidPayment();
        $this->refundInAdmin($payment);
        $refundId = $this->refundId();
        $body = FakePaynow::refundNotificationBody($refundId, RefundStatus::STATUS_SUCCESSFUL);

        self::assertSame(Response::HTTP_NOT_FOUND, $this->notify($body, self::signNotification($body))->getStatusCode());

        self::assertSame(RefundStatus::STATUS_PENDING, $this->details($payment)->getRefundStatus($refundId));
    }

    public function test_refund_notification_of_a_refund_not_recorded_yet_is_retried_without_changing_the_refund(): void
    {
        [$payment] = $this->paidPayment();
        $this->refundInAdmin($payment);
        $refundId = $this->refundId();
        $body = FakePaynow::refundNotificationBody('OTHER-REFUND', RefundStatus::STATUS_SUCCESSFUL);
        $statusReads = count($this->paynow->requests('GET'));

        self::assertGreaterThanOrEqual(500, $this->notifyRefund($body, self::signNotification($body))->getStatusCode());

        self::assertSame(RefundStatus::STATUS_PENDING, $this->details($payment)->getRefundStatus($refundId));
        self::assertFalse($this->details($payment)->hasRefund('OTHER-REFUND'));
        self::assertCount($statusReads, $this->paynow->requests('GET'));
        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
        self::assertSame([], array_filter(
            $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY),
            static fn (PaymentRequestInterface $request): bool => PaymentRequestInterface::STATE_FAILED === $request->getState(),
        ));
    }

    public function test_refund_in_sylius_racing_another_refund_of_the_payment_does_not_overwrite_the_payment(): void
    {
        [$payment] = $this->paidPayment();
        $stale = $this->reloadPayment($payment);
        // Only the narrow window: the other refund is stored after the listener looked for an existing refund request.
        $this->storeInAnotherProcess($stale, PaymentInterface::STATE_REFUNDED, 'FAKE-REF-000001', (int) $stale->getAmount());

        try {
            $this->applyStaleTransition($stale, PaymentTransitions::TRANSITION_REFUND);
            self::fail('The stale refund transition was saved.');
        } catch (OptimisticLockException) {
        }

        self::assertSame(PaymentInterface::STATE_REFUNDED, $this->storedState($stale));
        self::assertSame([], $this->refundCalls());
        // The refund request and the Paynow refund of the other process are not recreated here: none may come from the stale transition.
        self::assertSame([], $this->paymentRequests(PaymentRequestInterface::ACTION_REFUND));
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
     * Writes the payment the way a concurrent refund from Sylius would, behind the back of the entity manager.
     */
    private function storeInAnotherProcess(PaymentInterface $stale, string $state, string $refundId, int $amount): void
    {
        $stored = new Payment();
        $stored->setDetails($stale->getDetails());
        $details = PaymentDetails::of($stored);
        $details->addRefund($refundId, '0193a4c2-7d1e-7000-8000-000000000001', $amount, RefundStatus::STATUS_PENDING);
        $details->save();

        $this->em()->getConnection()->update(
            $this->em()->getClassMetadata($stale::class)->getTableName(),
            ['state' => $state, 'details' => json_encode($stored->getDetails(), JSON_THROW_ON_ERROR)],
            ['id' => $stale->getId()],
        );
    }

    private function applyStaleTransition(PaymentInterface $stale, string $transition): void
    {
        $stateMachine = self::service(StateMachineInterface::class, 'sylius_abstraction.state_machine');

        $stateMachine->apply($stale, PaymentTransitions::GRAPH, $transition);
        $this->em()->flush();
    }

    // DBAL, because the entity manager is closed after the failed transaction.
    private function storedState(PaymentInterface $payment): mixed
    {
        return $this->em()->getConnection()->fetchOne(
            'SELECT state FROM ' . $this->em()->getClassMetadata($payment::class)->getTableName() . ' WHERE id = ?',
            [$payment->getId()],
        );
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

    private function refundId(): string
    {
        $refundId = array_key_first($this->paynow->refunds());
        self::assertIsString($refundId);

        return $refundId;
    }

    /**
     * Sends a refund notification to the notificationUrl the plugin gave Paynow with the refund.
     */
    private function notifyRefund(string $body, string $signature): Response
    {
        $notificationUrl = $this->paynow->refunds()[$this->refundId()]['request']['notificationUrl'] ?? null;
        self::assertIsString($notificationUrl);
        $this->client->request('POST', $notificationUrl, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_SIGNATURE' => $signature], content: $body);

        return $this->client->getResponse();
    }
}
