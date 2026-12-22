<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\CommandHandler;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowApiException;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowException;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowTransportException;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\Model\RefundStatus;
use Refberg\SyliusPaynowPlugin\Api\PaynowClientInterface;
use Refberg\SyliusPaynowPlugin\Command\NotifyPaymentRequest;
use Refberg\SyliusPaynowPlugin\CommandHandler\NotifyPaymentRequestHandler;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolver;
use Refberg\SyliusPaynowPlugin\Config\PaynowCredentials;
use Refberg\SyliusPaynowPlugin\Notification\NotificationParser;
use Refberg\SyliusPaynowPlugin\Order\PaymentValidator;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentStateApplier;
use Refberg\SyliusPaynowPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentSynchronizer;
use Refberg\SyliusPaynowPlugin\Payment\PaymentSynchronizerInterface;
use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifier;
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

    /** @var list<array{string, string|null}> request state and payment method code at each save */
    private array $saved = [];

    /** @var list<array{string, string}> Paynow payment ID and API key of each expire request */
    private array $expired = [];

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
        $details = PaymentDetails::of($payment);
        $details->recordStatus('P-2', PaymentStatus::STATUS_REJECTED);
        $details->save();
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');

        $this->handle($notifyRequest, [$capture, $otherCapture, $notifyRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED, 'P-2' => PaymentStatus::STATUS_REJECTED]);

        self::assertSame([['P-1', self::EXTERNAL_ID], ['P-2', null], ['P-2', null]], $this->synchronized);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $capture->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $otherCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notifyRequest->getState());
        self::assertSame([
            'type' => 'payment',
            'payment_id' => 'P-1',
            'result' => PaymentStateApplierInterface::RESULT_COMPLETED,
            'payment_state' => PaymentInterface::STATE_NEW,
        ], $notifyRequest->getResponseData());
        self::assertSame([], PaymentDetails::of($payment)->warnings());
        self::assertSame([], $this->logger->records);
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

    public function test_payment_not_found_in_the_api_is_logged_and_rethrown_so_paynow_retries(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 'P-1');
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');
        $exception = new PaynowApiException('Reading Paynow payment status failed (HTTP 404: NOT_FOUND).', 404, 'NOT_FOUND');

        try {
            $this->handle($notifyRequest, [$capture, $notifyRequest], [], $exception);
            self::fail('The API error was not rethrown.');
        } catch (PaynowApiException $thrown) {
            self::assertSame($exception, $thrown);
        }

        self::assertSame(PaymentRequestInterface::STATE_NEW, $notifyRequest->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $capture->getState());
        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
        self::assertSame(PaymentStatus::STATUS_NEW, PaymentDetails::of($payment)->getStatus('P-1'));
        self::assertCount(1, $this->logger->records);
        self::assertSame('warning', $this->logger->records[0]['level']);
        self::assertSame(['payment_id' => 42, 'paynow_payment_id' => 'P-1'], $this->logger->records[0]['context']);
        $this->assertLogHasNoSecrets();
    }

    #[TestWith([400])]
    #[TestWith([409])]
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

    public function test_refund_notification_records_the_refund_status_read_from_the_api(): void
    {
        $method = self::paynowMethod();
        $payment = self::refundedPayment($method);
        $notifyRequest = self::refundNotifyRequest($payment, $method, 'R-1', RefundStatus::STATUS_SUCCESSFUL);
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::once())->method('getRefundStatus')->with(self::anything(), 'R-1')->willReturn(new RefundStatus('R-1', RefundStatus::STATUS_SUCCESSFUL));

        $this->handle($notifyRequest, [$notifyRequest], [], client: $client);

        self::assertSame([], $this->synchronized);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notifyRequest->getState());
        self::assertSame(['type' => 'refund', 'refund_id' => 'R-1', 'refund_status' => 'SUCCESSFUL'], $notifyRequest->getResponseData());
        self::assertSame(RefundStatus::STATUS_SUCCESSFUL, PaymentDetails::of($payment)->getRefundStatus('R-1'));
        self::assertSame(PaymentInterface::STATE_REFUNDED, $payment->getState());
        self::assertSame([], $this->logger->records);
    }

    public function test_refund_notification_of_a_refund_not_recorded_on_the_payment_is_retried_without_reading_it(): void
    {
        $method = self::paynowMethod();
        $payment = self::refundedPayment($method);
        $notifyRequest = self::refundNotifyRequest($payment, $method, 'R-9', RefundStatus::STATUS_SUCCESSFUL);
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::never())->method('getRefundStatus');

        try {
            $this->handle($notifyRequest, [$notifyRequest], [], client: $client);
            self::fail('The notification was not retried.');
        } catch (PaynowApiException $exception) {
            self::assertSame(503, $exception->getHttpStatusCode());
            self::assertSame('Paynow refund is not recorded on this payment yet.', $exception->getMessage());
        }

        self::assertSame(PaymentRequestInterface::STATE_NEW, $notifyRequest->getState());
        self::assertSame(RefundStatus::STATUS_PENDING, PaymentDetails::of($payment)->getRefundStatus('R-1'));
        self::assertFalse(PaymentDetails::of($payment)->hasRefund('R-9'));
        self::assertSame('warning', $this->logger->records[0]['level']);
        self::assertSame('Paynow refund notification is for a refund not recorded on this payment; the notification will be retried. If a refund request for this payment failed (timeout, HTTP 5xx), check the refund in the Paynow panel.', $this->logger->records[0]['message']);
        self::assertSame(['payment_id' => 42, 'paynow_refund_id' => 'R-9'], $this->logger->records[0]['context']);
    }

    #[TestWith([RefundStatus::STATUS_FAILED])]
    #[TestWith([RefundStatus::STATUS_CANCELLED])]
    public function test_unsuccessful_refund_is_logged_once_as_an_error_for_a_manual_refund(string $status): void
    {
        $method = self::paynowMethod();
        $payment = self::refundedPayment($method);
        $first = self::refundNotifyRequest($payment, $method, 'R-1', $status);
        $second = self::refundNotifyRequest($payment, $method, 'R-1', $status);
        $client = self::createStub(PaynowClientInterface::class);
        $client->method('getRefundStatus')->willReturn(new RefundStatus('R-1', $status));

        $this->handle($first, [$first], [], client: $client);
        $this->handle($second, [$second], [], client: $client);

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $second->getState());
        self::assertSame($first->getResponseData(), $second->getResponseData());
        self::assertSame($status, PaymentDetails::of($payment)->getRefundStatus('R-1'));
        self::assertSame(PaymentInterface::STATE_REFUNDED, $payment->getState());
        self::assertCount(1, $this->logger->records);
        self::assertSame('error', $this->logger->records[0]['level']);
        self::assertSame('Paynow refund failed or was cancelled; refund the payment manually in the Paynow panel.', $this->logger->records[0]['message']);
        self::assertSame(['payment_id' => 42, 'paynow_refund_id' => 'R-1', 'status' => $status], $this->logger->records[0]['context']);
        $this->assertLogHasNoSecrets();
    }

    #[TestWith([RefundStatus::STATUS_SUCCESSFUL, RefundStatus::STATUS_PENDING])]
    #[TestWith([RefundStatus::STATUS_FAILED, RefundStatus::STATUS_NEW])]
    public function test_final_refund_status_not_yet_shown_by_the_api_is_retried_without_changes(string $notifiedStatus, string $apiStatus): void
    {
        $method = self::paynowMethod();
        $payment = self::refundedPayment($method);
        $notifyRequest = self::refundNotifyRequest($payment, $method, 'R-1', $notifiedStatus);
        $client = self::createStub(PaynowClientInterface::class);
        $client->method('getRefundStatus')->willReturn(new RefundStatus('R-1', $apiStatus));

        try {
            $this->handle($notifyRequest, [$notifyRequest], [], client: $client);
            self::fail('The notification was not retried.');
        } catch (PaynowApiException $exception) {
            self::assertSame(503, $exception->getHttpStatusCode());
            self::assertSame('Paynow API does not show the notified final refund status yet.', $exception->getMessage());
        }

        self::assertSame(PaymentRequestInterface::STATE_NEW, $notifyRequest->getState());
        self::assertSame(RefundStatus::STATUS_PENDING, PaymentDetails::of($payment)->getRefundStatus('R-1'));
        self::assertSame('warning', $this->logger->records[0]['level']);
        self::assertSame(['payment_id' => 42, 'paynow_refund_id' => 'R-1', 'notified_status' => $notifiedStatus, 'api_status' => $apiStatus], $this->logger->records[0]['context']);
    }

    public function test_refund_notification_without_a_final_status_records_the_api_status(): void
    {
        $method = self::paynowMethod();
        $payment = self::refundedPayment($method);
        $notifyRequest = self::refundNotifyRequest($payment, $method, 'R-1', null);
        $client = self::createStub(PaynowClientInterface::class);
        $client->method('getRefundStatus')->willReturn(new RefundStatus('R-1', RefundStatus::STATUS_NEW));

        $this->handle($notifyRequest, [$notifyRequest], [], client: $client);

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notifyRequest->getState());
        self::assertSame(RefundStatus::STATUS_NEW, PaymentDetails::of($payment)->getRefundStatus('R-1'));
    }

    #[TestWith([500])]
    #[TestWith([401])]
    #[TestWith([403])]
    public function test_transient_or_authentication_error_reading_the_refund_is_rethrown(int $httpStatus): void
    {
        $method = self::paynowMethod();
        $payment = self::refundedPayment($method);
        $notifyRequest = self::refundNotifyRequest($payment, $method, 'R-1', RefundStatus::STATUS_SUCCESSFUL);
        $exception = new PaynowApiException('Reading Paynow refund status failed.', $httpStatus);
        $client = self::createStub(PaynowClientInterface::class);
        $client->method('getRefundStatus')->willThrowException($exception);

        try {
            $this->handle($notifyRequest, [$notifyRequest], [], client: $client);
            self::fail('The API error was not rethrown.');
        } catch (PaynowApiException $thrown) {
            self::assertSame($exception, $thrown);
        }

        self::assertSame(PaymentRequestInterface::STATE_NEW, $notifyRequest->getState());
        self::assertSame(RefundStatus::STATUS_PENDING, PaymentDetails::of($payment)->getRefundStatus('R-1'));
    }

    public function test_transport_error_reading_the_refund_is_rethrown(): void
    {
        $method = self::paynowMethod();
        $payment = self::refundedPayment($method);
        $notifyRequest = self::refundNotifyRequest($payment, $method, 'R-1', RefundStatus::STATUS_SUCCESSFUL);
        $exception = new PaynowTransportException('Could not reach Paynow API.');
        $client = self::createStub(PaynowClientInterface::class);
        $client->method('getRefundStatus')->willThrowException($exception);

        try {
            $this->handle($notifyRequest, [$notifyRequest], [], client: $client);
            self::fail('The transport error was not rethrown.');
        } catch (PaynowTransportException $thrown) {
            self::assertSame($exception, $thrown);
        }

        self::assertSame(PaymentRequestInterface::STATE_NEW, $notifyRequest->getState());
    }

    public function test_refund_not_found_in_the_api_is_logged_and_rethrown_so_paynow_retries(): void
    {
        $method = self::paynowMethod();
        $payment = self::refundedPayment($method);
        $notifyRequest = self::refundNotifyRequest($payment, $method, 'R-1', RefundStatus::STATUS_SUCCESSFUL);
        $exception = new PaynowApiException('Reading Paynow refund status failed (HTTP 404: NOT_FOUND).', 404, 'NOT_FOUND');
        $client = self::createStub(PaynowClientInterface::class);
        $client->method('getRefundStatus')->willThrowException($exception);

        try {
            $this->handle($notifyRequest, [$notifyRequest], [], client: $client);
            self::fail('The API error was not rethrown.');
        } catch (PaynowApiException $thrown) {
            self::assertSame($exception, $thrown);
        }

        self::assertSame(PaymentRequestInterface::STATE_NEW, $notifyRequest->getState());
        self::assertSame(RefundStatus::STATUS_PENDING, PaymentDetails::of($payment)->getRefundStatus('R-1'));
        self::assertCount(1, $this->logger->records);
        self::assertSame('warning', $this->logger->records[0]['level']);
        self::assertSame(['payment_id' => 42, 'paynow_refund_id' => 'R-1'], $this->logger->records[0]['context']);
        $this->assertLogHasNoSecrets();
    }

    #[TestWith([400])]
    #[TestWith([409])]
    public function test_other_api_error_reading_the_refund_fails_the_notify_request(int $httpStatus): void
    {
        $method = self::paynowMethod();
        $payment = self::refundedPayment($method);
        $notifyRequest = self::refundNotifyRequest($payment, $method, 'R-1', RefundStatus::STATUS_SUCCESSFUL);
        $client = self::createStub(PaynowClientInterface::class);
        $client->method('getRefundStatus')->willThrowException(new PaynowApiException('Reading Paynow refund status failed.', $httpStatus));

        $this->handle($notifyRequest, [$notifyRequest], [], client: $client);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $notifyRequest->getState());
        self::assertSame(['error' => 'Reading Paynow refund status failed.'], $notifyRequest->getResponseData());
        self::assertSame(RefundStatus::STATUS_PENDING, PaymentDetails::of($payment)->getRefundStatus('R-1'));
        self::assertSame([], $this->logger->records);
    }

    public function test_completed_payment_without_a_method_gets_the_paid_method(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $payment->setMethod(null);
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');

        $this->handle($notifyRequest, [$notifyRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED]);

        self::assertSame($method, $payment->getMethod());
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'payment_id' => 'P-1']], PaymentDetails::of($payment)->warnings());
        self::assertSame(['payment_id' => 42, 'paynow_payment_id' => 'P-1', 'switched_to_method' => null], $this->logger->records[0]['context']);
    }

    public function test_payment_notified_at_the_url_of_another_method_keeps_the_method_that_created_it(): void
    {
        $method = self::paynowMethod();
        $paidMethod = self::paynowMethod(code: 'PAYNOW2');
        $payment = self::payment($paidMethod, ['P-1'], 'PAYNOW2');
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');
        $paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->expects(self::once())->method('findOneBy')->with(['code' => 'PAYNOW2'])->willReturn($paidMethod);

        $this->handle($notifyRequest, [$notifyRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED], paymentMethodRepository: $paymentMethodRepository);

        self::assertSame($paidMethod, $payment->getMethod());
        self::assertSame([], $this->saved);
        self::assertSame([], PaymentDetails::of($payment)->warnings());
        self::assertSame([], $this->logger->records);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notifyRequest->getState());
    }

    public function test_payment_switched_to_the_method_of_the_notification_url_gets_back_the_method_that_created_it(): void
    {
        $method = self::paynowMethod();
        $paidMethod = self::paynowMethod(code: 'PAYNOW2');
        $payment = self::payment($method, ['P-1'], 'PAYNOW2');
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');
        $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->method('findOneBy')->willReturn($paidMethod);

        $this->handle($notifyRequest, [$notifyRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED], paymentMethodRepository: $paymentMethodRepository);

        self::assertSame($paidMethod, $payment->getMethod());
        self::assertSame([[PaymentRequestInterface::STATE_COMPLETED, 'PAYNOW']], $this->saved);
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'payment_id' => 'P-1']], PaymentDetails::of($payment)->warnings());
        self::assertSame('warning', $this->logger->records[0]['level']);
        self::assertSame(['payment_id' => 42, 'paynow_payment_id' => 'P-1', 'switched_to_method' => 'PAYNOW'], $this->logger->records[0]['context']);
    }

    #[TestWith([null, true])]
    #[TestWith(['PAYNOW2', false])]
    #[TestWith(['UNKNOWN', true])]
    public function test_payment_without_a_known_creating_method_gets_the_method_of_the_notification_url(?string $methodCode, bool $withRepositories): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1'], $methodCode);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');
        $paymentMethodRepository = null;
        if ($withRepositories) {
            $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
            $paymentMethodRepository->method('findOneBy')->willReturn(null);
        }

        $this->handle($notifyRequest, $withRepositories ? [$notifyRequest] : null, ['P-1' => PaymentStatus::STATUS_CONFIRMED], paymentMethodRepository: $paymentMethodRepository);

        self::assertSame($method, $payment->getMethod());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notifyRequest->getState());
    }

    public function test_method_that_created_the_payment_is_restored_even_without_its_credentials(): void
    {
        $method = self::paynowMethod();
        $paidMethod = self::paynowMethod([PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox'], 'PAYNOW2');
        $payment = self::payment($method, ['P-1'], 'PAYNOW2');
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');
        $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->method('findOneBy')->willReturn($paidMethod);

        $this->handle($notifyRequest, [$notifyRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED], paymentMethodRepository: $paymentMethodRepository);

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notifyRequest->getState());
        self::assertSame($paidMethod, $payment->getMethod());
    }

    #[TestWith([PaymentStateApplierInterface::RESULT_COMPLETED, true])]
    #[TestWith([PaymentStateApplierInterface::RESULT_UNCHANGED, false])]
    #[TestWith([PaymentStateApplierInterface::RESULT_WARNING, false])]
    public function test_only_a_completed_payment_expires_the_other_open_payments(string $result, bool $expired): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1', 'P-2']);
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');

        $this->handle($notifyRequest, [$notifyRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED], result: $result);

        self::assertSame($expired ? [['P-2', FakePaynow::API_KEY]] : [], $this->expired);
        self::assertSame($expired ? [['P-1', self::EXTERNAL_ID], ['P-2', null], ['P-2', null]] : [['P-1', self::EXTERNAL_ID]], $this->synchronized);
        self::assertSame($expired ? PaymentStatus::STATUS_EXPIRED : PaymentStatus::STATUS_NEW, PaymentDetails::of($payment)->getStatus('P-2'));
        self::assertSame([], $this->logger->records);
    }

    public function test_other_payment_closed_in_paynow_is_not_expired(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1', 'P-2']);
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');

        $this->handle($notifyRequest, [$notifyRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED, 'P-2' => PaymentStatus::STATUS_ABANDONED]);

        self::assertSame([], $this->expired);
        self::assertSame(PaymentStatus::STATUS_ABANDONED, PaymentDetails::of($payment)->getStatus('P-2'));
    }

    #[TestWith(['status'])]
    #[TestWith(['expire'])]
    #[TestWith(['status after expire'])]
    public function test_api_error_for_one_open_payment_is_logged_and_the_next_one_is_expired(string $failing): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1', 'P-2', 'P-3']);
        $notifyRequest = self::notifyRequest($payment, $method, 'P-3');

        $this->handleWithFailure($notifyRequest, $failing, new PaynowApiException('Paynow API answered with HTTP 409.', 409));

        self::assertSame(PaymentStatus::STATUS_EXPIRED, PaymentDetails::of($payment)->getStatus('P-1'));
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notifyRequest->getState());
        self::assertCount(1, $this->logger->records);
        self::assertSame('error', $this->logger->records[0]['level']);
        self::assertSame(['payment_id' => 42, 'paynow_payment_id' => 'P-2', 'reason' => 'Paynow API answered with HTTP 409.'], $this->logger->records[0]['context']);
        $this->assertLogHasNoSecrets();
    }

    #[TestWith(['status'])]
    #[TestWith(['expire'])]
    #[TestWith(['status after expire'])]
    public function test_transport_error_stops_the_calls_for_the_remaining_open_payments(string $failing): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-0', 'P-1', 'P-2', 'P-3']);
        $notifyRequest = self::notifyRequest($payment, $method, 'P-3');

        $this->handleWithFailure($notifyRequest, $failing, new PaynowTransportException('Could not reach Paynow API.'));

        self::assertSame('status after expire' === $failing ? ['P-2'] : [], array_column($this->expired, 0));
        self::assertNotContains('P-1', array_column($this->synchronized, 0));
        self::assertNotContains('P-0', array_column($this->synchronized, 0));
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notifyRequest->getState());
        self::assertCount(2, $this->logger->records);
        self::assertSame('error', $this->logger->records[0]['level']);
        self::assertSame(['payment_id' => 42, 'paynow_payment_id' => 'P-2', 'reason' => 'Could not reach Paynow API.'], $this->logger->records[0]['context']);
        self::assertSame('error', $this->logger->records[1]['level']);
        self::assertSame(['payment_id' => 42, 'paynow_payment_ids' => ['P-1', 'P-0']], $this->logger->records[1]['context']);
        $this->assertLogHasNoSecrets();
    }

    public function test_transport_error_for_the_last_open_payment_logs_no_unchecked_payments(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-2', 'P-3']);
        $notifyRequest = self::notifyRequest($payment, $method, 'P-3');

        $this->handleWithFailure($notifyRequest, 'status', new PaynowTransportException('Could not reach Paynow API.'));

        self::assertCount(1, $this->logger->records);
        self::assertSame('P-2', $this->logger->records[0]['context']['paynow_payment_id']);
    }

    public function test_payment_still_open_after_the_expire_request_is_logged_as_an_error(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1', 'P-2']);
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');

        $this->handle($notifyRequest, [$notifyRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED], afterExpire: ['P-2' => PaymentStatus::STATUS_PENDING]);

        self::assertSame(PaymentStatus::STATUS_PENDING, PaymentDetails::of($payment)->getStatus('P-2'));
        self::assertCount(1, $this->logger->records);
        self::assertSame('error', $this->logger->records[0]['level']);
        self::assertSame(['payment_id' => 42, 'paynow_payment_id' => 'P-2', 'reason' => 'The expiry is not confirmed after the expire request.'], $this->logger->records[0]['context']);
    }

    public function test_payment_paid_during_the_expire_request_is_recorded_as_a_duplicate(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1', 'P-2']);
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');
        $client = $this->client([]);
        $client->method('getPaymentStatus')->willReturnCallback(fn (PaynowCredentials $credentials, string $paymentId): PaymentStatus => new PaymentStatus($paymentId, 'P-1' === $paymentId || [] !== $this->expired ? PaymentStatus::STATUS_CONFIRMED : PaymentStatus::STATUS_NEW));

        $this->handle($notifyRequest, [$notifyRequest], [], client: $client, synchronizer: self::synchronizer($client));

        self::assertSame([['P-2', FakePaynow::API_KEY]], $this->expired);
        self::assertSame('P-1', PaymentDetails::of($payment)->getCompletedPaymentId());
        self::assertSame([['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'payment_id' => 'P-2']], PaymentDetails::of($payment)->warnings());
        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame([], $this->logger->records);
    }

    public function test_paid_payment_with_another_amount_is_not_recorded_as_a_duplicate_but_logged(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $details = PaymentDetails::of($payment);
        $details->addPayment('P-2', self::EXTERNAL_ID, 999, 'PLN', PaymentStatus::STATUS_NEW);
        $details->save();
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');
        $client = $this->client(['P-2' => new PaynowApiException('Paynow API answered with HTTP 409.', 409)]);
        $client->method('getPaymentStatus')->willReturnCallback(static fn (PaynowCredentials $credentials, string $paymentId): PaymentStatus => new PaymentStatus($paymentId, PaymentStatus::STATUS_CONFIRMED));

        $this->handle($notifyRequest, [$notifyRequest], [], client: $client, synchronizer: self::synchronizer($client));

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notifyRequest->getState());
        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame('P-1', PaymentDetails::of($payment)->getCompletedPaymentId());
        self::assertSame([], PaymentDetails::of($payment)->warnings());
        self::assertCount(1, $this->logger->records);
        self::assertSame('error', $this->logger->records[0]['level']);
        self::assertSame(['payment_id' => 42, 'paynow_payment_id' => 'P-2', 'reason' => 'Paynow API answered with HTTP 409.'], $this->logger->records[0]['context']);
    }

    public function test_other_open_payment_of_a_method_without_credentials_is_logged_and_the_next_one_is_expired(): void
    {
        $method = self::paynowMethod();
        $payment = self::payment($method, ['P-1']);
        $details = PaymentDetails::of($payment);
        $details->addPayment('P-2', self::EXTERNAL_ID, 1500, 'PLN', PaymentStatus::STATUS_NEW, 'PAYNOW2');
        $details->addPayment('P-3', self::EXTERNAL_ID, 1500, 'PLN', PaymentStatus::STATUS_NEW, 'PAYNOW');
        $details->save();
        $notifyRequest = self::notifyRequest($payment, $method, 'P-3');
        $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->method('findOneBy')->willReturn(self::paynowMethod([PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox'], 'PAYNOW2'));

        $this->handle($notifyRequest, [$notifyRequest], ['P-3' => PaymentStatus::STATUS_CONFIRMED], paymentMethodRepository: $paymentMethodRepository);

        self::assertSame([['P-1', FakePaynow::API_KEY]], $this->expired);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notifyRequest->getState());
        self::assertSame('error', $this->logger->records[0]['level']);
        self::assertSame(['payment_id' => 42, 'paynow_payment_id' => 'P-2', 'reason' => 'Payment method "PAYNOW2" is missing the Paynow "api_key" setting.'], $this->logger->records[0]['context']);
    }

    #[TestWith(['PAYNOW2', FakePaynow::OTHER_API_KEY])]
    #[TestWith([null, FakePaynow::API_KEY])]
    public function test_other_open_payment_is_expired_with_the_method_that_created_it_or_the_method_of_the_notification_url(?string $methodCode, string $apiKey): void
    {
        $method = self::paynowMethod();
        $otherMethod = self::paynowMethod([
            PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox',
            PaynowGateway::CONFIG_API_KEY => FakePaynow::OTHER_API_KEY,
            PaynowGateway::CONFIG_SIGNATURE_KEY => FakePaynow::OTHER_SIGNATURE_KEY,
        ], 'PAYNOW2');
        $payment = self::payment($method, ['P-1']);
        $details = PaymentDetails::of($payment);
        $details->addPayment('P-2', self::EXTERNAL_ID, 1500, 'PLN', PaymentStatus::STATUS_NEW, $methodCode);
        $details->save();
        $notifyRequest = self::notifyRequest($payment, $method, 'P-1');
        $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->method('findOneBy')->willReturn($otherMethod);

        $this->handle($notifyRequest, [$notifyRequest], ['P-1' => PaymentStatus::STATUS_CONFIRMED], paymentMethodRepository: $paymentMethodRepository);

        self::assertSame([['P-2', $apiKey]], $this->expired);
    }

    /**
     * @param list<PaymentRequestInterface>|null $requests null runs the handler without a payment request repository
     * @param array<string, string> $paynowStatuses
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     * @param array<string, PaynowException> $statusFailures
     * @param array<string, string|PaynowException> $afterExpire status, or failure to read it, after the expire request (default: EXPIRED)
     */
    private function handle(PaymentRequestInterface $notifyRequest, ?array $requests, array $paynowStatuses, ?PaynowException $exception = null, ?PaymentLockerInterface $locker = null, ?string $result = null, ?PaynowClientInterface $client = null, ?PaymentMethodRepositoryInterface $paymentMethodRepository = null, array $statusFailures = [], array $afterExpire = [], ?PaymentSynchronizerInterface $synchronizer = null): void
    {
        $paymentRequestProvider = self::createStub(PaymentRequestProviderInterface::class);
        $paymentRequestProvider->method('provide')->willReturn($notifyRequest);

        $fakeSynchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $fakeSynchronizer->method('synchronize')->willReturnCallback(function (PaymentInterface $synchronized, string $paymentId, mixed $credentials, ?string $externalId) use ($paynowStatuses, $exception, $result, $statusFailures, $afterExpire): string {
            $statusAfterExpire = in_array($paymentId, array_column($this->expired, 0), true) ? $afterExpire[$paymentId] ?? PaymentStatus::STATUS_EXPIRED : null;
            if ($statusAfterExpire instanceof PaynowException) {
                throw $statusAfterExpire;
            }

            $exception = $statusFailures[$paymentId] ?? $exception;
            if ($exception instanceof PaynowException) {
                throw $exception;
            }

            $this->synchronized[] = [$paymentId, $externalId];
            $details = PaymentDetails::of($synchronized);
            $status = $statusAfterExpire ?? $paynowStatuses[$paymentId] ?? PaymentStatus::STATUS_NEW;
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
            $paymentRequestRepository->method('add')->willReturnCallback(function (PaymentRequestInterface $request): void {
                $this->saved[] = [$request->getState(), $request->getPayment()->getMethod()?->getCode()];
            });
        }

        $handler = new NotifyPaymentRequestHandler(
            $paymentRequestProvider,
            new CredentialsResolver(),
            new NotificationParser(new SignatureVerifier()),
            $synchronizer ?? $fakeSynchronizer,
            $client ?? $this->client([]),
            $locker ?? self::createStub(PaymentLockerInterface::class),
            new PaymentStateMachine(),
            $this->logger,
            $paymentRequestRepository,
            $paymentMethodRepository,
        );

        $handler(new NotifyPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));
    }

    /**
     * Pays with P-3 while Paynow fails for P-2.
     */
    private function handleWithFailure(PaymentRequestInterface $notifyRequest, string $failing, PaynowException $exception): void
    {
        $client = $this->client('expire' === $failing ? ['P-2' => $exception] : []);
        $statusFailures = 'status' === $failing ? ['P-2' => $exception] : [];
        $this->handle($notifyRequest, [$notifyRequest], ['P-3' => PaymentStatus::STATUS_CONFIRMED], client: $client, statusFailures: $statusFailures, afterExpire: 'status after expire' === $failing ? ['P-2' => $exception] : []);
    }

    private static function synchronizer(PaynowClientInterface $client): PaymentSynchronizerInterface
    {
        return new PaymentSynchronizer($client, new PaymentValidator(), new PaymentStateApplier(new PaymentStateMachine()));
    }

    /**
     * @param array<string, PaynowException> $expireFailures
     */
    private function client(array $expireFailures): PaynowClientInterface&Stub
    {
        $client = self::createStub(PaynowClientInterface::class);
        $client->method('expirePayment')->willReturnCallback(function (PaynowCredentials $credentials, string $paymentId) use ($expireFailures): void {
            if (isset($expireFailures[$paymentId])) {
                throw $expireFailures[$paymentId];
            }

            $this->expired[] = [$paymentId, $credentials->apiKey];
        });

        return $client;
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

    /**
     * @param list<string> $paymentIds
     */
    private static function payment(PaymentMethod $method, array $paymentIds, ?string $methodCode = null): Payment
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
            $details->addPayment($paymentId, self::EXTERNAL_ID, 1500, 'PLN', PaymentStatus::STATUS_NEW, $methodCode);
        }
        $details->save();

        return $payment;
    }

    private static function refundedPayment(PaymentMethod $method): Payment
    {
        $payment = self::payment($method, ['P-1']);
        $payment->setState(PaymentInterface::STATE_REFUNDED);
        $details = PaymentDetails::of($payment);
        $details->addRefund('R-1', 'request-1', 1500, RefundStatus::STATUS_PENDING);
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

    private static function refundNotifyRequest(PaymentInterface $payment, PaymentMethod $method, string $refundId, ?string $status): PaymentRequestInterface
    {
        $body = json_encode(null !== $status ? ['refundId' => $refundId, 'status' => $status] : ['refundId' => $refundId], JSON_THROW_ON_ERROR);
        $request = self::request($payment, $method, PaymentRequestInterface::ACTION_NOTIFY, PaymentRequestInterface::STATE_NEW, null);
        $request->setPayload(['http_request' => [
            'content' => $body,
            'headers' => ['signature' => [base64_encode(hash_hmac('sha256', $body, FakePaynow::SIGNATURE_KEY, true))]],
        ]]);

        return $request;
    }
}
