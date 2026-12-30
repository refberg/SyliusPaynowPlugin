<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Provider;

use Refberg\SyliusPaynowPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPaynowPlugin\Config\InvalidConfigurationException;
use Refberg\SyliusPaynowPlugin\Notification\Notification;
use Refberg\SyliusPaynowPlugin\Notification\NotificationParserInterface;
use Refberg\SyliusPaynowPlugin\Order\ExternalIdGeneratorInterface;
use Sylius\Bundle\PaymentBundle\Provider\NotifyPaymentProviderInterface;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use function is_string;

/**
 * Finds the payment a Paynow notification belongs to.
 *
 * Runs before Sylius stores anything, so notifications with a missing or wrong "Signature"
 * are rejected with HTTP 400 and never create a payment request. The payment is found by the
 * externalId; an unknown Paynow paymentId is left to the notify handler, which logs it.
 * A refund notification has no externalId in its body, so it is taken from the "externalId" query
 * parameter of the notificationUrl the plugin sent with the refund. That parameter is not signed:
 * the notify handler accepts only a refundId recorded on the payment it points to.
 */
final readonly class PaynowNotifyPaymentProvider implements NotifyPaymentProviderInterface
{
    /**
     * @param RepositoryInterface<PaymentInterface> $paymentRepository
     */
    public function __construct(
        private CredentialsResolverInterface $credentialsResolver,
        private NotificationParserInterface $notificationParser,
        private ExternalIdGeneratorInterface $externalIdGenerator,
        private RepositoryInterface $paymentRepository,
    ) {
    }

    public function supports(Request $request, PaymentMethodInterface $paymentMethod): bool
    {
        return $this->credentialsResolver->supports($paymentMethod);
    }

    public function getPayment(Request $request, PaymentMethodInterface $paymentMethod): PaymentInterface
    {
        try {
            $credentials = $this->credentialsResolver->resolve($paymentMethod);
        } catch (InvalidConfigurationException $exception) {
            throw new ServiceUnavailableHttpException(null, 'Paynow payment method is not configured.', $exception);
        }

        $notification = $this->notificationParser->parse($request->getContent(), $request->headers->get('Signature'), $credentials);
        if (null === $notification) {
            throw new BadRequestHttpException('Invalid Paynow notification signature or body.');
        }

        $externalId = $notification instanceof Notification ? $notification->externalId : $request->query->get('externalId');
        $paymentId = is_string($externalId) ? $this->externalIdGenerator->extractPaymentId($externalId) : null;
        $payment = null !== $paymentId ? $this->paymentRepository->find($paymentId) : null;
        if (!$payment instanceof PaymentInterface) {
            throw new NotFoundHttpException('No payment matches this Paynow notification.');
        }

        return $payment;
    }
}
