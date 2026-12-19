<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Integration;

use DateTime;
use Doctrine\Common\DataFixtures\Purger\ORMPurger;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectRepository;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\Model\RefundStatus;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Announcer\PaymentRequestAnnouncerInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Currency\Model\CurrencyInterface;
use Sylius\Component\Locale\Model\LocaleInterface;
use Sylius\Component\Payment\Factory\PaymentRequestFactoryInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentTransitions;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use Sylius\Resource\Factory\FactoryInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Tests\Refberg\SyliusPaynowPlugin\Support\FakePaynow;
use function base64_encode;
use function hash_hmac;
use function is_array;
use function json_decode;
use function json_encode;
use function parse_url;
use function strtolower;
use const JSON_THROW_ON_ERROR;
use const PHP_URL_PATH;

abstract class IntegrationTestCase extends WebTestCase
{
    protected const METHOD_CODE = 'PAYNOW';

    protected const API_KEY = FakePaynow::API_KEY;

    protected const SIGNATURE_KEY = FakePaynow::SIGNATURE_KEY;

    protected KernelBrowser $client;

    protected FakePaynow $paynow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->paynow = self::service(FakePaynow::class, FakePaynow::class);

        $connection = $this->em()->getConnection();
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        (new ORMPurger($this->em()))->purge();
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
    }

    protected function em(): EntityManagerInterface
    {
        return self::service(EntityManagerInterface::class, 'doctrine.orm.entity_manager');
    }

    /**
     * Creates a placed order (checkout completed) with one Paynow payment of 15.00 PLN awaiting payment.
     */
    protected function createPlacedOrder(int $amount = 1500): PaymentInterface
    {
        $locale = $this->factory('locale')->createNew();
        self::assertInstanceOf(LocaleInterface::class, $locale);
        $locale->setCode('en_US');

        $currency = $this->factory('currency')->createNew();
        self::assertInstanceOf(CurrencyInterface::class, $currency);
        $currency->setCode('PLN');

        $channel = $this->factory('channel')->createNew();
        self::assertInstanceOf(ChannelInterface::class, $channel);
        $channel->setCode('WEB');
        $channel->setName('Web');
        $channel->setEnabled(true);
        $channel->setBaseCurrency($currency);
        $channel->addCurrency($currency);
        $channel->setDefaultLocale($locale);
        $channel->addLocale($locale);
        $channel->setTaxCalculationStrategy('order_items_based');

        $method = $this->createPaynowMethod(self::METHOD_CODE);
        $method->addChannel($channel);

        $customer = $this->factory('customer')->createNew();
        self::assertInstanceOf(CustomerInterface::class, $customer);
        $customer->setEmail('buyer@example.com');

        $order = $this->factory('order')->createNew();
        self::assertInstanceOf(OrderInterface::class, $order);
        $order->setChannel($channel);
        $order->setCurrencyCode('PLN');
        $order->setLocaleCode('en_US');
        $order->setCustomer($customer);
        $order->setNumber('000000001');
        $order->setTokenValue('order-token');
        $order->setCheckoutState('completed');
        $order->setState('new');
        $order->setPaymentState('awaiting_payment');
        $order->setCustomerIp('10.0.0.1');
        $order->setCheckoutCompletedAt(new DateTime());

        $payment = $this->factory('payment')->createNew();
        self::assertInstanceOf(PaymentInterface::class, $payment);
        $payment->setMethod($method);
        $payment->setAmount($amount);
        $payment->setCurrencyCode('PLN');
        $payment->setState('new');
        $order->addPayment($payment);

        $em = $this->em();
        foreach ([$locale, $currency, $channel, $customer, $order, $payment] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        return $payment;
    }

    /**
     * Creates a Paynow payment method, persisted but not flushed.
     */
    protected function createPaynowMethod(string $code, string $apiKey = self::API_KEY, string $signatureKey = self::SIGNATURE_KEY): PaymentMethodInterface
    {
        $gatewayConfig = $this->factory('gateway_config')->createNew();
        self::assertInstanceOf(GatewayConfigInterface::class, $gatewayConfig);
        $gatewayConfig->setFactoryName(PaynowGateway::FACTORY_NAME);
        $gatewayConfig->setGatewayName(strtolower($code));
        $gatewayConfig->setConfig([
            PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox',
            PaynowGateway::CONFIG_API_KEY => $apiKey,
            PaynowGateway::CONFIG_SIGNATURE_KEY => $signatureKey,
        ]);
        if ($gatewayConfig instanceof GatewayConfig) {
            $gatewayConfig->setUsePayum(false);
        }

        $method = $this->factory('payment_method')->createNew();
        self::assertInstanceOf(PaymentMethodInterface::class, $method);
        $method->setCode($code);
        $method->setCurrentLocale('en_US');
        $method->setFallbackLocale('en_US');
        $method->setName('Paynow');
        $method->setEnabled(true);
        $method->setGatewayConfig($gatewayConfig);

        $this->em()->persist($gatewayConfig);
        $this->em()->persist($method);

        return $method;
    }

    /**
     * Creates an offline payment method available in the payment's channel, persisted but not flushed.
     */
    protected function createBankTransferMethod(PaymentInterface $payment): PaymentMethodInterface
    {
        $gatewayConfig = $this->factory('gateway_config')->createNew();
        self::assertInstanceOf(GatewayConfigInterface::class, $gatewayConfig);
        $gatewayConfig->setFactoryName('offline');
        $gatewayConfig->setGatewayName('offline');

        $method = $this->factory('payment_method')->createNew();
        self::assertInstanceOf(PaymentMethodInterface::class, $method);
        $method->setCode('BANK_TRANSFER');
        $method->setCurrentLocale('en_US');
        $method->setFallbackLocale('en_US');
        $method->setName('Bank transfer');
        $method->setEnabled(true);
        $method->setGatewayConfig($gatewayConfig);
        $channel = $payment->getOrder()?->getChannel();
        self::assertInstanceOf(ChannelInterface::class, $channel);
        $method->addChannel($channel);

        $this->em()->persist($gatewayConfig);
        $this->em()->persist($method);

        return $method;
    }

    /**
     * Creates and dispatches a payment request the same way the plugin's payment transition listener does.
     */
    protected function dispatchPaymentRequest(PaymentInterface $payment, string $action): void
    {
        $payment = $this->reloadPayment($payment);
        $method = $payment->getMethod();
        self::assertInstanceOf(PaymentMethodInterface::class, $method);

        $paymentRequest = self::service(PaymentRequestFactoryInterface::class, 'sylius.factory.payment_request')->create($payment, $method);
        $paymentRequest->setAction($action);
        self::service(PaymentRequestRepositoryInterface::class, 'sylius.repository.payment_request')->add($paymentRequest);

        self::service(PaymentRequestAnnouncerInterface::class, 'sylius.announcer.payment_request')->dispatchPaymentRequestCommand($paymentRequest);
    }

    /**
     * Goes through the shop "pay" flow and returns the URL of the Paynow paywall.
     */
    protected function payInShop(): string
    {
        $this->client->request('GET', '/en_US/order/order-token/pay');
        $response = $this->client->getResponse();
        self::assertTrue($response->isRedirect(), (string) $response->getContent());

        $this->client->request('GET', (string) $response->headers->get('Location'));
        $response = $this->client->getResponse();
        self::assertSame(Response::HTTP_SEE_OTHER, $response->getStatusCode(), (string) $response->getContent());

        return (string) $response->headers->get('Location');
    }

    /**
     * Opens the shop return URL (continueUrl) of the Paynow payment.
     */
    protected function returnFromPaynow(string $paymentId): Response
    {
        $continueUrl = $this->paynow->payment($paymentId)['request']['continueUrl'] ?? null;
        self::assertIsString($continueUrl);
        $this->client->request('GET', (string) parse_url($continueUrl, PHP_URL_PATH));

        return $this->client->getResponse();
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<array-key, mixed>
     */
    protected function postPaymentRequest(array $body): array
    {
        $this->client->request(
            'POST',
            '/api/v2/shop/orders/order-token/payment-requests',
            server: ['CONTENT_TYPE' => 'application/ld+json', 'HTTP_ACCEPT' => 'application/ld+json'],
            content: json_encode($body, JSON_THROW_ON_ERROR),
        );

        $data = json_decode((string) $this->client->getResponse()->getContent(), true);

        return is_array($data) ? $data : [];
    }

    protected function notify(string $body, ?string $signature, string $methodCode = self::METHOD_CODE): Response
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $signature) {
            $server['HTTP_SIGNATURE'] = $signature;
        }
        $this->client->request('POST', '/payment-methods/' . $methodCode, server: $server, content: $body);

        return $this->client->getResponse();
    }

    /**
     * Sends the signed status notification Paynow sends for this payment.
     */
    protected function notifyPayment(string $paymentId, string $status = 'CONFIRMED'): Response
    {
        $body = self::notificationBody($paymentId, $this->externalId($paymentId), $status);

        return $this->notify($body, self::signNotification($body));
    }

    protected static function notificationBody(string $paymentId, string $externalId, string $status): string
    {
        return json_encode([
            'paymentId' => $paymentId,
            'externalId' => $externalId,
            'status' => $status,
            'modifiedAt' => '2026-11-22T10:00:00',
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * externalId the plugin sent to Paynow when it created this payment.
     */
    protected function externalId(string $paymentId): string
    {
        $externalId = $this->paynow->payment($paymentId)['request']['externalId'] ?? null;
        self::assertIsString($externalId);

        return $externalId;
    }

    /**
     * Notification signature computed independently of the plugin's SignatureVerifier.
     */
    protected static function signNotification(string $body): string
    {
        return base64_encode(hash_hmac('sha256', $body, self::SIGNATURE_KEY, true));
    }

    protected function reloadPayment(PaymentInterface $payment): PaymentInterface
    {
        $this->em()->clear();
        $reloaded = $this->em()->find($payment::class, $payment->getId());
        self::assertInstanceOf(PaymentInterface::class, $reloaded);

        return $reloaded;
    }

    /**
     * Writes the payment the way a concurrent CONFIRMED notification or refund from Sylius would, behind the back of the entity manager.
     */
    protected function storeInAnotherProcess(PaymentInterface $stale, string $state, ?string $confirmedPaymentId = null, ?string $refundId = null): void
    {
        $stored = new Payment();
        $stored->setDetails($stale->getDetails());
        $details = PaymentDetails::of($stored);
        if (null !== $confirmedPaymentId) {
            $details->recordStatus($confirmedPaymentId, PaymentStatus::STATUS_CONFIRMED);
            $details->setCompletedPaymentId($confirmedPaymentId);
        }
        if (null !== $refundId) {
            $details->addRefund($refundId, '0193a4c2-7d1e-7000-8000-000000000001', (int) $stale->getAmount(), RefundStatus::STATUS_PENDING);
        }
        $details->save();

        $this->em()->getConnection()->update(
            $this->em()->getClassMetadata($stale::class)->getTableName(),
            ['state' => $state, 'details' => json_encode($stored->getDetails(), JSON_THROW_ON_ERROR)],
            ['id' => $stale->getId()],
        );
    }

    protected function applyStaleTransition(PaymentInterface $stale, string $transition): void
    {
        $stateMachine = self::service(StateMachineInterface::class, 'sylius_abstraction.state_machine');

        $stateMachine->apply($stale, PaymentTransitions::GRAPH, $transition);
        $this->em()->flush();
    }

    // DBAL, because the entity manager is closed after the failed transaction.
    protected function storedState(PaymentInterface $payment): mixed
    {
        return $this->em()->getConnection()->fetchOne(
            'SELECT state FROM ' . $this->em()->getClassMetadata($payment::class)->getTableName() . ' WHERE id = ?',
            [$payment->getId()],
        );
    }

    protected function details(PaymentInterface $payment): PaymentDetails
    {
        return PaymentDetails::of($this->reloadPayment($payment));
    }

    /**
     * @return list<PaymentRequestInterface>
     */
    protected function paymentRequests(string $action): array
    {
        $this->em()->clear();
        $repository = self::service(ObjectRepository::class, 'sylius.repository.payment_request');

        /** @var list<PaymentRequestInterface> $requests */
        $requests = $repository->findBy(['action' => $action]);

        return $requests;
    }

    /**
     * Reads a nested value from decoded JSON, failing the test when the path does not exist.
     *
     * @param array<array-key, mixed> $data
     */
    protected static function at(array $data, string ...$path): mixed
    {
        $value = $data;
        foreach ($path as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @return FactoryInterface<object>
     */
    protected function factory(string $resource): FactoryInterface
    {
        return self::service(FactoryInterface::class, 'sylius.factory.' . $resource);
    }

    /**
     * Fetches a service from the test container and checks its type.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected static function service(string $class, string $id): object
    {
        $service = self::getContainer()->get($id);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
