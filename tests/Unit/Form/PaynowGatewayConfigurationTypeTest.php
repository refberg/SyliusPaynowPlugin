<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\Form;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Form\Type\PaynowGatewayConfigurationType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Validator\Validation;
use function array_merge;

final class PaynowGatewayConfigurationTypeTest extends TestCase
{
    private const STORED = [
        'environment' => 'production',
        'api_key' => 'stored-api-key',
        'signature_key' => 'stored-signature-key',
    ];

    private FormFactoryInterface $factory;

    protected function setUp(): void
    {
        $this->factory = Forms::createFormFactoryBuilder()
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->getFormFactory();
    }

    public function test_secrets_are_not_rendered(): void
    {
        $view = $this->factory->create(PaynowGatewayConfigurationType::class, self::STORED)->createView();

        self::assertSame('', $view['api_key']->vars['value']);
        self::assertSame('', $view['signature_key']->vars['value']);
    }

    public function test_secrets_are_not_rendered_after_a_rejected_submission(): void
    {
        $form = $this->adminForm(null);

        $form->submit(['environment' => 'sandbox', 'api_key' => 'typed-api-key', 'signature_key' => '']);

        self::assertFalse($form->isValid());
        self::assertSame('', $form->createView()['api_key']->vars['value']);
    }

    public function test_fields_have_translated_labels(): void
    {
        $view = $this->factory->create(PaynowGatewayConfigurationType::class)->createView();

        foreach (['environment', 'api_key', 'signature_key'] as $field) {
            self::assertSame('refberg_paynow.form.gateway_configuration.' . $field, $view[$field]->vars['label'], $field);
        }
    }

    public function test_empty_secret_fields_keep_stored_values(): void
    {
        $form = $this->factory->create(PaynowGatewayConfigurationType::class, self::STORED);

        $form->submit([
            'environment' => 'sandbox',
            'api_key' => '',
            'signature_key' => '   ',
        ]);

        self::assertTrue($form->isSynchronized());
        self::assertSame([
            'environment' => 'sandbox',
            'api_key' => 'stored-api-key',
            'signature_key' => 'stored-signature-key',
        ], $form->getData());
    }

    public function test_new_secrets_replace_stored_values(): void
    {
        $form = $this->factory->create(PaynowGatewayConfigurationType::class, self::STORED);

        $form->submit(array_merge(self::STORED, ['api_key' => 'new-api-key', 'signature_key' => 'new-signature-key']));

        self::assertSame('new-api-key', $form->getData()['api_key']);
        self::assertSame('new-signature-key', $form->getData()['signature_key']);
    }

    public function test_complete_configuration_is_valid_in_the_admin_validation_group(): void
    {
        $form = $this->adminForm(null);

        $form->submit(self::STORED);

        self::assertTrue($form->isValid());
    }

    public function test_empty_secret_fields_are_valid_when_secrets_are_stored(): void
    {
        $form = $this->adminForm(self::STORED);

        $form->submit(array_merge(self::STORED, ['api_key' => '', 'signature_key' => '']));

        self::assertTrue($form->isValid());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidFields(): iterable
    {
        yield 'empty API key' => ['api_key', ''];
        yield 'empty signature key' => ['signature_key', ''];
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_field_is_rejected_in_the_admin_validation_group(string $field, string $value): void
    {
        $form = $this->adminForm(null);

        $form->submit(array_merge(self::STORED, [$field => $value]));

        self::assertFalse($form->isValid());
        self::assertCount(1, $form->get($field)->getErrors());
    }

    public function test_constraints_apply_only_to_the_sylius_validation_group(): void
    {
        $form = $this->factory->create(PaynowGatewayConfigurationType::class);

        $form->submit(array_merge(self::STORED, ['api_key' => '', 'signature_key' => '']));

        self::assertTrue($form->isValid());
    }

    /**
     * @param array<string, string>|null $data
     *
     * @return FormInterface<array<string, mixed>>|FormInterface<array<string, mixed>|null>
     */
    private function adminForm(?array $data): FormInterface
    {
        return $this->factory->create(PaynowGatewayConfigurationType::class, $data, ['validation_groups' => ['sylius']]);
    }
}
