<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\EventListener;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowApiException;
use Refberg\SyliusPaynowPlugin\Api\PaynowClientInterface;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolver;
use Refberg\SyliusPaynowPlugin\EventListener\CaptureFailedListener;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Marking;
use Tests\Refberg\SyliusPaynowPlugin\Support\FakePaynow;
use Tests\Refberg\SyliusPaynowPlugin\Support\MemoryLogger;

final class CaptureFailedListenerTest extends TestCase
{
    private const RESPONSE_DATA = ['redirect_url' => 'https://paywall.sandbox.paynow.pl/PAY1?token=fake', 'payment_id' => 'PAY1', 'external_id' => 'ORDER1'];

    #[TestWith([PaymentRequestInterface::ACTION_CAPTURE, 'REJECTED'])]
    #[TestWith([PaymentRequestInterface::ACTION_CAPTURE, 'ERROR'])]
    #[TestWith([PaymentRequestInterface::ACTION_AUTHORIZE, 'REJECTED'])]
    #[TestWith([PaymentRequestInterface::ACTION_AUTHORIZE, 'ERROR'])]
    public function test_rejected_paynow_payment_of_a_failed_capture_is_expired_in_paynow(string $action, string $paynowStatus): void
    {
        $paymentRequest = self::failedRequest($action, $paynowStatus);
        $details = $paymentRequest->getPayment()->getDetails();
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::once())->method('expirePayment')->with(self::anything(), 'PAY1');
        $logger = new MemoryLogger();

        (new CaptureFailedListener(new CredentialsResolver(), $client, $logger))(new CompletedEvent($paymentRequest, new Marking()));

        self::assertSame('info', $logger->records[0]['level'] ?? null);
        self::assertSame($details, $paymentRequest->getPayment()->getDetails());
        self::assertSame(self::RESPONSE_DATA, $paymentRequest->getResponseData());
    }

    public function test_paynow_error_is_only_logged(): void
    {
        $paymentRequest = self::failedRequest(PaymentRequestInterface::ACTION_CAPTURE, 'REJECTED');
        $details = $paymentRequest->getPayment()->getDetails();
        $client = self::createStub(PaynowClientInterface::class);
        $client->method('expirePayment')->willThrowException(new PaynowApiException('Expiring Paynow payment failed (HTTP 503).', 503));
        $logger = new MemoryLogger();

        (new CaptureFailedListener(new CredentialsResolver(), $client, $logger))(new CompletedEvent($paymentRequest, new Marking()));

        self::assertSame('warning', $logger->records[0]['level'] ?? null);
        self::assertSame('PAY1', $logger->records[0]['context']['paynow_payment_id'] ?? null);
        self::assertSame('REJECTED', $logger->records[0]['context']['status'] ?? null);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $paymentRequest->getState());
        self::assertSame(self::RESPONSE_DATA, $paymentRequest->getResponseData());
        self::assertSame($details, $paymentRequest->getPayment()->getDetails());
    }

    public function test_method_without_credentials_is_only_logged(): void
    {
        $paymentRequest = self::failedRequest(PaymentRequestInterface::ACTION_CAPTURE, 'ERROR', [PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox']);
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::never())->method('expirePayment');
        $logger = new MemoryLogger();

        (new CaptureFailedListener(new CredentialsResolver(), $client, $logger))(new CompletedEvent($paymentRequest, new Marking()));

        self::assertSame('warning', $logger->records[0]['level'] ?? null);
        self::assertSame('ERROR', $logger->records[0]['context']['status'] ?? null);
    }

    #[TestWith([PaymentRequestInterface::ACTION_CAPTURE, 'NEW', PaynowGateway::FACTORY_NAME])]
    #[TestWith([PaymentRequestInterface::ACTION_CAPTURE, 'PENDING', PaynowGateway::FACTORY_NAME])]
    #[TestWith([PaymentRequestInterface::ACTION_CAPTURE, 'CONFIRMED', PaynowGateway::FACTORY_NAME])]
    #[TestWith([PaymentRequestInterface::ACTION_CAPTURE, 'EXPIRED', PaynowGateway::FACTORY_NAME])]
    #[TestWith([PaymentRequestInterface::ACTION_CAPTURE, 'ABANDONED', PaynowGateway::FACTORY_NAME])]
    #[TestWith([PaymentRequestInterface::ACTION_STATUS, 'REJECTED', PaynowGateway::FACTORY_NAME])]
    #[TestWith([PaymentRequestInterface::ACTION_NOTIFY, 'REJECTED', PaynowGateway::FACTORY_NAME])]
    #[TestWith([PaymentRequestInterface::ACTION_CAPTURE, 'REJECTED', 'offline'])]
    public function test_other_requests_do_not_reach_paynow(string $action, string $paynowStatus, string $factoryName): void
    {
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::never())->method('expirePayment');

        (new CaptureFailedListener(new CredentialsResolver(), $client))(new CompletedEvent(self::failedRequest($action, $paynowStatus, factoryName: $factoryName), new Marking()));
    }

    public function test_request_without_a_paynow_payment_does_not_reach_paynow(): void
    {
        $paymentRequest = self::failedRequest(PaymentRequestInterface::ACTION_CAPTURE, 'REJECTED');
        $paymentRequest->setResponseData([]);
        $client = $this->createMock(PaynowClientInterface::class);
        $client->expects(self::never())->method('expirePayment');

        (new CaptureFailedListener(new CredentialsResolver(), $client))(new CompletedEvent($paymentRequest, new Marking()));
    }

    /**
     * @param array<string, string>|null $config
     */
    private static function failedRequest(string $action, string $paynowStatus, ?array $config = null, string $factoryName = PaynowGateway::FACTORY_NAME): PaymentRequestInterface
    {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName($factoryName);
        $gatewayConfig->setConfig($config ?? [
            PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox',
            PaynowGateway::CONFIG_API_KEY => FakePaynow::API_KEY,
            PaynowGateway::CONFIG_SIGNATURE_KEY => FakePaynow::SIGNATURE_KEY,
        ]);
        $method = new PaymentMethod();
        $method->setCode('PAYNOW');
        $method->setGatewayConfig($gatewayConfig);

        $payment = new Payment();
        $payment->setMethod($method);
        $details = PaymentDetails::of($payment);
        $details->addPayment('PAY1', 'ORDER1', 1500, 'PLN', $paynowStatus);
        $details->save();

        $paymentRequest = new PaymentRequest($payment, $method);
        $paymentRequest->setAction($action);
        $paymentRequest->setState(PaymentRequestInterface::STATE_FAILED);
        $paymentRequest->setResponseData(self::RESPONSE_DATA);

        return $paymentRequest;
    }
}
