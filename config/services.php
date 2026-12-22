<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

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
use Refberg\SyliusPaynowPlugin\CommandProvider\PaymentRequestCommandProvider;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolver;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolverInterface;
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
use Refberg\SyliusPaynowPlugin\Order\PaymentValidator;
use Refberg\SyliusPaynowPlugin\Order\PaymentValidatorInterface;
use Refberg\SyliusPaynowPlugin\OrderPay\CaptureHttpResponseProvider;
use Refberg\SyliusPaynowPlugin\Payment\PaymentLocker;
use Refberg\SyliusPaynowPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentStateApplier;
use Refberg\SyliusPaynowPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentSynchronizer;
use Refberg\SyliusPaynowPlugin\Payment\PaymentSynchronizerInterface;
use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Refberg\SyliusPaynowPlugin\Provider\NotifyResponseProvider;
use Refberg\SyliusPaynowPlugin\Provider\PaynowNotifyPaymentProvider;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifier;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifierInterface;
use Sylius\Bundle\PaymentBundle\CommandProvider\ActionsCommandProvider;
use Sylius\Bundle\PaymentBundle\Provider\ActionsHttpResponseProvider;
use Sylius\Component\Payment\Model\PaymentRequestInterface;

return static function (ContainerConfigurator $container): void {
    $container->parameters()->set('refberg_paynow.http_timeout', 15.0);

    $services = $container->services();
    $services->defaults()->private();

    $logger = service('logger')->ignoreOnInvalid();
    $channel = ['channel' => 'paynow'];

    // Configuration and Paynow API
    $services->set(CredentialsResolverInterface::class, CredentialsResolver::class);
    $services->set(SignatureVerifierInterface::class, SignatureVerifier::class);

    // Override "refberg_paynow.http_client" to route Paynow traffic through a custom client (proxy, mock).
    $services->alias('refberg_paynow.http_client', 'http_client');

    $services->set(PaynowClientInterface::class, PaynowClient::class)
        ->args([
            service('refberg_paynow.http_client'),
            service(SignatureVerifierInterface::class),
            $logger,
            param('refberg_paynow.http_timeout'),
        ])
        ->tag('monolog.logger', $channel);

    $services->set(NotificationParserInterface::class, NotificationParser::class)->args([service(SignatureVerifierInterface::class)]);

    // Payments
    $services->set(ExternalIdGeneratorInterface::class, ExternalIdGenerator::class);
    $services->set(PaymentRequestBodyFactoryInterface::class, PaymentRequestBodyFactory::class)
        ->args([null]);

    $services->set(PaymentLockerInterface::class, PaymentLocker::class)
        ->args([service('doctrine.orm.entity_manager')]);

    $services->set(PaymentValidatorInterface::class, PaymentValidator::class);

    $services->set(PaymentStateApplierInterface::class, PaymentStateApplier::class)
        ->args([service('sylius_abstraction.state_machine'), $logger])
        ->tag('monolog.logger', $channel);

    $services->set(PaymentSynchronizerInterface::class, PaymentSynchronizer::class)
        ->args([
            service(PaynowClientInterface::class),
            service(PaymentValidatorInterface::class),
            service(PaymentStateApplierInterface::class),
            $logger,
        ])
        ->tag('monolog.logger', $channel);

    // Admin: gateway configuration form
    $services->set(PaynowGatewayConfigurationType::class)
        ->tag('sylius.gateway_configuration_type', ['type' => PaynowGateway::FACTORY_NAME, 'label' => 'refberg_paynow.gateway_factory.refberg_paynow'])
        ->tag('form.type');

    // Payment request commands
    $services->set('refberg_paynow.command_provider', ActionsCommandProvider::class)
        ->args([tagged_locator('refberg_paynow.command_provider', indexAttribute: 'action')])
        ->tag('sylius.payment_request.command_provider', ['gateway_factory' => PaynowGateway::FACTORY_NAME]);

    $commands = [
        'capture' => [CapturePaymentRequest::class, [PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::ACTION_AUTHORIZE]],
        'status' => [StatusPaymentRequest::class, [PaymentRequestInterface::ACTION_STATUS]],
        'notify' => [NotifyPaymentRequest::class, [PaymentRequestInterface::ACTION_NOTIFY]],
        'cancel' => [CancelPaymentRequest::class, [PaymentRequestInterface::ACTION_CANCEL]],
        'refund' => [RefundPaymentRequest::class, [PaymentRequestInterface::ACTION_REFUND]],
    ];
    foreach ($commands as $name => [$commandClass, $actions]) {
        $definition = $services->set('refberg_paynow.command_provider.' . $name, PaymentRequestCommandProvider::class)
            ->args([$commandClass]);
        foreach ($actions as $action) {
            $definition->tag('refberg_paynow.command_provider', ['action' => $action]);
        }
    }

    $handlerDefaults = [
        service('sylius.provider.payment_request'),
        service(CredentialsResolverInterface::class),
    ];
    $handlers = [
        CapturePaymentRequestHandler::class => [
            service(PaynowClientInterface::class),
            service(PaymentRequestBodyFactoryInterface::class),
            service(ExternalIdGeneratorInterface::class),
            service(PaymentLockerInterface::class),
        ],
        StatusPaymentRequestHandler::class => [
            service(PaymentSynchronizerInterface::class),
            service(PaynowClientInterface::class),
            service(PaymentLockerInterface::class),
        ],
        NotifyPaymentRequestHandler::class => [
            service(NotificationParserInterface::class),
            service(PaymentSynchronizerInterface::class),
            service(PaynowClientInterface::class),
            service(PaymentLockerInterface::class),
        ],
        CancelPaymentRequestHandler::class => [
            service(PaynowClientInterface::class),
            service(PaymentLockerInterface::class),
        ],
        RefundPaymentRequestHandler::class => [
            service(PaynowClientInterface::class),
            service(PaymentLockerInterface::class),
            service('router'),
        ],
    ];
    foreach ($handlers as $class => $arguments) {
        $services->set($class)
            ->args([...$handlerDefaults, ...$arguments, service('sylius_abstraction.state_machine'), $logger])
            ->tag('messenger.message_handler', ['bus' => 'sylius.payment_request.command_bus'])
            ->tag('monolog.logger', $channel);
    }
    foreach ([StatusPaymentRequestHandler::class, NotifyPaymentRequestHandler::class] as $class) {
        $services->get($class)->arg('$paymentRequestRepository', service('sylius.repository.payment_request'));
    }
    foreach ([StatusPaymentRequestHandler::class, NotifyPaymentRequestHandler::class, CancelPaymentRequestHandler::class] as $class) {
        $services->get($class)->arg('$paymentMethodRepository', service('sylius.repository.payment_method'));
    }

    // Notifications
    $services->set(PaynowNotifyPaymentProvider::class)
        ->args([
            service(CredentialsResolverInterface::class),
            service(NotificationParserInterface::class),
            service(ExternalIdGeneratorInterface::class),
            service('sylius.repository.payment'),
        ])
        ->tag('sylius.payment_request.payment_notify_provider');

    $services->set(NotifyResponseProvider::class)
        ->decorate('sylius.provider.payment_request.notify_response')
        ->args([service('.inner'), service(CredentialsResolverInterface::class)]);

    // HTTP responses (shop pay page)
    $services->set('refberg_paynow.http_response_provider', ActionsHttpResponseProvider::class)
        ->args([tagged_locator('refberg_paynow.http_response_provider', indexAttribute: 'action')])
        ->tag('sylius.payment_request.provider.http_response', ['gateway_factory' => PaynowGateway::FACTORY_NAME]);

    $services->set(CaptureHttpResponseProvider::class)
        ->tag('refberg_paynow.http_response_provider', ['action' => PaymentRequestInterface::ACTION_CAPTURE])
        ->tag('refberg_paynow.http_response_provider', ['action' => PaymentRequestInterface::ACTION_AUTHORIZE]);

    // Cancellations and refunds from the admin panel
    $transitionActions = [
        'cancel' => PaymentRequestInterface::ACTION_CANCEL,
        'refund' => PaymentRequestInterface::ACTION_REFUND,
    ];
    foreach ($transitionActions as $transition => $action) {
        $services->set('refberg_paynow.listener.payment_transition.' . $transition, PaymentTransitionListener::class)
            ->args([
                service(CredentialsResolverInterface::class),
                service('sylius.factory.payment_request'),
                service('sylius.repository.payment_request'),
                service('sylius.announcer.payment_request'),
                $action,
                service('doctrine.orm.entity_manager'),
            ])
            ->tag('kernel.event_listener', ['event' => 'workflow.sylius_payment.completed.' . $transition]);
    }

    // Closing Paynow payments that Sylius no longer waits for
    $services->set('refberg_paynow.listener.capture_cancelled', CaptureCancelledListener::class)
        ->args([
            service(CredentialsResolverInterface::class),
            service(PaynowClientInterface::class),
            $logger,
        ])
        ->tag('kernel.event_listener', ['event' => 'workflow.sylius_payment_request.completed.cancel'])
        ->tag('monolog.logger', $channel);

    $services->set('refberg_paynow.listener.capture_failed', CaptureFailedListener::class)
        ->args([
            service(CredentialsResolverInterface::class),
            service(PaynowClientInterface::class),
            $logger,
        ])
        ->tag('kernel.event_listener', ['event' => 'workflow.sylius_payment_request.completed.fail'])
        ->tag('monolog.logger', $channel);
};
