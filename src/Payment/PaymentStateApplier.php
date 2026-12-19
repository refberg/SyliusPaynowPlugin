<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Payment;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\PaymentTransitions;

/**
 * The only place where the plugin changes the state of a Sylius payment.
 *
 * Rules are monotonic, so duplicated or out-of-order notifications cannot change the outcome:
 *  - CONFIRMED completes the payment once; a CONFIRMED second Paynow payment, or a payment that can no longer
 *    be completed (cancelled, failed), is recorded as a warning and never pays the order twice,
 *  - every other status only updates the recorded Paynow status.
 *
 * A Sylius payment is never failed here: after REJECTED or ERROR the customer pays again from the shop (the plugin
 * expires the rejected payment in Paynow), and a failed Sylius payment could not be completed any more.
 */
final readonly class PaymentStateApplier implements PaymentStateApplierInterface
{
    public function __construct(
        private StateMachineInterface $stateMachine,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function apply(PaymentInterface $payment, PaymentStatus $status): string
    {
        $details = PaymentDetails::of($payment);
        $details->recordStatus($status->paymentId, $status->status);

        $result = PaymentStatus::STATUS_CONFIRMED === $status->status
            ? $this->onConfirmed($payment, $details, $status->paymentId)
            : self::RESULT_UNCHANGED;

        $details->save();

        return $result;
    }

    private function onConfirmed(PaymentInterface $payment, PaymentDetails $details, string $paymentId): string
    {
        $completedPaymentId = $details->getCompletedPaymentId();
        if ($completedPaymentId === $paymentId) {
            return self::RESULT_UNCHANGED;
        }

        if (null === $completedPaymentId && $this->stateMachine->can($payment, PaymentTransitions::GRAPH, PaymentTransitions::TRANSITION_COMPLETE)) {
            $this->stateMachine->apply($payment, PaymentTransitions::GRAPH, PaymentTransitions::TRANSITION_COMPLETE);
            $details->setCompletedPaymentId($paymentId);

            $this->logger->info('Paynow payment completed.', ['payment_id' => $payment->getId(), 'paynow_payment_id' => $paymentId]);

            return self::RESULT_COMPLETED;
        }

        $warning = null !== $completedPaymentId ? PaymentDetails::WARNING_DUPLICATE_PAYMENT : PaymentDetails::WARNING_LATE_PAYMENT;
        $details->addWarning($warning, $paymentId);

        $this->logger->critical(
            'Paynow payment was confirmed, but the Sylius payment cannot be completed. Manual refund may be needed.',
            ['payment_id' => $payment->getId(), 'payment_state' => $payment->getState(), 'paynow_payment_id' => $paymentId, 'reason' => $warning],
        );

        return self::RESULT_WARNING;
    }
}
