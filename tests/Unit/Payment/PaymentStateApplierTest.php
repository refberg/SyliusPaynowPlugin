<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\Payment;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\Payment\PaymentStateApplier;
use Refberg\SyliusPaynowPlugin\Payment\PaymentStateApplierInterface;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\PaymentTransitions;
use Tests\Refberg\SyliusPaynowPlugin\Support\MemoryLogger;
use Tests\Refberg\SyliusPaynowPlugin\Support\PaymentStateMachine;

final class PaymentStateApplierTest extends TestCase
{
    private PaymentStateMachine $stateMachine;

    private MemoryLogger $logger;

    protected function setUp(): void
    {
        $this->stateMachine = new PaymentStateMachine();
        $this->logger = new MemoryLogger();
    }

    public function test_confirmed_payment_completes_the_payment_once(): void
    {
        $payment = self::payment();
        $applier = $this->applier();

        self::assertSame(PaymentStateApplierInterface::RESULT_COMPLETED, $applier->apply($payment, new PaymentStatus('P-1', PaymentStatus::STATUS_CONFIRMED)));
        self::assertSame(PaymentStateApplierInterface::RESULT_UNCHANGED, $applier->apply($payment, new PaymentStatus('P-1', PaymentStatus::STATUS_CONFIRMED)));

        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame([PaymentTransitions::TRANSITION_COMPLETE], $this->stateMachine->appliedTransitions(PaymentTransitions::GRAPH));
        $details = PaymentDetails::of($payment);
        self::assertSame('P-1', $details->getCompletedPaymentId());
        self::assertSame(PaymentStatus::STATUS_CONFIRMED, $details->getStatus('P-1'));
        self::assertSame([], $details->warnings());
        self::assertSame([['level' => 'info', 'message' => 'Paynow payment completed.', 'context' => ['payment_id' => null, 'paynow_payment_id' => 'P-1']]], $this->logger->records);
    }

    #[TestWith([PaymentStatus::STATUS_NEW])]
    #[TestWith([PaymentStatus::STATUS_PENDING])]
    #[TestWith([PaymentStatus::STATUS_WAITING_FOR_CONFIRMATION])]
    #[TestWith([PaymentStatus::STATUS_REJECTED])]
    #[TestWith([PaymentStatus::STATUS_ERROR])]
    #[TestWith([PaymentStatus::STATUS_EXPIRED])]
    #[TestWith([PaymentStatus::STATUS_ABANDONED])]
    #[TestWith([PaymentStatus::STATUS_CANCELLED])]
    #[TestWith(['NEW_STATUS'])]
    public function test_status_other_than_confirmed_never_changes_the_payment(string $status): void
    {
        $payment = self::payment();

        self::assertSame(PaymentStateApplierInterface::RESULT_UNCHANGED, $this->applier()->apply($payment, new PaymentStatus('P-1', $status)));

        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
        self::assertSame([], $this->stateMachine->applied);
        self::assertSame($status, PaymentDetails::of($payment)->getStatus('P-1'));
        self::assertSame([], $this->logger->records);
    }

    public function test_second_confirmed_payment_is_a_duplicate_warning(): void
    {
        $payment = self::payment('P-2');
        $applier = $this->applier();
        $applier->apply($payment, new PaymentStatus('P-1', PaymentStatus::STATUS_CONFIRMED));

        self::assertSame(PaymentStateApplierInterface::RESULT_WARNING, $applier->apply($payment, new PaymentStatus('P-2', PaymentStatus::STATUS_CONFIRMED)));
        self::assertSame(PaymentStateApplierInterface::RESULT_WARNING, $applier->apply($payment, new PaymentStatus('P-2', PaymentStatus::STATUS_CONFIRMED)));

        self::assertSame([PaymentTransitions::TRANSITION_COMPLETE], $this->stateMachine->appliedTransitions(PaymentTransitions::GRAPH));
        $details = PaymentDetails::of($payment);
        self::assertSame('P-1', $details->getCompletedPaymentId());
        self::assertSame(PaymentStatus::STATUS_CONFIRMED, $details->getStatus('P-2'));
        self::assertSame([['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'payment_id' => 'P-2']], $details->warnings());
        self::assertSame([
            'level' => 'critical',
            'message' => 'Paynow payment was confirmed, but the Sylius payment cannot be completed. Manual refund may be needed.',
            'context' => ['payment_id' => null, 'payment_state' => PaymentInterface::STATE_COMPLETED, 'paynow_payment_id' => 'P-2', 'reason' => PaymentDetails::WARNING_DUPLICATE_PAYMENT],
        ], $this->logger->records[1]);
    }

    public function test_payment_completed_by_another_paynow_payment_is_never_completed_again(): void
    {
        $payment = self::payment('P-2');
        $details = PaymentDetails::of($payment);
        $details->setCompletedPaymentId('P-1');
        $details->save();

        self::assertSame(PaymentStateApplierInterface::RESULT_WARNING, $this->applier()->apply($payment, new PaymentStatus('P-2', PaymentStatus::STATUS_CONFIRMED)));

        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
        self::assertSame([], $this->stateMachine->applied);
        self::assertSame('P-1', PaymentDetails::of($payment)->getCompletedPaymentId());
    }

    #[TestWith([PaymentInterface::STATE_CANCELLED])]
    #[TestWith([PaymentInterface::STATE_FAILED])]
    public function test_payment_that_cannot_be_completed_gets_a_late_payment_warning(string $state): void
    {
        $payment = self::payment();
        $payment->setState($state);

        self::assertSame(PaymentStateApplierInterface::RESULT_WARNING, $this->applier()->apply($payment, new PaymentStatus('P-1', PaymentStatus::STATUS_CONFIRMED)));

        self::assertSame($state, $payment->getState());
        $details = PaymentDetails::of($payment);
        self::assertNull($details->getCompletedPaymentId());
        self::assertSame([['type' => PaymentDetails::WARNING_LATE_PAYMENT, 'payment_id' => 'P-1']], $details->warnings());
        self::assertSame('critical', $this->logger->records[0]['level'] ?? null);
        self::assertSame($state, $this->logger->records[0]['context']['payment_state'] ?? null);
    }

    public function test_pending_after_confirmed_changes_neither_the_state_nor_the_status(): void
    {
        $payment = self::payment();
        $applier = $this->applier();
        $applier->apply($payment, new PaymentStatus('P-1', PaymentStatus::STATUS_CONFIRMED));

        self::assertSame(PaymentStateApplierInterface::RESULT_UNCHANGED, $applier->apply($payment, new PaymentStatus('P-1', PaymentStatus::STATUS_PENDING)));

        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame(PaymentStatus::STATUS_CONFIRMED, PaymentDetails::of($payment)->getStatus('P-1'));
    }

    private function applier(): PaymentStateApplier
    {
        return new PaymentStateApplier($this->stateMachine, $this->logger);
    }

    private static function payment(string ...$morePaymentIds): Payment
    {
        $payment = new Payment();
        $payment->setAmount(1500);
        $payment->setCurrencyCode('PLN');
        $payment->setState(PaymentInterface::STATE_NEW);
        $details = PaymentDetails::of($payment);
        foreach (['P-1', ...$morePaymentIds] as $paymentId) {
            $details->addPayment($paymentId, 'order-1-' . $paymentId, 1500, 'PLN', PaymentStatus::STATUS_NEW);
        }
        $details->save();

        return $payment;
    }
}
