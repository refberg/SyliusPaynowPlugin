<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\PaynowClient;
use Refberg\SyliusPaynowPlugin\Api\PaynowClientInterface;
use Refberg\SyliusPaynowPlugin\Command\CancelPaymentRequest;
use Refberg\SyliusPaynowPlugin\Command\CapturePaymentRequest;
use Refberg\SyliusPaynowPlugin\Command\NotifyPaymentRequest;
use Refberg\SyliusPaynowPlugin\Command\RefundPaymentRequest;
use Refberg\SyliusPaynowPlugin\Command\StatusPaymentRequest;
use Refberg\SyliusPaynowPlugin\CommandHandler\CancelPaymentRequestHandler;
use Refberg\SyliusPaynowPlugin\CommandHandler\CapturePaymentRequestHandler;
use Refberg\SyliusPaynowPlugin\CommandHandler\NotifyPaymentRequestHandler;
use Refberg\SyliusPaynowPlugin\CommandHandler\RefundPaymentRequestHandler;
use Refberg\SyliusPaynowPlugin\CommandHandler\StatusPaymentRequestHandler;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPaynowPlugin\DependencyInjection\RefbergSyliusPaynowExtension;
use Refberg\SyliusPaynowPlugin\EventListener\CaptureCancelledListener;
use Refberg\SyliusPaynowPlugin\EventListener\CaptureFailedListener;
use Refberg\SyliusPaynowPlugin\EventListener\PaymentTransitionListener;
use Refberg\SyliusPaynowPlugin\Form\Type\PaynowGatewayConfigurationType;
use Refberg\SyliusPaynowPlugin\Notification\NotificationParser;
use Refberg\SyliusPaynowPlugin\Notification\NotificationParserInterface;
use Refberg\SyliusPaynowPlugin\Order\ExternalIdGenerator;
use Refberg\SyliusPaynowPlugin\Order\ExternalIdGeneratorInterface;
use Refberg\SyliusPaynowPlugin\Order\PaymentRequestBodyFactory;
use Refberg\SyliusPaynowPlugin\Order\PaymentRequestBodyFactoryInterface;
use Refberg\SyliusPaynowPlugin\Order\PaymentValidatorInterface;
use Refberg\SyliusPaynowPlugin\OrderPay\CaptureHttpResponseProvider;
use Refberg\SyliusPaynowPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentSynchronizerInterface;
use Refberg\SyliusPaynowPlugin\Provider\NotifyResponseProvider;
use Refberg\SyliusPaynowPlugin\Provider\PaynowNotifyPaymentProvider;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifierInterface;
use Sylius\Bundle\ShopBundle\SyliusShopBundle;
use Sylius\TwigHooks\DependencyInjection\SyliusTwigHooksExtension;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class RefbergSyliusPaynowExtensionTest extends TestCase
{
    public function test_every_injected_service_is_registered_under_its_interface(): void
    {
        $container = self::container();

        (new RefbergSyliusPaynowExtension())->load([], $container);

        foreach ([CredentialsResolverInterface::class, SignatureVerifierInterface::class, PaynowClientInterface::class, ExternalIdGeneratorInterface::class, PaymentRequestBodyFactoryInterface::class, PaymentLockerInterface::class, PaymentValidatorInterface::class, PaymentStateApplierInterface::class, PaymentSynchronizerInterface::class] as $id) {
            self::assertTrue($container->hasDefinition($id), $id);
            self::assertFalse($container->getDefinition($id)->isPublic(), $id);
        }
    }

    public function test_paynow_client_uses_the_overridable_http_client_timeout_and_logger_channel(): void
    {
        $container = self::container();

        (new RefbergSyliusPaynowExtension())->load([], $container);

        $definition = $container->getDefinition(PaynowClientInterface::class);
        self::assertSame(PaynowClient::class, $definition->getClass());
        self::assertSame('http_client', (string) $container->getAlias('refberg_paynow.http_client'));
        self::assertEquals(15.0, $container->getParameter('refberg_paynow.http_timeout'));
        self::assertEquals(new Reference('refberg_paynow.http_client'), $definition->getArgument(0));
        self::assertEquals(new Reference(SignatureVerifierInterface::class), $definition->getArgument(1));
        self::assertEquals(new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE), $definition->getArgument(2));
        self::assertSame('%refberg_paynow.http_timeout%', $definition->getArgument(3));
        self::assertSame([['channel' => 'paynow']], $definition->getTag('monolog.logger'));
    }

    public function test_payment_state_services_log_to_the_paynow_channel(): void
    {
        $container = self::container();

        (new RefbergSyliusPaynowExtension())->load([], $container);

        foreach ([PaymentStateApplierInterface::class, PaymentSynchronizerInterface::class] as $id) {
            self::assertSame([['channel' => 'paynow']], $container->getDefinition($id)->getTag('monolog.logger'), $id);
        }
    }

    public function test_without_the_shop_the_payment_request_body_factory_has_no_after_pay_url_provider(): void
    {
        $container = self::container();

        (new RefbergSyliusPaynowExtension())->load([], $container);

        self::assertSame(ExternalIdGenerator::class, $container->getDefinition(ExternalIdGeneratorInterface::class)->getClass());
        $definition = $container->getDefinition(PaymentRequestBodyFactoryInterface::class);
        self::assertSame(PaymentRequestBodyFactory::class, $definition->getClass());
        self::assertNull($definition->getArgument(0));
    }

    public function test_with_the_shop_the_payment_request_body_factory_uses_the_after_pay_url_provider(): void
    {
        $container = self::container(['SyliusShopBundle' => SyliusShopBundle::class]);

        (new RefbergSyliusPaynowExtension())->load([], $container);

        self::assertEquals(
            new Reference('sylius_shop.provider.order_pay.after_pay_url'),
            $container->getDefinition(PaymentRequestBodyFactoryInterface::class)->getArgument(0),
        );
    }

    public function test_capture_is_handled_on_the_payment_request_bus_for_the_paynow_gateway(): void
    {
        $container = self::container();

        (new RefbergSyliusPaynowExtension())->load([], $container);

        $handler = $container->getDefinition(CapturePaymentRequestHandler::class);
        self::assertSame([['bus' => 'sylius.payment_request.command_bus']], $handler->getTag('messenger.message_handler'));
        self::assertSame([['channel' => 'paynow']], $handler->getTag('monolog.logger'));

        foreach (['refberg_paynow.command_provider' => 'sylius.payment_request.command_provider', 'refberg_paynow.http_response_provider' => 'sylius.payment_request.provider.http_response'] as $id => $tag) {
            self::assertSame([['gateway_factory' => 'refberg_paynow']], $container->getDefinition($id)->getTag($tag), $id);
        }

        $actions = [['action' => 'capture'], ['action' => 'authorize']];
        $commandProvider = $container->getDefinition('refberg_paynow.command_provider.capture');
        self::assertSame([CapturePaymentRequest::class], $commandProvider->getArguments());
        self::assertSame($actions, $commandProvider->getTag('refberg_paynow.command_provider'));
        self::assertSame($actions, $container->getDefinition(CaptureHttpResponseProvider::class)->getTag('refberg_paynow.http_response_provider'));
    }

    public function test_status_is_handled_on_the_payment_request_bus_and_closes_capture_requests(): void
    {
        $container = self::container();

        (new RefbergSyliusPaynowExtension())->load([], $container);

        $handler = $container->getDefinition(StatusPaymentRequestHandler::class);
        self::assertSame([['bus' => 'sylius.payment_request.command_bus']], $handler->getTag('messenger.message_handler'));
        self::assertSame([['channel' => 'paynow']], $handler->getTag('monolog.logger'));
        self::assertEquals(new Reference(PaymentSynchronizerInterface::class), $handler->getArgument(2));
        self::assertEquals(new Reference(PaynowClientInterface::class), $handler->getArgument(3));
        self::assertEquals(new Reference(PaymentLockerInterface::class), $handler->getArgument(4));
        self::assertEquals(new Reference('sylius.repository.payment_request'), $handler->getArgument('$paymentRequestRepository'));
        self::assertEquals(new Reference('sylius.repository.payment_method'), $handler->getArgument('$paymentMethodRepository'));

        $commandProvider = $container->getDefinition('refberg_paynow.command_provider.status');
        self::assertSame([StatusPaymentRequest::class], $commandProvider->getArguments());
        self::assertSame([['action' => 'status']], $commandProvider->getTag('refberg_paynow.command_provider'));
    }

    public function test_notify_is_handled_on_the_payment_request_bus_with_the_notification_parser(): void
    {
        $container = self::container();

        (new RefbergSyliusPaynowExtension())->load([], $container);

        self::assertSame(NotificationParser::class, $container->getDefinition(NotificationParserInterface::class)->getClass());

        $handler = $container->getDefinition(NotifyPaymentRequestHandler::class);
        self::assertSame([['bus' => 'sylius.payment_request.command_bus']], $handler->getTag('messenger.message_handler'));
        self::assertSame([['channel' => 'paynow']], $handler->getTag('monolog.logger'));
        self::assertEquals(new Reference(NotificationParserInterface::class), $handler->getArgument(2));
        self::assertEquals(new Reference(PaymentSynchronizerInterface::class), $handler->getArgument(3));
        self::assertEquals(new Reference(PaynowClientInterface::class), $handler->getArgument(4));
        self::assertEquals(new Reference(PaymentLockerInterface::class), $handler->getArgument(5));
        self::assertEquals(new Reference('sylius.repository.payment_request'), $handler->getArgument('$paymentRequestRepository'));
        self::assertEquals(new Reference('sylius.repository.payment_method'), $handler->getArgument('$paymentMethodRepository'));

        $commandProvider = $container->getDefinition('refberg_paynow.command_provider.notify');
        self::assertSame([NotifyPaymentRequest::class], $commandProvider->getArguments());
        self::assertSame([['action' => 'notify']], $commandProvider->getTag('refberg_paynow.command_provider'));
    }

    public function test_cancel_is_handled_on_the_payment_request_bus_and_requested_by_the_payment_cancel_transition(): void
    {
        $container = self::container();

        (new RefbergSyliusPaynowExtension())->load([], $container);

        $handler = $container->getDefinition(CancelPaymentRequestHandler::class);
        self::assertSame([['bus' => 'sylius.payment_request.command_bus']], $handler->getTag('messenger.message_handler'));
        self::assertSame([['channel' => 'paynow']], $handler->getTag('monolog.logger'));
        self::assertEquals(new Reference(PaynowClientInterface::class), $handler->getArgument(2));
        self::assertEquals(new Reference(PaymentLockerInterface::class), $handler->getArgument(3));
        self::assertEquals(new Reference('sylius_abstraction.state_machine'), $handler->getArgument(4));
        self::assertEquals(new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE), $handler->getArgument(5));
        self::assertEquals(new Reference('sylius.repository.payment_method'), $handler->getArgument('$paymentMethodRepository'));

        $commandProvider = $container->getDefinition('refberg_paynow.command_provider.cancel');
        self::assertSame([CancelPaymentRequest::class], $commandProvider->getArguments());
        self::assertSame([['action' => 'cancel']], $commandProvider->getTag('refberg_paynow.command_provider'));

        $listener = $container->getDefinition('refberg_paynow.listener.payment_transition.cancel');
        self::assertSame(PaymentTransitionListener::class, $listener->getClass());
        self::assertEquals([
            new Reference(CredentialsResolverInterface::class),
            new Reference('sylius.factory.payment_request'),
            new Reference('sylius.repository.payment_request'),
            new Reference('sylius.announcer.payment_request'),
            'cancel',
            new Reference('doctrine.orm.entity_manager'),
        ], $listener->getArguments());
        self::assertSame([['event' => 'workflow.sylius_payment.completed.cancel']], $listener->getTag('kernel.event_listener'));
    }

    public function test_refund_is_handled_on_the_payment_request_bus_and_requested_by_the_payment_refund_transition(): void
    {
        $container = self::container();

        (new RefbergSyliusPaynowExtension())->load([], $container);

        $handler = $container->getDefinition(RefundPaymentRequestHandler::class);
        self::assertSame([['bus' => 'sylius.payment_request.command_bus']], $handler->getTag('messenger.message_handler'));
        self::assertSame([['channel' => 'paynow']], $handler->getTag('monolog.logger'));
        self::assertEquals(new Reference(PaynowClientInterface::class), $handler->getArgument(2));
        self::assertEquals(new Reference(PaymentLockerInterface::class), $handler->getArgument(3));
        self::assertEquals(new Reference('router'), $handler->getArgument(4));
        self::assertEquals(new Reference('sylius_abstraction.state_machine'), $handler->getArgument(5));
        self::assertEquals(new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE), $handler->getArgument(6));

        $commandProvider = $container->getDefinition('refberg_paynow.command_provider.refund');
        self::assertSame([RefundPaymentRequest::class], $commandProvider->getArguments());
        self::assertSame([['action' => 'refund']], $commandProvider->getTag('refberg_paynow.command_provider'));

        $listener = $container->getDefinition('refberg_paynow.listener.payment_transition.refund');
        self::assertSame(PaymentTransitionListener::class, $listener->getClass());
        self::assertEquals([
            new Reference(CredentialsResolverInterface::class),
            new Reference('sylius.factory.payment_request'),
            new Reference('sylius.repository.payment_request'),
            new Reference('sylius.announcer.payment_request'),
            'refund',
            new Reference('doctrine.orm.entity_manager'),
        ], $listener->getArguments());
        self::assertSame([['event' => 'workflow.sylius_payment.completed.refund']], $listener->getTag('kernel.event_listener'));
    }

    public function test_notify_endpoint_finds_the_payment_and_answers_paynow_notifications(): void
    {
        $container = self::container();

        (new RefbergSyliusPaynowExtension())->load([], $container);

        $paymentProvider = $container->getDefinition(PaynowNotifyPaymentProvider::class);
        self::assertSame([[]], $paymentProvider->getTag('sylius.payment_request.payment_notify_provider'));
        self::assertEquals([
            new Reference(CredentialsResolverInterface::class),
            new Reference(NotificationParserInterface::class),
            new Reference(ExternalIdGeneratorInterface::class),
            new Reference('sylius.repository.payment'),
        ], $paymentProvider->getArguments());

        $responseProvider = $container->getDefinition(NotifyResponseProvider::class);
        self::assertSame(['sylius.provider.payment_request.notify_response', null, 0], $responseProvider->getDecoratedService());
        self::assertEquals([new Reference('.inner'), new Reference(CredentialsResolverInterface::class)], $responseProvider->getArguments());
    }

    public function test_cancelled_capture_listener_expires_the_paynow_payment_and_logs_to_the_paynow_channel(): void
    {
        $container = self::container();

        (new RefbergSyliusPaynowExtension())->load([], $container);

        $listener = $container->getDefinition('refberg_paynow.listener.capture_cancelled');
        self::assertSame(CaptureCancelledListener::class, $listener->getClass());
        self::assertEquals([
            new Reference(CredentialsResolverInterface::class),
            new Reference(PaynowClientInterface::class),
            new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE),
        ], $listener->getArguments());
        self::assertSame([['event' => 'workflow.sylius_payment_request.completed.cancel']], $listener->getTag('kernel.event_listener'));
        self::assertSame([['channel' => 'paynow']], $listener->getTag('monolog.logger'));
    }

    public function test_failed_capture_listener_expires_the_paynow_payment_and_logs_to_the_paynow_channel(): void
    {
        $container = self::container();

        (new RefbergSyliusPaynowExtension())->load([], $container);

        $listener = $container->getDefinition('refberg_paynow.listener.capture_failed');
        self::assertSame(CaptureFailedListener::class, $listener->getClass());
        self::assertEquals([
            new Reference(CredentialsResolverInterface::class),
            new Reference(PaynowClientInterface::class),
            new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE),
        ], $listener->getArguments());
        self::assertSame([['event' => 'workflow.sylius_payment_request.completed.fail']], $listener->getTag('kernel.event_listener'));
        self::assertSame([['channel' => 'paynow']], $listener->getTag('monolog.logger'));
    }

    public function test_gateway_configuration_type_is_registered_for_the_paynow_gateway(): void
    {
        $container = self::container();

        (new RefbergSyliusPaynowExtension())->load([], $container);

        self::assertSame(
            [['type' => 'refberg_paynow', 'label' => 'refberg_paynow.gateway_factory.refberg_paynow']],
            $container->getDefinition(PaynowGatewayConfigurationType::class)->getTag('sylius.gateway_configuration_type'),
        );
    }

    public function test_admin_twig_hooks_are_prepended_when_twig_hooks_are_enabled(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new SyliusTwigHooksExtension());

        (new RefbergSyliusPaynowExtension())->prepend($container);

        $gatewayConfiguration = [
            'refberg_paynow' => [
                'template' => '@RefbergSyliusPaynowPlugin/admin/payment_method/gateway_configuration.html.twig',
                'priority' => 0,
            ],
        ];
        self::assertSame([['hooks' => [
            'sylius_admin.payment_method.create.content.form.sections.gateway_configuration.refberg_paynow' => $gatewayConfiguration,
            'sylius_admin.payment_method.update.content.form.sections.gateway_configuration.refberg_paynow' => $gatewayConfiguration,
        ]]], $container->getExtensionConfig('sylius_twig_hooks'));
    }

    public function test_no_twig_hooks_are_configured_without_twig_hooks(): void
    {
        $container = new ContainerBuilder();

        (new RefbergSyliusPaynowExtension())->prepend($container);

        self::assertSame([], $container->getExtensionConfig('sylius_twig_hooks'));
    }

    /**
     * @param array<string, class-string> $bundles
     */
    private static function container(array $bundles = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', $bundles);

        return $container;
    }
}
