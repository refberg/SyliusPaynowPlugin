<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Form\Type;

use Refberg\SyliusPaynowPlugin\Config\Environment;
use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Validator\Constraints\NotBlank;
use function is_array;
use function is_string;
use function trim;

/**
 * Gateway configuration of the Paynow payment method.
 *
 * Secret fields are never rendered back to the browser. Leaving them empty while editing
 * keeps the stored value. The whole configuration is encrypted at rest by Sylius.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class PaynowGatewayConfigurationType extends AbstractType
{
    public const SECRET_FIELDS = [PaynowGateway::CONFIG_API_KEY, PaynowGateway::CONFIG_SIGNATURE_KEY];

    private const GROUPS = ['sylius', PaynowGateway::FACTORY_NAME];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add(PaynowGateway::CONFIG_ENVIRONMENT, ChoiceType::class, [
                'label' => 'refberg_paynow.form.gateway_configuration.environment',
                'choices' => [
                    'refberg_paynow.form.gateway_configuration.environment_sandbox' => Environment::Sandbox->value,
                    'refberg_paynow.form.gateway_configuration.environment_production' => Environment::Production->value,
                ],
                'empty_data' => Environment::Sandbox->value,
                'constraints' => [new NotBlank(groups: self::GROUPS)],
            ])
            ->add(PaynowGateway::CONFIG_API_KEY, PasswordType::class, [
                'label' => 'refberg_paynow.form.gateway_configuration.api_key',
                'help' => 'refberg_paynow.form.gateway_configuration.secret_help',
                'always_empty' => true,
                'constraints' => [new NotBlank(groups: self::GROUPS)],
            ])
            ->add(PaynowGateway::CONFIG_SIGNATURE_KEY, PasswordType::class, [
                'label' => 'refberg_paynow.form.gateway_configuration.signature_key',
                'help' => 'refberg_paynow.form.gateway_configuration.secret_help',
                'always_empty' => true,
                'constraints' => [new NotBlank(groups: self::GROUPS)],
            ])
            ->addEventListener(FormEvents::PRE_SUBMIT, self::keepStoredSecrets(...))
        ;
    }

    private static function keepStoredSecrets(FormEvent $event): void
    {
        $submitted = $event->getData();
        $stored = $event->getForm()->getData();
        if (!is_array($submitted) || !is_array($stored)) {
            return;
        }

        foreach (self::SECRET_FIELDS as $field) {
            $value = $submitted[$field] ?? '';
            if ((!is_string($value) || '' === trim($value)) && is_string($stored[$field] ?? null) && '' !== $stored[$field]) {
                $submitted[$field] = $stored[$field];
            }
        }

        $event->setData($submitted);
    }
}
