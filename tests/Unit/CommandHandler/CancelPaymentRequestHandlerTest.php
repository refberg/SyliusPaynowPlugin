<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\CommandHandler;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowApiException;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\PaynowClientInterface;
use Refberg\SyliusPaynowPlugin\Command\CancelPaymentRequest;
use Refberg\SyliusPaynowPlugin\CommandHandler\CancelPaymentRequestHandler;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolver;
use Refberg\SyliusPaynowPlugin\Config\PaynowCredentials;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;
use Tests\Refberg\SyliusPaynowPlugin\Support\FakePaynow;
use Tests\Refberg\SyliusPaynowPlugin\Support\MemoryLogger;
use Tests\Refberg\SyliusPaynowPlugin\Support\PaymentStateMachine;
use function count;
use function print_r;

final class CancelPaymentRequestHandlerTest extends TestCase
{
    public function test_request_that_is_not_new_is_ignored(): void
    {
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::never())->method('expirePayment');

        [$payment, $request] = $this->handle($client, ['P-1'], requestState: PaymentRequestInterface::STATE_COMPLETED);

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $request->getState());
        self::assertSame([], $request->getResponseData());
        self::assertSame(PaymentStatus::STATUS_NEW, PaymentDetails::of($payment)->getStatus('P-1'));
    }

    public function test_method_without_api_key_fails_the_request_without_calling_paynow(): void
    {
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::never())->method('expirePayment');
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::never())->method('lock');

        [$payment, $request] = $this->handle($client, ['P-1'], locker: $locker, config: [
            PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox',
            PaynowGateway::CONFIG_SIGNATURE_KEY => FakePaynow::SIGNATURE_KEY,
        ]);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Payment method "PAYNOW" is missing the Paynow "api_key" setting.'], $request->getResponseData());
        self::assertSame(PaymentStatus::STATUS_NEW, PaymentDetails::of($payment)->getStatus('P-1'));
    }

    public function test_payment_that_is_not_cancelled_fails_the_request_without_calling_paynow(): void
    {
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::never())->method('expirePayment');
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::once())->method('lock');

        [$payment, $request] = $this->handle($client, ['P-1'], locker: $locker, paymentState: PaymentInterface::STATE_NEW);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Payment in state "new" cannot be cancelled.'], $request->getResponseData());
        self::assertSame(PaymentStatus::STATUS_NEW, PaymentDetails::of($payment)->getStatus('P-1'));
    }

    public function test_payment_that_cannot_be_read_after_the_expire_fails_the_request(): void
    {
        $client = self::createStub(PaynowClientInterface::class);
        $client->method('getPaymentStatus')->willThrowException(new PaynowApiException('Reading Paynow payment status failed (HTTP 503).', 503));
        $logger = new MemoryLogger();

        [$payment, $request] = $this->handle($client, ['P-1'], $logger);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Reading Paynow payment status failed (HTTP 503).'], $request->getResponseData());
        self::assertSame(PaymentStatus::STATUS_NEW, PaymentDetails::of($payment)->getStatus('P-1'));
        self::assertSame('error', $logger->records[0]['level'] ?? null);
        self::assertStringNotContainsString(FakePaynow::API_KEY, print_r($logger->records, true));
    }

    public function test_payment_that_is_not_expired_after_the_expire_fails_the_request(): void
    {
        $client = self::createStub(PaynowClientInterface::class);
        $client->method('getPaymentStatus')->willReturn(new PaymentStatus('P-1', PaymentStatus::STATUS_CONFIRMED));
        $logger = new MemoryLogger();

        [$payment, $request] = $this->handle($client, ['P-1'], $logger);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Paynow payment "P-1" is "CONFIRMED" after the expire request.'], $request->getResponseData());
        self::assertSame(PaymentStatus::STATUS_NEW, PaymentDetails::of($payment)->getStatus('P-1'));
        self::assertSame('error', $logger->records[0]['level'] ?? null);
        self::assertSame('Could not expire Paynow payment; check it in the Paynow panel.', $logger->records[0]['message']);
        self::assertSame(['payment_id' => 42, 'paynow_payment_id' => 'P-1', 'reason' => 'Paynow payment "P-1" is "CONFIRMED" after the expire request.'], $logger->records[0]['context']);
    }

    /**
     * @param array<string, mixed> $responseData
     */
    #[TestWith([false, PaymentStatus::STATUS_EXPIRED, ['expired_payment_ids' => ['P-2', 'P-1']]])]
    #[TestWith([true, PaymentStatus::STATUS_NEW, ['error' => 'Expiring Paynow payment failed (HTTP 500).']])]
    public function test_every_open_payment_is_expired_even_after_a_failure(bool $firstExpireFails, string $firstPaymentStatus, array $responseData): void
    {
        $expireCalls = [];
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::exactly(2))->method('expirePayment')->willReturnCallback(static function (PaynowCredentials $credentials, string $paymentId) use (&$expireCalls, $firstExpireFails): void {
            $expireCalls[] = $paymentId;
            if ($firstExpireFails && 1 === count($expireCalls)) {
                throw new PaynowApiException('Expiring Paynow payment failed (HTTP 500).', 500);
            }
        });
        $client->method('getPaymentStatus')->willReturnCallback(static fn (PaynowCredentials $credentials, string $paymentId): PaymentStatus => new PaymentStatus($paymentId, PaymentStatus::STATUS_EXPIRED));
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::once())->method('lock');

        [$payment, $request] = $this->handle($client, ['P-1', 'P-2'], locker: $locker);

        self::assertSame(['P-2', 'P-1'], $expireCalls);
        self::assertSame($responseData, $request->getResponseData());
        self::assertSame($firstExpireFails ? PaymentRequestInterface::STATE_FAILED : PaymentRequestInterface::STATE_COMPLETED, $request->getState());
        $details = PaymentDetails::of($payment);
        self::assertSame($firstPaymentStatus, $details->getStatus('P-2'));
        self::assertSame(PaymentStatus::STATUS_EXPIRED, $details->getStatus('P-1'));
    }

    public function test_each_open_payment_is_expired_with_the_method_that_created_it(): void
    {
        $calls = [];
        $client = self::createStub(PaynowClientInterface::class);
        $client->method('expirePayment')->willReturnCallback(static function (PaynowCredentials $credentials, string $paymentId) use (&$calls): void {
            $calls[] = ['expire', $paymentId, $credentials->apiKey];
        });
        $client->method('getPaymentStatus')->willReturnCallback(static function (PaynowCredentials $credentials, string $paymentId) use (&$calls): PaymentStatus {
            $calls[] = ['status', $paymentId, $credentials->apiKey];

            return new PaymentStatus($paymentId, PaymentStatus::STATUS_EXPIRED);
        });
        $paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->expects(self::once())->method('findOneBy')->with(['code' => 'PAYNOW2'])->willReturn(self::paynowMethod([
            PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox',
            PaynowGateway::CONFIG_API_KEY => FakePaynow::OTHER_API_KEY,
            PaynowGateway::CONFIG_SIGNATURE_KEY => FakePaynow::OTHER_SIGNATURE_KEY,
        ], 'PAYNOW2'));

        [, $request] = $this->handle($client, ['P-1', 'P-2'], methodCodes: ['P-1' => 'PAYNOW2', 'P-2' => 'PAYNOW'], paymentMethodRepository: $paymentMethodRepository);

        self::assertSame([
            ['expire', 'P-2', FakePaynow::API_KEY],
            ['status', 'P-2', FakePaynow::API_KEY],
            ['expire', 'P-1', FakePaynow::OTHER_API_KEY],
            ['status', 'P-1', FakePaynow::OTHER_API_KEY],
        ], $calls);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $request->getState());
        self::assertSame(['expired_payment_ids' => ['P-2', 'P-1']], $request->getResponseData());
    }

    public function test_unconfigured_method_of_one_payment_does_not_stop_expiring_the_others(): void
    {
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::once())->method('expirePayment')->with(self::anything(), 'P-2');
        $client->method('getPaymentStatus')->willReturn(new PaymentStatus('P-2', PaymentStatus::STATUS_EXPIRED));
        $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->method('findOneBy')->willReturn(self::paynowMethod([PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox'], 'PAYNOW2'));
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::once())->method('lock');
        $logger = new MemoryLogger();

        [$payment, $request] = $this->handle($client, ['P-1', 'P-2'], $logger, $locker, methodCodes: ['P-1' => 'PAYNOW2'], paymentMethodRepository: $paymentMethodRepository);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $request->getState());
        self::assertSame(['error' => 'Payment method "PAYNOW2" is missing the Paynow "api_key" setting.'], $request->getResponseData());
        $details = PaymentDetails::of($payment);
        self::assertSame(PaymentStatus::STATUS_NEW, $details->getStatus('P-1'));
        self::assertSame(PaymentStatus::STATUS_EXPIRED, $details->getStatus('P-2'));
        self::assertSame('error', $logger->records[0]['level'] ?? null);
        self::assertSame(['payment_id' => 42, 'paynow_payment_id' => 'P-1', 'reason' => 'Payment method "PAYNOW2" is missing the Paynow "api_key" setting.'], $logger->records[0]['context']);
    }

    /**
     * @param list<string> $paymentIds
     * @param array<string, string>|null $config
     * @param array<string, string> $methodCodes
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     *
     * @return array{Payment, PaymentRequestInterface}
     */
    private function handle(
        PaynowClientInterface $client,
        array $paymentIds,
        MemoryLogger $logger = new MemoryLogger(),
        ?PaymentLockerInterface $locker = null,
        ?array $config = null,
        string $paymentState = PaymentInterface::STATE_CANCELLED,
        string $requestState = PaymentRequestInterface::STATE_NEW,
        array $methodCodes = [],
        ?PaymentMethodRepositoryInterface $paymentMethodRepository = null,
    ): array {
        $method = self::paynowMethod($config);
        $payment = new class() extends Payment {
            public function getId(): int
            {
                return 42;
            }
        };
        $payment->setMethod($method);
        $payment->setState($paymentState);
        $details = PaymentDetails::of($payment);
        foreach ($paymentIds as $paymentId) {
            $details->addPayment($paymentId, 'order-42-3f2504e04f89', 1500, 'PLN', PaymentStatus::STATUS_NEW, $methodCodes[$paymentId] ?? null);
        }
        $details->save();

        $request = new PaymentRequest($payment, $method);
        $request->setAction(PaymentRequestInterface::ACTION_CANCEL);
        $request->setState($requestState);

        $paymentRequestProvider = self::createStub(PaymentRequestProviderInterface::class);
        $paymentRequestProvider->method('provide')->willReturn($request);

        $handler = new CancelPaymentRequestHandler(
            $paymentRequestProvider,
            new CredentialsResolver(),
            $client,
            $locker ?? self::createStub(PaymentLockerInterface::class),
            new PaymentStateMachine(),
            $logger,
            $paymentMethodRepository,
        );

        $handler(new CancelPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));

        return [$payment, $request];
    }

    /**
     * @param array<string, string>|null $config
     */
    private static function paynowMethod(?array $config, string $code = 'PAYNOW'): PaymentMethod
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
        $method->setCode($code);
        $method->setGatewayConfig($gatewayConfig);

        return $method;
    }
}
