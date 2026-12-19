<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Integration;

use Doctrine\ORM\OptimisticLockException;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentTransitions;
use Symfony\Component\HttpFoundation\Response;
use function count;
use function json_encode;
use const JSON_THROW_ON_ERROR;

final class CancelFlowTest extends IntegrationTestCase
{
    public function test_cancelling_the_payment_in_sylius_expires_the_open_paynow_payment(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $statusReads = $this->paynow->requests('GET');

        $this->applyTransition($payment, PaymentTransitions::TRANSITION_CANCEL);

        $expires = $this->paynow->requests('PATCH');
        self::assertCount(1, $expires);
        self::assertSame('/v3/payments/' . $paymentId . '/expire', $expires[0]['path']);
        $newStatusReads = $this->paynow->requests('GET');
        self::assertCount(count($statusReads) + 1, $newStatusReads);
        self::assertSame('/v3/payments/' . $paymentId . '/status', $newStatusReads[count($statusReads)]['path']);
        self::assertSame(PaymentStatus::STATUS_EXPIRED, $this->paynow->payment($paymentId)['status']);
        self::assertSame('cancelled', $this->reloadPayment($payment)->getState());
        self::assertSame(PaymentStatus::STATUS_EXPIRED, $this->details($payment)->getStatus($paymentId));

        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_CANCEL);
        self::assertCount(1, $requests);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $requests[0]->getState());
        self::assertSame(['expired_payment_ids' => [$paymentId]], $requests[0]->getResponseData());

        // The late EXPIRED notification changes nothing.
        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId, PaymentStatus::STATUS_EXPIRED)->getStatusCode());
        self::assertSame('cancelled', $this->reloadPayment($payment)->getState());
        self::assertSame([], $this->details($payment)->warnings());
        self::assertCount(1, $this->paynow->requests('PATCH'));
    }

    public function test_cancel_request_for_a_payment_that_was_not_cancelled_in_sylius_keeps_the_paynow_payment_open(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();

        $this->dispatchPaymentRequest($payment, PaymentRequestInterface::ACTION_CANCEL);

        self::assertSame([], $this->paynow->requests('PATCH'));
        self::assertSame(PaymentStatus::STATUS_NEW, $this->paynow->payment($paymentId)['status']);
        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_CANCEL);
        self::assertCount(1, $requests);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $requests[0]->getState());
        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    public function test_payment_confirmed_before_the_cancel_reached_paynow_is_flagged(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        // Paid in Paynow, notification not delivered yet.
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);

        $this->applyTransition($payment, PaymentTransitions::TRANSITION_CANCEL);

        self::assertCount(1, $this->paynow->requests('PATCH'));
        self::assertSame(PaymentStatus::STATUS_NEW, $this->details($payment)->getStatus($paymentId));
        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_CANCEL);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $requests[0]->getState());
        self::assertIsString(self::at($requests[0]->getResponseData(), 'error'));
        self::assertStringContainsString('HTTP 400', self::at($requests[0]->getResponseData(), 'error'));

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId)->getStatusCode());
        $payment = $this->reloadPayment($payment);
        self::assertSame('cancelled', $payment->getState());
        self::assertSame(PaymentDetails::WARNING_LATE_PAYMENT, PaymentDetails::of($payment)->warnings()[0]['type'] ?? null);
    }

    public function test_cancel_in_sylius_racing_a_confirmed_notification_does_not_overwrite_the_payment(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $stale = $this->reloadPayment($payment);
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
        $this->storeInAnotherProcess($stale, PaymentInterface::STATE_COMPLETED, $paymentId);

        try {
            $this->applyStaleTransition($stale, PaymentTransitions::TRANSITION_CANCEL);
            self::fail('The stale cancel transition was saved.');
        } catch (OptimisticLockException) {
        }

        self::assertSame(PaymentInterface::STATE_COMPLETED, $this->storedState($stale));
        self::assertSame([], $this->paynow->requests('PATCH'));
        self::assertSame([], $this->paymentRequests(PaymentRequestInterface::ACTION_CANCEL));
    }

    /**
     * Writes the payment the way a concurrent CONFIRMED notification would, behind the back of the entity manager.
     */
    private function storeInAnotherProcess(PaymentInterface $stale, string $state, string $confirmedPaymentId): void
    {
        $stored = new Payment();
        $stored->setDetails($stale->getDetails());
        $details = PaymentDetails::of($stored);
        $details->recordStatus($confirmedPaymentId, PaymentStatus::STATUS_CONFIRMED);
        $details->setCompletedPaymentId($confirmedPaymentId);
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

    private function applyTransition(PaymentInterface $payment, string $transition): void
    {
        $payment = $this->reloadPayment($payment);
        $stateMachine = self::service(StateMachineInterface::class, 'sylius_abstraction.state_machine');

        $stateMachine->apply($payment, PaymentTransitions::GRAPH, $transition);
        $this->em()->flush();
    }
}
