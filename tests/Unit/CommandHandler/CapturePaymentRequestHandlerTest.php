<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\CommandHandler;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\PaynowClient;
use Refberg\SyliusPaynowPlugin\Command\CapturePaymentRequest;
use Refberg\SyliusPaynowPlugin\CommandHandler\CapturePaymentRequestHandler;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolver;
use Refberg\SyliusPaynowPlugin\Order\ExternalIdGenerator;
use Refberg\SyliusPaynowPlugin\Order\PaymentRequestBodyFactoryInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifier;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Tests\Refberg\SyliusPaynowPlugin\Support\FakePaynow;
use Tests\Refberg\SyliusPaynowPlugin\Support\MemoryLogger;
use Tests\Refberg\SyliusPaynowPlugin\Support\PaymentStateMachine;
use function json_encode;
use function print_r;

final class CapturePaymentRequestHandlerTest extends TestCase
{
    private const REQUEST_ID = '3f2504e0-4f89-11d3-9a0c-0305e82c3301';

    private FakePaynow $paynow;

    private MemoryLogger $logger;

    private Payment $payment;

    private PaymentRequest $paymentRequest;

    protected function setUp(): void
    {
        $this->paynow = new FakePaynow();
        $this->logger = new MemoryLogger();
        $this->payment = new class() extends Payment {
            public function getId(): int
            {
                return 42;
            }
        };
        $this->payment->setOrder(new Order());
        $this->payment->setAmount(1500);
        $this->payment->setCurrencyCode('PLN');
        $this->payment->setState(PaymentInterface::STATE_NEW);
        $this->paymentRequest = self::paymentRequest($this->payment, [
            PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox',
            PaynowGateway::CONFIG_API_KEY => FakePaynow::API_KEY,
            PaynowGateway::CONFIG_SIGNATURE_KEY => FakePaynow::SIGNATURE_KEY,
        ]);
    }

    public function test_paynow_payment_is_created_and_the_customer_can_be_redirected_to_it(): void
    {
        $this->handle();

        [$paymentId] = $this->paynow->paymentIds();
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $this->paymentRequest->getState());
        self::assertSame([
            'redirect_url' => 'https://paywall.sandbox.paynow.pl/' . $paymentId . '?token=fake',
            'payment_id' => $paymentId,
            'external_id' => 'order-42-3f2504e04f89',
        ], $this->paymentRequest->getResponseData());
        self::assertSame(self::REQUEST_ID, $this->paynow->requests('POST')[0]['headers']['idempotency-key']);

        $details = PaymentDetails::of($this->payment);
        self::assertSame($paymentId, $details->getCurrentPaymentId());
        self::assertSame('order-42-3f2504e04f89', $details->getExternalId($paymentId));
        self::assertSame(1500, $details->getAmount($paymentId));
        self::assertSame('PLN', $details->getCurrency($paymentId));
        self::assertSame('NEW', $details->getStatus($paymentId));
        self::assertSame('PAYNOW', $details->getMethodCode($paymentId));

        // Creating a Paynow payment is not a proof of payment.
        self::assertSame(PaymentInterface::STATE_NEW, $this->payment->getState());
        $this->assertLogHasNoSecrets();
    }

    #[TestWith([PaymentRequestInterface::STATE_PROCESSING])]
    #[TestWith([PaymentRequestInterface::STATE_COMPLETED])]
    #[TestWith([PaymentRequestInterface::STATE_FAILED])]
    public function test_request_that_is_not_new_creates_no_paynow_payment(string $state): void
    {
        $this->paymentRequest->setState($state);

        $this->handle();

        self::assertSame([], $this->paynow->requests());
        self::assertSame($state, $this->paymentRequest->getState());
    }

    public function test_payment_completed_while_waiting_for_the_lock_gets_no_new_paynow_payment(): void
    {
        // A notification completes the payment while the capture waits for the lock.
        $paymentLocker = self::createStub(PaymentLockerInterface::class);
        $paymentLocker->method('lock')->willReturnCallback(static function (PaymentInterface $locked): void {
            $locked->setState(PaymentInterface::STATE_COMPLETED);
        });

        $this->handle(paymentLocker: $paymentLocker);

        self::assertSame([], $this->paynow->requests());
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $this->paymentRequest->getState());
        self::assertSame(['error' => 'Payment in state "completed" cannot be paid.'], $this->paymentRequest->getResponseData());
    }

    public function test_paynow_error_fails_the_request_without_secrets(): void
    {
        $this->paynow->failNextRequest(500);

        $this->handle();

        self::assertCount(1, $this->paynow->requests());
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $this->paymentRequest->getState());
        self::assertSame(['error' => 'Creating Paynow payment failed (HTTP 500: SYSTEM_TEMPORARILY_UNAVAILABLE).'], $this->paymentRequest->getResponseData());
        self::assertNull(PaymentDetails::of($this->payment)->getCurrentPaymentId());
        self::assertSame('Could not create Paynow payment.', $this->logger->records[1]['message']);
        self::assertSame(42, $this->logger->records[1]['context']['payment_id']);
        $this->assertLogHasNoSecrets();
    }

    public function test_method_without_api_key_fails_the_request_without_calling_paynow(): void
    {
        $this->paymentRequest = self::paymentRequest($this->payment, [
            PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox',
            PaynowGateway::CONFIG_SIGNATURE_KEY => FakePaynow::SIGNATURE_KEY,
        ]);

        $this->handle();

        self::assertSame([], $this->paynow->requests());
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $this->paymentRequest->getState());
        self::assertSame(['error' => 'Payment method "PAYNOW" is missing the Paynow "api_key" setting.'], $this->paymentRequest->getResponseData());
    }

    public function test_payment_that_cannot_be_described_for_paynow_fails_the_request_without_calling_paynow(): void
    {
        $bodyFactory = self::createStub(PaymentRequestBodyFactoryInterface::class);
        $bodyFactory->method('create')->willThrowException(new InvalidArgumentException('Payment has no order.'));

        $this->handle(bodyFactory: $bodyFactory);

        self::assertSame([], $this->paynow->requests());
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $this->paymentRequest->getState());
        self::assertSame(['error' => 'Payment has no order.'], $this->paymentRequest->getResponseData());
        self::assertNull(PaymentDetails::of($this->payment)->getCurrentPaymentId());
    }

    /**
     * @param array<string, string> $response
     */
    #[TestWith([['paymentId' => 'P-1', 'status' => 'NEW']])]
    #[TestWith([['paymentId' => 'P-1', 'status' => 'ERROR', 'redirectUrl' => 'https://paywall.sandbox.paynow.pl/P-1']])]
    #[TestWith([['paymentId' => 'P-1', 'status' => 'CONFIRMED', 'redirectUrl' => 'https://paywall.sandbox.paynow.pl/P-1']])]
    public function test_paynow_payment_that_cannot_be_paid_fails_the_request(array $response): void
    {
        $this->handle(new MockHttpClient(new MockResponse((string) json_encode($response), ['http_code' => 201])));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $this->paymentRequest->getState());
        self::assertSame(['error' => 'Paynow payment cannot be paid.'], $this->paymentRequest->getResponseData());
        self::assertNull(PaymentDetails::of($this->payment)->getCurrentPaymentId());
        self::assertSame([
            'payment_id' => 42,
            'paynow_payment_id' => 'P-1',
            'status' => $response['status'],
        ], $this->logger->records[1]['context']);
        $this->assertLogHasNoSecrets();
    }

    public function test_pending_paynow_payment_can_be_paid(): void
    {
        $this->handle(new MockHttpClient(new MockResponse((string) json_encode([
            'paymentId' => 'P-1',
            'status' => 'PENDING',
            'redirectUrl' => 'https://paywall.sandbox.paynow.pl/P-1',
        ]), ['http_code' => 201])));

        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $this->paymentRequest->getState());
        self::assertSame('PENDING', PaymentDetails::of($this->payment)->getStatus('P-1'));
    }

    private function handle(?HttpClientInterface $httpClient = null, ?PaymentLockerInterface $paymentLocker = null, ?PaymentRequestBodyFactoryInterface $bodyFactory = null): void
    {
        $paymentRequestProvider = self::createStub(PaymentRequestProviderInterface::class);
        $paymentRequestProvider->method('provide')->willReturn($this->paymentRequest);

        if (!$bodyFactory instanceof PaymentRequestBodyFactoryInterface) {
            $bodyFactory = self::createStub(PaymentRequestBodyFactoryInterface::class);
            $bodyFactory->method('create')->willReturnCallback(static fn (PaymentRequestInterface $request, PaymentInterface $payment, string $externalId): array => [
                'amount' => 1500, 'currency' => 'PLN', 'externalId' => $externalId, 'description' => 'Order',
                'buyer' => ['email' => 'buyer@example.com'], 'continueUrl' => 'https://shop.example/after-pay',
            ]);
        }

        $handler = new CapturePaymentRequestHandler(
            $paymentRequestProvider,
            new CredentialsResolver(),
            new PaynowClient($httpClient ?? new MockHttpClient($this->paynow, 'https://' . FakePaynow::HOST), new SignatureVerifier(), $this->logger),
            $bodyFactory,
            new ExternalIdGenerator(),
            $paymentLocker ?? self::createStub(PaymentLockerInterface::class),
            new PaymentStateMachine(),
            $this->logger,
        );

        $handler(new CapturePaymentRequest(self::REQUEST_ID));
    }

    private function assertLogHasNoSecrets(): void
    {
        $log = print_r($this->logger->records, true);
        self::assertStringNotContainsString(FakePaynow::API_KEY, $log);
        self::assertStringNotContainsString(FakePaynow::SIGNATURE_KEY, $log);
        self::assertStringNotContainsString('paywall', $log);
        self::assertStringNotContainsString('redirect_url', $log);
    }

    /**
     * @param array<string, string> $config
     */
    private static function paymentRequest(Payment $payment, array $config): PaymentRequest
    {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName(PaynowGateway::FACTORY_NAME);
        $gatewayConfig->setGatewayName('paynow');
        $gatewayConfig->setConfig($config);
        $method = new PaymentMethod();
        $method->setCode('PAYNOW');
        $method->setGatewayConfig($gatewayConfig);
        $payment->setMethod($method);

        return new class($payment, $method) extends PaymentRequest {
            public function getId(): string
            {
                return '3f2504e0-4f89-11d3-9a0c-0305e82c3301';
            }
        };
    }
}
