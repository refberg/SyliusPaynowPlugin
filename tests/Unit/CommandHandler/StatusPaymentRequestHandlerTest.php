<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\CommandHandler;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowApiException;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowException;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowTransportException;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\PaynowClientInterface;
use Refberg\SyliusPaynowPlugin\Command\StatusPaymentRequest;
use Refberg\SyliusPaynowPlugin\CommandHandler\StatusPaymentRequestHandler;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolver;
use Refberg\SyliusPaynowPlugin\Config\PaynowCredentials;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentSynchronizerInterface;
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
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use Tests\Refberg\SyliusPaynowPlugin\Support\FakePaynow;
use Tests\Refberg\SyliusPaynowPlugin\Support\MemoryLogger;
use Tests\Refberg\SyliusPaynowPlugin\Support\PaymentStateMachine;
use function array_column;
use function array_filter;
use function array_values;
use function in_array;
use function print_r;

final class StatusPaymentRequestHandlerTest extends TestCase
{
    private MemoryLogger $logger;

    /** @var list<string> */
    private array $synchronized = [];

    /** @var array<string, string> */
    private array $checkedWithApiKeys = [];

    /** @var list<array{string, string|null}> request state and payment method code at each save */
    private array $saved = [];

    /** @var list<array{string, string}> Paynow payment ID and API key of each expire request */
    private array $expired = [];

    protected function setUp(): void
    {
        $this->logger = new MemoryLogger();
    }

    public function test_capture_request_of_a_confirmed_payment_is_completed(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1', 'P-2']);

        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'P-1');
        $otherCapture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'P-2');
        $cancelledCapture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_CANCELLED, 'P-1');
        $otherAction = self::request($payment, $method, PaymentRequestInterface::ACTION_REFUND, PaymentRequestInterface::STATE_PROCESSING, 'P-1');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$capture, $otherCapture, $cancelledCapture, $otherAction, $statusRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED]);

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $capture->getState());
        self::assertSame(['redirect_url' => 'https://paywall.sandbox.paynow.pl/P-1', 'payment_id' => 'P-1'], $capture->getResponseData());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $otherCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_CANCELLED, $cancelledCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $otherAction->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
        self::assertSame([
            'payment_state' => PaymentInterface::STATE_NEW,
            'payment_id' => 'P-2',
            'paynow_status' => PaymentStatus::STATUS_NEW,
        ], $statusRequest->getResponseData());
    }

    #[TestWith([PaymentStatus::STATUS_REJECTED])]
    #[TestWith([PaymentStatus::STATUS_ERROR])]
    #[TestWith([PaymentStatus::STATUS_EXPIRED])]
    #[TestWith([PaymentStatus::STATUS_ABANDONED])]
    #[TestWith([PaymentStatus::STATUS_CANCELLED])]
    public function test_capture_request_of_a_failed_payment_is_failed_with_its_response_data_kept(string $paynowStatus): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'P-1');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$capture, $statusRequest], ['P-1' => $paynowStatus]);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $capture->getState());
        self::assertSame(['redirect_url' => 'https://paywall.sandbox.paynow.pl/P-1', 'payment_id' => 'P-1'], $capture->getResponseData());
        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
        self::assertSame($paynowStatus, $statusRequest->getResponseData()['paynow_status']);
    }

    #[TestWith([PaymentStatus::STATUS_NEW])]
    #[TestWith([PaymentStatus::STATUS_PENDING])]
    public function test_capture_request_of_a_payment_in_progress_stays_processing(string $paynowStatus): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'P-1');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$capture, $statusRequest], ['P-1' => $paynowStatus]);

        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $capture->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    public function test_capture_request_left_processing_for_an_already_confirmed_payment_is_completed(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $details = PaymentDetails::of($payment);
        $details->recordStatus('P-1', PaymentStatus::STATUS_CONFIRMED);
        $details->save();
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'P-1');
        $captureWithoutPayment = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, null);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$capture, $captureWithoutPayment, $statusRequest], []);

        self::assertSame([], $this->synchronized);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $capture->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $captureWithoutPayment->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    public function test_only_the_three_newest_open_payments_are_checked(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1', 'P-2', 'P-3', 'P-4', 'P-5']);
        $details = PaymentDetails::of($payment);
        $details->recordStatus('P-4', PaymentStatus::STATUS_EXPIRED);
        $details->save();
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$statusRequest], []);

        self::assertSame(['P-5', 'P-3', 'P-2'], $this->synchronized);
    }

    #[TestWith([PaymentStateApplierInterface::RESULT_COMPLETED, true])]
    #[TestWith([PaymentStateApplierInterface::RESULT_UNCHANGED, false])]
    #[TestWith([PaymentStateApplierInterface::RESULT_WARNING, false])]
    public function test_only_a_completed_payment_restores_the_paid_method(string $result, bool $restored): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1', 'P-2']);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$statusRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED], results: ['P-1' => $result]);

        self::assertSame($restored ? ['P-2', 'P-1', 'P-2', 'P-2'] : ['P-2', 'P-1'], $this->synchronized);
        self::assertSame($restored ? $method : $otherMethod, $payment->getMethod());
        self::assertSame($restored ? [['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'payment_id' => 'P-1']] : [], PaymentDetails::of($payment)->warnings());
        self::assertSame(PaymentStatus::STATUS_CONFIRMED, PaymentDetails::of($payment)->getStatus('P-1'));
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
        if ($restored) {
            self::assertSame('warning', $this->logger->records[0]['level']);
            self::assertSame(['payment_id' => 42, 'paynow_payment_id' => 'P-1', 'switched_to_method' => 'BANK_TRANSFER'], $this->logger->records[0]['context']);
        } else {
            self::assertSame([], $this->logger->records);
        }
    }

    public function test_payment_details_are_read_after_the_payment_is_locked(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, []);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::once())->method('lock')->with($payment)->willReturnCallback(static function (PaymentInterface $locked): void {
            $details = PaymentDetails::of($locked);
            $details->addPayment('P-1', 'order-42-3f2504e04f89', 1500, 'PLN', PaymentStatus::STATUS_NEW);
            $details->save();
        });

        $this->handle($statusRequest, [$statusRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED], locker: $locker);

        self::assertSame(['P-1'], $this->synchronized);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    public function test_each_open_payment_is_checked_with_the_method_that_created_it_and_that_method_is_restored(): void
    {
        $paidMethod = self::paynowMethod();
        $method = self::otherShopMethod();
        $payment = self::payment($method, []);
        $details = PaymentDetails::of($payment);
        $details->addPayment('P-1', 'order-42-aaaaaaaaaaaa', 1500, 'PLN', PaymentStatus::STATUS_NEW, 'PAYNOW');
        $details->addPayment('P-2', 'order-42-bbbbbbbbbbbb', 1500, 'PLN', PaymentStatus::STATUS_NEW, 'PAYNOW2');
        $details->save();
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->expects(self::once())->method('findOneBy')->with(['code' => 'PAYNOW'])->willReturn($paidMethod);

        $this->handle($statusRequest, [$statusRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED], results: ['P-1' => PaymentStateApplierInterface::RESULT_COMPLETED], paymentMethodRepository: $paymentMethodRepository);

        self::assertSame(['P-2' => FakePaynow::OTHER_API_KEY, 'P-1' => FakePaynow::API_KEY], $this->checkedWithApiKeys);
        self::assertSame($paidMethod, $payment->getMethod());
        self::assertSame([[PaymentRequestInterface::STATE_COMPLETED, 'PAYNOW2']], $this->saved);
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'payment_id' => 'P-1']], PaymentDetails::of($payment)->warnings());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    #[TestWith([null, true])]
    #[TestWith(['PAYNOW', false])]
    #[TestWith(['UNKNOWN', true])]
    public function test_payment_without_a_known_creating_method_is_checked_with_the_request_method(?string $methodCode, bool $withRepository): void
    {
        $method = self::otherShopMethod();
        $payment = self::payment($method, []);
        $details = PaymentDetails::of($payment);
        $details->addPayment('P-1', 'order-42-aaaaaaaaaaaa', 1500, 'PLN', PaymentStatus::STATUS_NEW, $methodCode);
        $details->save();
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $paymentMethodRepository = null;
        if ($withRepository) {
            $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
            $paymentMethodRepository->method('findOneBy')->willReturn(null);
        }

        $this->handle($statusRequest, [$statusRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED], results: ['P-1' => PaymentStateApplierInterface::RESULT_COMPLETED], paymentMethodRepository: $paymentMethodRepository);

        self::assertSame(['P-1' => FakePaynow::OTHER_API_KEY], $this->checkedWithApiKeys);
        self::assertSame($method, $payment->getMethod());
    }

    public function test_newest_open_payment_of_an_unconfigured_method_is_skipped_and_the_older_payments_are_checked(): void
    {
        $unconfiguredMethod = self::paynowMethod([PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox']);
        $method = self::otherShopMethod();
        $payment = self::payment($method, []);
        $details = PaymentDetails::of($payment);
        $details->addPayment('P-1', 'order-42-aaaaaaaaaaaa', 1500, 'PLN', PaymentStatus::STATUS_NEW, 'PAYNOW2');
        $details->addPayment('P-2', 'order-42-bbbbbbbbbbbb', 1500, 'PLN', PaymentStatus::STATUS_NEW, 'PAYNOW');
        $details->save();
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->method('findOneBy')->willReturn($unconfiguredMethod);

        $this->handle($statusRequest, [$statusRequest], [], paymentMethodRepository: $paymentMethodRepository);

        self::assertSame(['P-1'], $this->synchronized);
        self::assertSame([[
            'level' => 'warning',
            'message' => 'Skipped Paynow payment status check: the payment method that created the Paynow payment is not usable.',
            'context' => ['payment_id' => 42, 'paynow_payment_id' => 'P-2', 'reason' => 'Payment method "PAYNOW" is missing the Paynow "api_key" setting.'],
        ]], $this->logger->records);
        $this->assertLogHasNoSecrets();
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
        self::assertSame($method, $payment->getMethod());
    }

    public function test_paynow_error_fails_the_status_request_without_touching_capture_requests(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'P-1');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$capture, $statusRequest], ['P-1' => PaymentStatus::STATUS_REJECTED], new PaynowApiException('Reading Paynow payment status failed (HTTP 500).', 500));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame(['error' => 'Reading Paynow payment status failed (HTTP 500).'], $statusRequest->getResponseData());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $capture->getState());
        self::assertSame(PaymentStatus::STATUS_NEW, PaymentDetails::of($payment)->getStatus('P-1'));
        self::assertSame('warning', $this->logger->records[0]['level']);
        self::assertSame('Could not check Paynow payment status.', $this->logger->records[0]['message']);
        self::assertSame(['payment_id' => 42, 'reason' => 'Reading Paynow payment status failed (HTTP 500).'], $this->logger->records[0]['context']);
        $this->assertLogHasNoSecrets();
    }

    #[TestWith([503])]
    #[TestWith([404])]
    public function test_older_paid_payment_restores_the_paid_method_when_reading_the_newest_one_fails(int $httpStatus): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1', 'P-2']);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'P-1');
        $newestCapture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'P-2');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$capture, $newestCapture, $statusRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED], new PaynowApiException('failed', $httpStatus), ['P-1' => PaymentStateApplierInterface::RESULT_COMPLETED]);

        self::assertSame($method, $payment->getMethod());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $capture->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $newestCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame(['error' => 'failed'], $statusRequest->getResponseData());
    }

    /**
     * @param list<string> $expectedChecks
     */
    #[TestWith([new PaynowApiException('P-3 failed', 503), ['P-3', 'P-2', 'P-1'], 'P-3 failed'])]
    #[TestWith([new PaynowTransportException('unreachable'), ['P-3'], 'unreachable'])]
    public function test_only_an_unreachable_paynow_stops_the_check_and_the_first_error_is_reported(PaynowException $exception, array $expectedChecks, string $expectedReason): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1', 'P-2', 'P-3']);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$statusRequest], [], new PaynowApiException('older failed', 404), ['P-3' => $exception]);

        self::assertSame($expectedChecks, $this->synchronized);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame(['error' => $expectedReason], $statusRequest->getResponseData());
        self::assertSame([[
            'level' => 'warning',
            'message' => 'Could not check Paynow payment status.',
            'context' => ['payment_id' => 42, 'reason' => $expectedReason],
        ]], $this->logger->records);
        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
    }

    public function test_paid_method_is_restored_when_reading_an_older_payment_fails(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1', 'P-2']);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$statusRequest], ['P-2' => PaymentStatus::STATUS_CONFIRMED], new PaynowApiException('Reading Paynow payment status failed (HTTP 500).', 500), ['P-2' => PaymentStateApplierInterface::RESULT_COMPLETED]);

        self::assertSame($method, $payment->getMethod());
        self::assertSame([[PaymentRequestInterface::STATE_FAILED, 'BANK_TRANSFER']], $this->saved);
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'payment_id' => 'P-2']], PaymentDetails::of($payment)->warnings());
    }

    public function test_method_without_api_key_fails_the_status_request_without_checking_payments(): void
    {
        $method = self::paynowMethod([
            PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox',
            PaynowGateway::CONFIG_SIGNATURE_KEY => FakePaynow::SIGNATURE_KEY,
        ]);
        $payment = self::payment($method, ['P-1']);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'P-1');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$capture, $statusRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED]);

        self::assertSame([], $this->synchronized);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame(['error' => 'Payment method "PAYNOW" is missing the Paynow "api_key" setting.'], $statusRequest->getResponseData());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $capture->getState());
        self::assertSame('Could not check Paynow payment status.', $this->logger->records[0]['message']);
        $this->assertLogHasNoSecrets();
    }

    public function test_status_is_checked_without_a_payment_request_repository(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'P-1');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, null, ['P-1' => PaymentStatus::STATUS_CONFIRMED]);

        self::assertSame(['P-1'], $this->synchronized);
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $capture->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    #[TestWith([PaymentStateApplierInterface::RESULT_COMPLETED, true])]
    #[TestWith([PaymentStateApplierInterface::RESULT_UNCHANGED, false])]
    #[TestWith([PaymentStateApplierInterface::RESULT_WARNING, false])]
    public function test_only_a_completed_payment_expires_the_other_open_payments(string $result, bool $expired): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1', 'P-2']);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$statusRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED], results: ['P-1' => $result]);

        self::assertSame($expired ? [['P-2', FakePaynow::API_KEY]] : [], $this->expired);
        self::assertSame($expired ? PaymentStatus::STATUS_EXPIRED : PaymentStatus::STATUS_NEW, PaymentDetails::of($payment)->getStatus('P-2'));
    }

    public function test_other_payment_closed_in_paynow_is_not_expired(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1', 'P-2', 'P-3', 'P-4']);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$statusRequest], ['P-4' => PaymentStatus::STATUS_CONFIRMED, 'P-1' => PaymentStatus::STATUS_ABANDONED], results: ['P-4' => PaymentStateApplierInterface::RESULT_COMPLETED]);

        self::assertSame([['P-3', FakePaynow::API_KEY], ['P-2', FakePaynow::API_KEY]], $this->expired);
        self::assertSame(PaymentStatus::STATUS_ABANDONED, PaymentDetails::of($payment)->getStatus('P-1'));
    }

    public function test_other_open_payments_are_expired_when_reading_one_of_them_fails(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1', 'P-2', 'P-3']);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$statusRequest], ['P-3' => PaymentStatus::STATUS_CONFIRMED], new PaynowApiException('Reading Paynow payment status failed (HTTP 500).', 500), ['P-3' => PaymentStateApplierInterface::RESULT_COMPLETED, 'P-1' => PaymentStateApplierInterface::RESULT_UNCHANGED]);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame([['P-1', FakePaynow::API_KEY]], $this->expired);
        self::assertCount(2, $this->logger->records);
        self::assertSame('Could not check Paynow payment status.', $this->logger->records[0]['message']);
        self::assertSame('error', $this->logger->records[1]['level']);
        self::assertSame(['payment_id' => 42, 'paynow_payment_id' => 'P-2', 'reason' => 'Reading Paynow payment status failed (HTTP 500).'], $this->logger->records[1]['context']);
        $this->assertLogHasNoSecrets();
    }

    #[TestWith([null, FakePaynow::OTHER_API_KEY])]
    #[TestWith(['PAYNOW', FakePaynow::API_KEY])]
    public function test_other_open_payment_is_expired_with_the_method_that_created_it_or_the_request_method(?string $methodCode, string $apiKey): void
    {
        $method = self::otherShopMethod();
        $payment = self::payment($method, []);
        $details = PaymentDetails::of($payment);
        $details->addPayment('P-1', 'order-42-aaaaaaaaaaaa', 1500, 'PLN', PaymentStatus::STATUS_NEW, 'PAYNOW2');
        $details->addPayment('P-2', 'order-42-bbbbbbbbbbbb', 1500, 'PLN', PaymentStatus::STATUS_NEW, $methodCode);
        $details->save();
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->method('findOneBy')->willReturn(self::paynowMethod());

        $this->handle($statusRequest, [$statusRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED], results: ['P-1' => PaymentStateApplierInterface::RESULT_COMPLETED], paymentMethodRepository: $paymentMethodRepository);

        self::assertSame([['P-2', $apiKey]], $this->expired);
    }

    /**
     * @param list<PaymentRequestInterface>|null $requests null runs the handler without a payment request repository
     * @param array<string, string> $paynowStatuses
     * @param array<string, string|PaynowException> $results
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     */
    private function handle(
        PaymentRequestInterface $statusRequest,
        ?array $requests,
        array $paynowStatuses,
        ?PaynowException $exception = null,
        array $results = [],
        ?PaymentLockerInterface $locker = null,
        ?PaymentMethodRepositoryInterface $paymentMethodRepository = null,
    ): void {
        $paymentRequestProvider = self::createStub(PaymentRequestProviderInterface::class);
        $paymentRequestProvider->method('provide')->willReturn($statusRequest);

        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(function (PaymentInterface $synchronized, string $paymentId, PaynowCredentials $credentials) use ($paynowStatuses, $exception, $results): string {
            $this->synchronized[] = $paymentId;
            $result = $results[$paymentId] ?? $exception ?? PaymentStateApplierInterface::RESULT_UNCHANGED;
            if ($result instanceof PaynowException) {
                throw $result;
            }

            $this->checkedWithApiKeys[$paymentId] = $credentials->apiKey;
            $details = PaymentDetails::of($synchronized);
            $expired = in_array($paymentId, array_column($this->expired, 0), true);
            $details->recordStatus($paymentId, $expired ? PaymentStatus::STATUS_EXPIRED : $paynowStatuses[$paymentId] ?? PaymentStatus::STATUS_NEW);
            $details->save();

            return $result;
        });

        $paymentRequestRepository = null;
        if (null !== $requests) {
            $paymentRequestRepository = self::createStub(PaymentRequestRepositoryInterface::class);
            $paymentRequestRepository->method('findByPaymentIdAndStates')->willReturnCallback(
                static fn (mixed $paymentId, array $states): array => array_values(array_filter($requests, static fn (PaymentRequestInterface $request): bool => in_array($request->getState(), $states, true))),
            );
            $paymentRequestRepository->method('add')->willReturnCallback(function (PaymentRequestInterface $request): void {
                $this->saved[] = [$request->getState(), $request->getPayment()->getMethod()?->getCode()];
            });
        }

        $handler = new StatusPaymentRequestHandler(
            $paymentRequestProvider,
            new CredentialsResolver(),
            $synchronizer,
            $this->client(),
            $locker ?? self::createStub(PaymentLockerInterface::class),
            new PaymentStateMachine(),
            $this->logger,
            $paymentRequestRepository,
            $paymentMethodRepository,
        );

        $handler(new StatusPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));
    }

    private function client(): PaynowClientInterface
    {
        $client = self::createStub(PaynowClientInterface::class);
        $client->method('expirePayment')->willReturnCallback(function (PaynowCredentials $credentials, string $paymentId): void {
            $this->expired[] = [$paymentId, $credentials->apiKey];
        });

        return $client;
    }

    private function assertLogHasNoSecrets(): void
    {
        $log = print_r($this->logger->records, true);
        self::assertStringNotContainsString(FakePaynow::API_KEY, $log);
        self::assertStringNotContainsString(FakePaynow::SIGNATURE_KEY, $log);
    }

    /**
     * @param array<string, string>|null $config
     */
    private static function paynowMethod(?array $config = null, string $code = 'PAYNOW'): PaymentMethod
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

    private static function otherShopMethod(): PaymentMethod
    {
        return self::paynowMethod([
            PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox',
            PaynowGateway::CONFIG_API_KEY => FakePaynow::OTHER_API_KEY,
            PaynowGateway::CONFIG_SIGNATURE_KEY => FakePaynow::OTHER_SIGNATURE_KEY,
        ], 'PAYNOW2');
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
            $details->addPayment($paymentId, 'order-42-3f2504e04f89', 1500, 'PLN', PaymentStatus::STATUS_NEW);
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
}
