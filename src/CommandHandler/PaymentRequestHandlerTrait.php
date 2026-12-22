<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\CommandHandler;

use LogicException;
use Psr\Log\LoggerInterface;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use function in_array;
use function is_string;

/**
 * @internal
 *
 * @property StateMachineInterface $stateMachine
 * @property LoggerInterface $logger
 */
trait PaymentRequestHandlerTrait
{
    /**
     * @param array<string, mixed> $responseData
     */
    private function completeRequest(PaymentRequestInterface $paymentRequest, array $responseData): void
    {
        $paymentRequest->setResponseData($responseData);
        $this->transitionRequest($paymentRequest, PaymentRequestTransitions::TRANSITION_COMPLETE);
    }

    private function failRequest(PaymentRequestInterface $paymentRequest, string $reason): void
    {
        $paymentRequest->setResponseData(['error' => $reason]);
        $this->transitionRequest($paymentRequest, PaymentRequestTransitions::TRANSITION_FAIL);
    }

    private function transitionRequest(PaymentRequestInterface $paymentRequest, string $transition): void
    {
        if ($this->stateMachine->can($paymentRequest, PaymentRequestTransitions::GRAPH, $transition)) {
            $this->stateMachine->apply($paymentRequest, PaymentRequestTransitions::GRAPH, $transition);
        }
    }

    /**
     * Sylius reuses a capture request that is not final, so a closed Paynow payment would send the customer back to its paywall.
     *
     * @param PaymentRequestRepositoryInterface<PaymentRequestInterface>|null $paymentRequestRepository
     * @param string|null $paymentId null checks the capture requests of every Paynow payment
     */
    private function closeCaptureRequests(?PaymentRequestRepositoryInterface $paymentRequestRepository, PaymentInterface $payment, ?string $paymentId = null): void
    {
        if (!$paymentRequestRepository instanceof PaymentRequestRepositoryInterface) {
            return;
        }

        $details = PaymentDetails::of($payment);
        foreach ($paymentRequestRepository->findByPaymentIdAndStates($payment->getId(), [PaymentRequestInterface::STATE_PROCESSING]) as $captureRequest) {
            $capturePaymentId = $captureRequest->getResponseData()['payment_id'] ?? null;
            if (
                !is_string($capturePaymentId) ||
                (null !== $paymentId && $paymentId !== $capturePaymentId) ||
                !in_array($captureRequest->getAction(), [PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::ACTION_AUTHORIZE], true)
            ) {
                continue;
            }

            $status = $details->getStatus($capturePaymentId);
            if (PaymentStatus::STATUS_CONFIRMED === $status) {
                $this->transitionRequest($captureRequest, PaymentRequestTransitions::TRANSITION_COMPLETE);
            } elseif (PaymentStatus::isFailed($status)) {
                $this->transitionRequest($captureRequest, PaymentRequestTransitions::TRANSITION_FAIL);
            }
        }
    }

    /**
     * The method that created the Paynow payment; payments saved without its code fall back to the given method.
     *
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     */
    private function methodOfPaynowPayment(?PaymentMethodRepositoryInterface $paymentMethodRepository, PaymentDetails $details, string $paymentId, PaymentMethodInterface $fallback): PaymentMethodInterface
    {
        $code = $details->getMethodCode($paymentId);
        if (null === $code || $code === $fallback->getCode() || !$paymentMethodRepository instanceof PaymentMethodRepositoryInterface) {
            return $fallback;
        }

        $method = $paymentMethodRepository->findOneBy(['code' => $code]);

        return $method instanceof PaymentMethodInterface ? $method : $fallback;
    }

    /**
     * Refunds from Sylius use the payment's method, so it must be the Paynow method that was paid.
     *
     * @param PaymentRequestRepositoryInterface<PaymentRequestInterface>|null $paymentRequestRepository
     * @param PaymentRequestInterface $paymentRequest the handled request, already completed or failed
     */
    private function restorePaidMethod(?PaymentRequestRepositoryInterface $paymentRequestRepository, PaymentRequestInterface $paymentRequest, PaymentInterface $payment, PaymentMethodInterface $method, string $paymentId): void
    {
        if ($payment->getMethod() === $method) {
            return;
        }

        // On a method change Sylius cancels the requests of other methods that are open in the database, so the finished ones are saved first.
        $paymentRequestRepository?->add($paymentRequest);

        $previousMethod = $payment->getMethod();
        $payment->setMethod($method);

        // The applier saved its own details; a fresh read keeps completed_payment_id.
        $completedDetails = PaymentDetails::of($payment);
        $completedDetails->addWarning(PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, $paymentId);
        $completedDetails->save();
        $this->logger->warning('Paynow paid the payment after the customer switched to another payment method; the Paynow method was restored.', [
            'payment_id' => $payment->getId(),
            'paynow_payment_id' => $paymentId,
            'switched_to_method' => $previousMethod?->getCode(),
        ]);
    }

    private static function corePayment(PaymentRequestInterface $paymentRequest): PaymentInterface
    {
        $payment = $paymentRequest->getPayment();
        if (!$payment instanceof PaymentInterface) {
            throw new LogicException('Paynow payment requests require a Sylius Core payment.');
        }

        return $payment;
    }
}
