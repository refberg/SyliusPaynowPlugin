<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Order;

use InvalidArgumentException;
use Sylius\Bundle\CoreBundle\OrderPay\Provider\UrlProviderInterface;
use Sylius\Component\Core\Model\AddressInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use function array_filter;
use function filter_var;
use function in_array;
use function is_array;
use function is_string;
use function mb_substr;
use function parse_url;
use function sprintf;
use function strlen;
use function trim;
use const FILTER_VALIDATE_EMAIL;
use const FILTER_VALIDATE_URL;
use const PHP_URL_SCHEME;

/**
 * Builds the body of POST /v3/payments from a Sylius payment.
 *
 * Amount and currency always come from the Sylius payment, never from the client.
 */
final readonly class PaymentRequestBodyFactory implements PaymentRequestBodyFactoryInterface
{
    public const PAYLOAD_CONTINUE_URL = 'continue_url';

    public const CURRENCIES = ['PLN', 'EUR', 'USD', 'GBP'];

    public const MIN_AMOUNT = 100;

    public const MAX_AMOUNT = 100000000;

    /** Maximum lengths of the POST /v3/payments fields. */
    private const MAX_LENGTHS = [
        'externalId' => 100,
        'description' => 255,
        'continueUrl' => 1000,
        'email' => 50,
        'firstName' => 50,
        'lastName' => 50,
    ];

    public function __construct(
        private ?UrlProviderInterface $afterPayUrlProvider,
    ) {
    }

    public function create(PaymentRequestInterface $paymentRequest, PaymentInterface $payment, string $externalId): array
    {
        $order = $payment->getOrder();
        $amount = $payment->getAmount();
        $currency = $payment->getCurrencyCode();

        if (!$order instanceof OrderInterface) {
            throw new InvalidArgumentException('Payment has no order.');
        }
        if (null === $amount || $amount < self::MIN_AMOUNT || $amount > self::MAX_AMOUNT) {
            throw new InvalidArgumentException(sprintf('Paynow accepts amounts from %d to %d.', self::MIN_AMOUNT, self::MAX_AMOUNT));
        }
        if (!in_array($currency, self::CURRENCIES, true)) {
            throw new InvalidArgumentException('Paynow accepts only PLN, EUR, USD and GBP.');
        }
        if ('' === $externalId || strlen($externalId) > self::MAX_LENGTHS['externalId']) {
            throw new InvalidArgumentException('Paynow "externalId" must have 1 to 100 characters.');
        }

        $email = (string) $order->getCustomer()?->getEmail();
        if (false === filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > self::MAX_LENGTHS['email']) {
            throw new InvalidArgumentException('Paynow requires a valid customer email address (at most 50 characters).');
        }

        $buyer = ['email' => $email];
        $address = $order->getBillingAddress();
        if ($address instanceof AddressInterface) {
            $buyer += array_filter([
                'firstName' => self::limit('firstName', trim((string) $address->getFirstName())),
                'lastName' => self::limit('lastName', trim((string) $address->getLastName())),
            ], static fn (string $value): bool => '' !== $value);
        }

        return [
            'amount' => $amount,
            'currency' => $currency,
            'externalId' => $externalId,
            'description' => self::limit('description', sprintf('Order %s', (string) $order->getNumber())),
            'continueUrl' => $this->continueUrl($paymentRequest),
            'buyer' => $buyer,
        ];
    }

    private function continueUrl(PaymentRequestInterface $paymentRequest): string
    {
        $payload = $paymentRequest->getPayload();
        $requested = is_array($payload) ? ($payload[self::PAYLOAD_CONTINUE_URL] ?? null) : null;

        if (null !== $requested) {
            if (!is_string($requested) || !self::isAbsoluteHttpUrl($requested)) {
                throw new InvalidArgumentException(sprintf('Payload "%s" must be an absolute http(s) URL.', self::PAYLOAD_CONTINUE_URL));
            }

            return self::checkLength('continueUrl', $requested);
        }

        if (!$this->afterPayUrlProvider instanceof UrlProviderInterface) {
            throw new InvalidArgumentException(sprintf('Payload "%s" is required when the shop is not installed.', self::PAYLOAD_CONTINUE_URL));
        }

        return self::checkLength('continueUrl', $this->afterPayUrlProvider->getUrl($paymentRequest, UrlGeneratorInterface::ABSOLUTE_URL));
    }

    /**
     * @param key-of<self::MAX_LENGTHS> $field
     */
    private static function limit(string $field, string $value): string
    {
        return mb_substr($value, 0, self::MAX_LENGTHS[$field]);
    }

    /**
     * URLs cannot be shortened, so a URL that is too long fails the request.
     *
     * @param key-of<self::MAX_LENGTHS> $field
     */
    private static function checkLength(string $field, string $url): string
    {
        if (strlen($url) > self::MAX_LENGTHS[$field]) {
            throw new InvalidArgumentException(sprintf('Paynow "%s" must be at most %d characters long.', $field, self::MAX_LENGTHS[$field]));
        }

        return $url;
    }

    private static function isAbsoluteHttpUrl(string $url): bool
    {
        if (false === filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        return in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true);
    }
}
