<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\CommandHandler;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowApiException;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\Model\RefundStatus;
use Refberg\SyliusPaynowPlugin\Api\PaynowClient;
use Refberg\SyliusPaynowPlugin\Api\PaynowClientInterface;
use Refberg\SyliusPaynowPlugin\Command\RefundPaymentRequest;
use Refberg\SyliusPaynowPlugin\CommandHandler\RefundPaymentRequestHandler;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolver;
use Refberg\SyliusPaynowPlugin\Config\PaynowCredentials;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifier;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Tests\Refberg\SyliusPaynowPlugin\Support\FakePaynow;
use Tests\Refberg\SyliusPaynowPlugin\Support\MemoryLogger;
use Tests\Refberg\SyliusPaynowPlugin\Support\PaymentStateMachine;
use function is_string;
use function print_r;

final class RefundPaymentRequestHandlerTest extends TestCase
{
    private const REQUEST_ID = '3f2504e0-4f89-11d3-9a0c-0305e82c3301';

    public function test_request_that_is_not_new_is_ignored(): void
    {
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::never())->method('createRefund');
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::never())->method('lock');

        [$payment, $request] = $this->handle($client, locker: $locker, requestState: PaymentRequestInterface::STATE_PROCESSING);

        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $request->getState());
        self::assertSame([], $request->getResponseData());
        self::assertSame([], PaymentDetails::of($payment)->refunds());
    }

    public function test_method_without_api_key_fails_the_request_without_calling_paynow(): void
    {
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::never())->method('createRefund');
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::never())->method('lock');

        [, $request] = $this->handle($client, locker: $locker, config: [
            PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox',
            PaynowGateway::CONFIG_SIGNATURE_KEY => FakePaynow::SIGNATURE_KEY,
        ]);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Payment method "PAYNOW" is missing the Paynow "api_key" setting.'], $request->getResponseData());
    }

    public function test_payment_that_is_not_refunded_fails_the_request_without_calling_paynow(): void
    {
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::never())->method('createRefund');
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::once())->method('lock');

        [, $request] = $this->handle($client, locker: $locker, paymentState: PaymentInterface::STATE_COMPLETED);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Payment in state "completed" cannot be refunded.'], $request->getResponseData());
    }

    public function test_payment_without_a_completed_paynow_payment_fails_the_request_without_calling_paynow(): void
    {
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::never())->method('createRefund');
        $logger = new MemoryLogger();

        [, $request] = $this->handle($client, $logger, completedPaymentId: null);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'No completed Paynow payment for this payment.'], $request->getResponseData());
        self::assertSame('error', $logger->records[0]['level'] ?? null);
        self::assertSame(['payment_id' => 42], $logger->records[0]['context']);
    }

    #[TestWith(['P-1', 1000, 'PLN'])]
    #[TestWith(['P-1', 1500, 'EUR'])]
    #[TestWith(['P-9', 1500, 'PLN'])]
    public function test_paid_paynow_payment_that_does_not_match_the_payment_fails_the_request_without_calling_paynow(string $completedPaymentId, int $paynowAmount, string $paynowCurrency): void
    {
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::never())->method('createRefund');
        $logger = new MemoryLogger();

        [$payment, $request] = $this->handle($client, $logger, completedPaymentId: $completedPaymentId, paynowAmount: $paynowAmount, paynowCurrency: $paynowCurrency);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Paid Paynow payment does not match the payment amount or currency.'], $request->getResponseData());
        self::assertSame([], PaymentDetails::of($payment)->refunds());
        self::assertSame('error', $logger->records[0]['level'] ?? null);
        self::assertSame(['payment_id' => 42, 'paynow_payment_id' => $completedPaymentId], $logger->records[0]['context']);
    }

    public function test_active_refund_completes_the_request_without_a_second_refund(): void
    {
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::never())->method('createRefund');

        [$payment, $request] = $this->handle($client, refundStatus: RefundStatus::STATUS_PENDING);

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $request->getState());
        self::assertSame(['payment_id' => 'P-1', 'already_requested' => true], $request->getResponseData());
        self::assertCount(1, PaymentDetails::of($payment)->refunds());
    }

    public function test_refund_rejected_by_paynow_fails_the_request_and_logs_an_error(): void
    {
        $client = self::createStub(PaynowClientInterface::class);
        $client->method('createRefund')->willThrowException(new PaynowApiException('Creating Paynow refund failed (HTTP 400: INSUFFICIENT_BALANCE_FUNDS).', 400, 'INSUFFICIENT_BALANCE_FUNDS'));
        $logger = new MemoryLogger();

        [$payment, $request] = $this->handle($client, $logger);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Creating Paynow refund failed (HTTP 400: INSUFFICIENT_BALANCE_FUNDS).'], $request->getResponseData());
        self::assertSame([], PaymentDetails::of($payment)->refunds());
        self::assertSame('error', $logger->records[0]['level'] ?? null);
        self::assertSame('Paynow refund request failed; check in the Paynow panel whether the refund exists before refunding manually.', $logger->records[0]['message']);
        self::assertSame([
            'payment_id' => 42,
            'paynow_payment_id' => 'P-1',
            'reason' => 'Creating Paynow refund failed (HTTP 400: INSUFFICIENT_BALANCE_FUNDS).',
        ], $logger->records[0]['context']);
        self::assertStringNotContainsString(FakePaynow::API_KEY, print_r($logger->records, true));
    }

    public function test_full_refund_of_the_completed_paynow_payment_is_requested_and_recorded(): void
    {
        $calls = [];
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::once())->method('createRefund')->willReturnCallback(static function (PaynowCredentials $credentials, string $paymentId, int $amount, string $idempotencyKey, ?string $notificationUrl = null) use (&$calls): RefundStatus {
            $calls[] = [$credentials->apiKey, $paymentId, $amount, $idempotencyKey, $notificationUrl];

            return new RefundStatus('R-1', RefundStatus::STATUS_PENDING);
        });
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::once())->method('lock');

        [$payment, $request] = $this->handle($client, locker: $locker, refundStatus: RefundStatus::STATUS_FAILED);

        self::assertSame([[FakePaynow::API_KEY, 'P-1', 1500, self::REQUEST_ID, 'https://shop.example/payment-methods/PAYNOW?externalId=order-42-3f2504e04f89']], $calls);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $request->getState());
        self::assertSame(['payment_id' => 'P-1', 'refund_id' => 'R-1', 'refund_status' => 'PENDING'], $request->getResponseData());
        self::assertSame(
            ['request_id' => self::REQUEST_ID, 'amount' => 1500, 'status' => 'PENDING'],
            PaymentDetails::of($payment)->refunds()['R-1'] ?? null,
        );
    }

    public function test_paid_paynow_payment_without_an_external_id_fails_the_request_without_calling_paynow(): void
    {
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::never())->method('createRefund');

        [$payment, $request] = $this->handle($client, externalId: null);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Paid Paynow payment has no externalId.'], $request->getResponseData());
        self::assertSame([], PaymentDetails::of($payment)->refunds());
    }

    public function test_request_without_an_id_fails_without_calling_paynow(): void
    {
        $paynow = new FakePaynow();

        [$payment, $request] = $this->handle(new PaynowClient(new MockHttpClient($paynow, 'https://' . FakePaynow::HOST), new SignatureVerifier()), withRequestId: false);

        self::assertSame([], $paynow->requests());
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Paynow idempotency key must have 1 to 45 characters.'], $request->getResponseData());
        self::assertSame([], PaymentDetails::of($payment)->refunds());
    }

    /**
     * @param array<string, string>|null $config
     *
     * @return array{Payment, PaymentRequestInterface}
     */
    private function handle(
        PaynowClientInterface $client,
        MemoryLogger $logger = new MemoryLogger(),
        ?PaymentLockerInterface $locker = null,
        ?array $config = null,
        string $paymentState = PaymentInterface::STATE_REFUNDED,
        string $requestState = PaymentRequestInterface::STATE_NEW,
        ?string $completedPaymentId = 'P-1',
        ?string $refundStatus = null,
        int $paynowAmount = 1500,
        string $paynowCurrency = 'PLN',
        ?string $externalId = 'order-42-3f2504e04f89',
        bool $withRequestId = true,
    ): array {
        $method = self::paynowMethod($config);
        $payment = new class() extends Payment {
            public function getId(): int
            {
                return 42;
            }
        };
        $payment->setMethod($method);
        $payment->setAmount(1500);
        $payment->setCurrencyCode('PLN');
        $payment->setState($paymentState);
        $details = PaymentDetails::of($payment);
        $details->addPayment('P-1', $externalId ?? '', $paynowAmount, $paynowCurrency, PaymentStatus::STATUS_CONFIRMED);
        if (null !== $completedPaymentId) {
            $details->setCompletedPaymentId($completedPaymentId);
        }
        if (null !== $refundStatus) {
            $details->addRefund('R-0', 'previous-request', 1500, $refundStatus);
        }
        $details->save();
        if (null === $externalId) {
            $payment->setDetails([PaynowGateway::DETAILS_KEY => [
                'payments' => ['P-1' => ['amount' => $paynowAmount, 'currency' => $paynowCurrency, 'status' => PaymentStatus::STATUS_CONFIRMED]],
                'completed_payment_id' => $completedPaymentId,
            ]]);
        }

        $request = $withRequestId ? new class($payment, $method) extends PaymentRequest {
            public function getId(): string
            {
                return '3f2504e0-4f89-11d3-9a0c-0305e82c3301';
            }
        } : new PaymentRequest($payment, $method);
        $request->setAction(PaymentRequestInterface::ACTION_REFUND);
        $request->setState($requestState);

        $paymentRequestProvider = self::createStub(PaymentRequestProviderInterface::class);
        $paymentRequestProvider->method('provide')->willReturn($request);

        $urlGenerator = self::createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(static function (string $name, array $parameters, int $referenceType): string {
            self::assertSame('sylius_payment_method_notify', $name);
            self::assertSame(UrlGeneratorInterface::ABSOLUTE_URL, $referenceType);
            self::assertTrue(is_string($parameters['code'] ?? null) && is_string($parameters['externalId'] ?? null));

            return 'https://shop.example/payment-methods/' . $parameters['code'] . '?externalId=' . $parameters['externalId'];
        });

        $handler = new RefundPaymentRequestHandler(
            $paymentRequestProvider,
            new CredentialsResolver(),
            $client,
            $locker ?? self::createStub(PaymentLockerInterface::class),
            $urlGenerator,
            new PaymentStateMachine(),
            $logger,
        );

        $handler(new RefundPaymentRequest(self::REQUEST_ID));

        return [$payment, $request];
    }

    /**
     * @param array<string, string>|null $config
     */
    private static function paynowMethod(?array $config): PaymentMethod
    {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName(PaynowGateway::FACTORY_NAME);
        $gatewayConfig->setGatewayName('paynow');
        $gatewayConfig->setConfig($config ?? [
            PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox',
            PaynowGateway::CONFIG_API_KEY => FakePaynow::API_KEY,
            PaynowGateway::CONFIG_SIGNATURE_KEY => FakePaynow::SIGNATURE_KEY,
        ]);
        $method = new PaymentMethod();
        $method->setCode('PAYNOW');
        $method->setGatewayConfig($gatewayConfig);

        return $method;
    }
}
