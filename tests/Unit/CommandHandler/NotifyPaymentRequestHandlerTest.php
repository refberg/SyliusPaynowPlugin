<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\CommandHandler;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowApiException;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowException;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowTransportException;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Command\NotifyPaymentRequest;
use Refberg\SyliusPaynowPlugin\CommandHandler\NotifyPaymentRequestHandler;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolver;
use Refberg\SyliusPaynowPlugin\Notification\NotificationParser;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentSynchronizerInterface;
use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifier;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use Tests\Refberg\SyliusPaynowPlugin\Support\FakePaynow;
use Tests\Refberg\SyliusPaynowPlugin\Support\MemoryLogger;
use Tests\Refberg\SyliusPaynowPlugin\Support\PaymentStateMachine;
use function array_filter;
use function array_values;
use function base64_encode;
use function hash_hmac;
use function in_array;
use function json_encode;
use function print_r;
use const JSON_THROW_ON_ERROR;

final class NotifyPaymentRequestHandlerTest extends TestCase
{
    private const EXTERNAL_ID = 'order-42-3f2504e04f89';

    private MemoryLogger $logger;

    /** @var list<array{string, string|null}> */
    private array $synchronized = [];

    protected function setUp(): void
    {
        $this->logger = new MemoryLogger();
    }

    public function test_confirmed_notification_completes_the_capture_request_of_that_paynow_payment(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1', 'P-2']);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'P-1');
        $otherCapture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'P-2');
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');

        $this->handle($notifyRequest, [$capture, $otherCapture, $notifyRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED, 'P-2' => PaymentStatus::STATUS_REJECTED]);

        self::assertSame([['P-1', self::EXTERNAL_ID]], $this->synchronized);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $capture->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $otherCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notifyRequest->getState());
        self::assertSame([
            'payment_id' => 'P-1',
            'result' => PaymentStateApplierInterface::RESULT_COMPLETED,
            'payment_state' => PaymentInterface::STATE_NEW,
        ], $notifyRequest->getResponseData());
    }

    public function test_duplicate_notification_gives_the_same_result(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $first = self::notifyRequest($payment, $method, 'P-1');
        $second = self::notifyRequest($payment, $method, 'P-1');

        $this->handle($first, [$first], ['P-1' => PaymentStatus::STATUS_CONFIRMED]);
        $this->handle($second, [$second], ['P-1' => PaymentStatus::STATUS_CONFIRMED]);

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $second->getState());
        self::assertSame(PaymentStateApplierInterface::RESULT_UNCHANGED, $second->getResponseData()['result']);
        self::assertSame($first->getResponseData()['payment_state'], $second->getResponseData()['payment_state']);
        self::assertSame(PaymentStatus::STATUS_CONFIRMED, PaymentDetails::of($payment)->getStatus('P-1'));
    }

    public function test_notification_with_an_invalid_signature_fails_without_reading_the_payment(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1', 'F69sbjUxBX4eFjfUal/Y9XGREbfaRjh/zdq9j4MWeHM=');

        $this->handle($notifyRequest, [$notifyRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED]);

        self::assertSame([], $this->synchronized);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $notifyRequest->getState());
        self::assertSame(['error' => 'Invalid notification signature or body.'], $notifyRequest->getResponseData());
        self::assertSame('warning', $this->logger->records[0]['level']);
        self::assertSame('Rejected Paynow notification with an invalid signature or body.', $this->logger->records[0]['message']);
        self::assertSame(['payment_id' => 42], $this->logger->records[0]['context']);
        $this->assertLogHasNoSecrets();
    }

    public function test_notification_of_an_unknown_paynow_payment_fails_without_reading_it(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $notifyRequest = self::notifyRequest($payment, $method, 'P-9');

        $this->handle($notifyRequest, [$notifyRequest], ['P-9' => PaymentStatus::STATUS_CONFIRMED]);

        self::assertSame([], $this->synchronized);
        self::assertSame(PaymentStatus::STATUS_NEW, PaymentDetails::of($payment)->getStatus('P-1'));
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $notifyRequest->getState());
        self::assertSame(['error' => 'Paynow payment is not linked to this payment.'], $notifyRequest->getResponseData());
        self::assertSame('critical', $this->logger->records[0]['level']);
        self::assertSame(['payment_id' => 42, 'paynow_payment_id' => 'P-9', 'external_id' => self::EXTERNAL_ID], $this->logger->records[0]['context']);
        $this->assertLogHasNoSecrets();
    }

    #[TestWith([500])]
    #[TestWith([429])]
    #[TestWith([401])]
    #[TestWith([403])]
    public function test_transient_or_authentication_api_error_is_rethrown_so_paynow_retries(int $httpStatus): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');
        $exception = new PaynowApiException('Reading Paynow payment status failed.', $httpStatus);

        try {
            $this->handle($notifyRequest, [$notifyRequest], [], $exception);
            self::fail('The API error was not rethrown.');
        } catch (PaynowApiException $thrown) {
            self::assertSame($exception, $thrown);
        }

        self::assertSame(PaymentRequestInterface::STATE_NEW, $notifyRequest->getState());
    }

    public function test_transport_error_is_rethrown_so_paynow_retries(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');
        $exception = new PaynowTransportException('Paynow API is unreachable.');

        try {
            $this->handle($notifyRequest, [$notifyRequest], [], $exception);
            self::fail('The transport error was not rethrown.');
        } catch (PaynowTransportException $thrown) {
            self::assertSame($exception, $thrown);
        }

        self::assertSame(PaymentRequestInterface::STATE_NEW, $notifyRequest->getState());
    }

    public function test_payment_details_are_read_after_the_payment_is_locked(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, []);
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::once())->method('lock')->with($payment)->willReturnCallback(static function (PaymentInterface $locked): void {
            $details = PaymentDetails::of($locked);
            $details->addPayment('P-1', self::EXTERNAL_ID, 1500, 'PLN', PaymentStatus::STATUS_NEW);
            $details->save();
        });

        $this->handle($notifyRequest, [$notifyRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED], locker: $locker);

        self::assertSame([['P-1', self::EXTERNAL_ID]], $this->synchronized);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notifyRequest->getState());
    }

    #[TestWith([PaymentStateApplierInterface::RESULT_COMPLETED, true])]
    #[TestWith([PaymentStateApplierInterface::RESULT_UNCHANGED, false])]
    #[TestWith([PaymentStateApplierInterface::RESULT_WARNING, false])]
    public function test_only_a_completed_payment_restores_the_paid_method(string $result, bool $restored): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');

        $this->handle($notifyRequest, [$notifyRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED], result: $result);

        self::assertSame($restored ? $method : $otherMethod, $payment->getMethod());
        self::assertSame($restored ? [['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'payment_id' => 'P-1']] : [], PaymentDetails::of($payment)->warnings());
        self::assertSame(PaymentStatus::STATUS_CONFIRMED, PaymentDetails::of($payment)->getStatus('P-1'));
        self::assertSame($result, $notifyRequest->getResponseData()['result']);
        if ($restored) {
            self::assertSame('warning', $this->logger->records[0]['level']);
            self::assertSame(['payment_id' => 42, 'paynow_payment_id' => 'P-1', 'switched_to_method' => 'BANK_TRANSFER'], $this->logger->records[0]['context']);
        } else {
            self::assertSame([], $this->logger->records);
        }
    }

    #[TestWith([404])]
    #[TestWith([400])]
    public function test_other_api_error_fails_the_notify_request(int $httpStatus): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'P-1');
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');

        $this->handle($notifyRequest, [$capture, $notifyRequest], [], new PaynowApiException('Reading Paynow payment status failed.', $httpStatus));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $notifyRequest->getState());
        self::assertSame(['error' => 'Reading Paynow payment status failed.'], $notifyRequest->getResponseData());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $capture->getState());
    }

    public function test_method_without_api_key_fails_the_notify_request(): void
    {
        $method = self::paynowMethod([
            PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox',
            PaynowGateway::CONFIG_SIGNATURE_KEY => FakePaynow::SIGNATURE_KEY,
        ]);
        $payment = self::payment($method, ['P-1']);
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');

        $this->handle($notifyRequest, [$notifyRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED]);

        self::assertSame([], $this->synchronized);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $notifyRequest->getState());
        self::assertSame(['error' => 'Payment method "PAYNOW" is missing the Paynow "api_key" setting.'], $notifyRequest->getResponseData());
    }

    public function test_notification_is_handled_without_a_payment_request_repository(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'P-1');
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');

        $this->handle($notifyRequest, null, ['P-1' => PaymentStatus::STATUS_CONFIRMED]);

        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $capture->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notifyRequest->getState());
    }

    /**
     * @param list<PaymentRequestInterface>|null $requests null runs the handler without a payment request repository
     * @param array<string, string> $paynowStatuses
     */
    private function handle(PaymentRequestInterface $notifyRequest, ?array $requests, array $paynowStatuses, ?PaynowException $exception = null, ?PaymentLockerInterface $locker = null, ?string $result = null): void
    {
        $paymentRequestProvider = self::createStub(PaymentRequestProviderInterface::class);
        $paymentRequestProvider->method('provide')->willReturn($notifyRequest);

        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(function (PaymentInterface $synchronized, string $paymentId, mixed $credentials, ?string $externalId) use ($paynowStatuses, $exception, $result): string {
            if ($exception instanceof PaynowException) {
                throw $exception;
            }

            $this->synchronized[] = [$paymentId, $externalId];
            $details = PaymentDetails::of($synchronized);
            $status = $paynowStatuses[$paymentId] ?? PaymentStatus::STATUS_NEW;
            $changed = $details->getStatus($paymentId) !== $status;
            $details->recordStatus($paymentId, $status);
            $details->save();

            return $result ?? ($changed && PaymentStatus::STATUS_CONFIRMED === $status ? PaymentStateApplierInterface::RESULT_COMPLETED : PaymentStateApplierInterface::RESULT_UNCHANGED);
        });

        $paymentRequestRepository = null;
        if (null !== $requests) {
            $paymentRequestRepository = self::createStub(PaymentRequestRepositoryInterface::class);
            $paymentRequestRepository->method('findByPaymentIdAndStates')->willReturnCallback(
                static fn (mixed $paymentId, array $states): array => array_values(array_filter($requests, static fn (PaymentRequestInterface $request): bool => in_array($request->getState(), $states, true))),
            );
        }

        $handler = new NotifyPaymentRequestHandler(
            $paymentRequestProvider,
            new CredentialsResolver(),
            new NotificationParser(new SignatureVerifier()),
            $synchronizer,
            $locker ?? self::createStub(PaymentLockerInterface::class),
            new PaymentStateMachine(),
            $this->logger,
            $paymentRequestRepository,
        );

        $handler(new NotifyPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));
    }

    private function assertLogHasNoSecrets(): void
    {
        $log = print_r($this->logger->records, true);
        self::assertStringNotContainsString(FakePaynow::API_KEY, $log);
        self::assertStringNotContainsString(FakePaynow::SIGNATURE_KEY, $log);
        self::assertStringNotContainsString('F69sbjUxBX4eFjfUal', $log);
    }

    /**
     * @param array<string, string>|null $config
     */
    private static function paynowMethod(?array $config = null): PaymentMethod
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

    /**
     * @param list<string> $paymentIds
     */
    private static function payment(PaymentMethod $method, array $paymentIds): Payment
    {
        $payment = new class() extends Payment {
            public function getId(): int
            {
                return 42;
            }
        };
        $payment->setMethod($method);
        $payment->setAmount(1500);
        $payment->setCurrencyCode('PLN');
        $payment->setState(PaymentInterface::STATE_NEW);
        $details = PaymentDetails::of($payment);
        foreach ($paymentIds as $paymentId) {
            $details->addPayment($paymentId, self::EXTERNAL_ID, 1500, 'PLN', PaymentStatus::STATUS_NEW);
        }
        $details->save();

        return $payment;
    }

    private static function request(PaymentInterface $payment, PaymentMethod $method, string $action, string $state, ?string $paymentId): PaymentRequestInterface
    {
        $request = new PaymentRequest($payment, $method);
        $request->setAction($action);
        $request->setState($state);
        if (null !== $paymentId) {
            $request->setResponseData(['redirect_url' => 'https://paywall.sandbox.paynow.pl/' . $paymentId, 'payment_id' => $paymentId]);
        }

        return $request;
    }

    private static function notifyRequest(PaymentInterface $payment, PaymentMethod $method, string $paymentId, ?string $signature = null): PaymentRequestInterface
    {
        $body = json_encode(['paymentId' => $paymentId, 'externalId' => self::EXTERNAL_ID, 'status' => PaymentStatus::STATUS_CONFIRMED, 'modifiedAt' => '2026-11-22T10:00:00'], JSON_THROW_ON_ERROR);
        $request = self::request($payment, $method, PaymentRequestInterface::ACTION_NOTIFY, PaymentRequestInterface::STATE_NEW, null);
        $request->setPayload(['http_request' => [
            'content' => $body,
            'headers' => ['signature' => [$signature ?? base64_encode(hash_hmac('sha256', $body, FakePaynow::SIGNATURE_KEY, true))]],
        ]]);

        return $request;
    }
}
