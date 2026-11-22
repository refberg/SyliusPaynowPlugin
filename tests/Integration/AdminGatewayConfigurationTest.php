<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Integration;

use Doctrine\Persistence\ObjectRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Sylius\Component\Core\Model\AdminUserInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use function sprintf;

final class AdminGatewayConfigurationTest extends IntegrationTestCase
{
    private const FIELD = 'sylius_admin_payment_method[gatewayConfig][config][%s]';

    protected function setUp(): void
    {
        parent::setUp();

        $admin = $this->factory('admin_user')->createNew();
        self::assertInstanceOf(AdminUserInterface::class, $admin);
        $admin->setUsername('admin');
        $admin->setEmail('admin@example.com');
        $admin->setPlainPassword('admin');
        $admin->setLocaleCode('en_US');
        $admin->setEnabled(true);
        $this->em()->persist($admin);
        $this->em()->flush();

        $this->client->loginUser($admin, 'admin');
    }

    public function test_payment_method_list_offers_the_paynow_gateway(): void
    {
        $crawler = $this->client->request('GET', '/admin/payment-methods/');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filterXPath('//a[contains(@href, "/admin/payment-methods/new/refberg_paynow")]'));
    }

    public function test_new_paynow_method_form_contains_the_gateway_configuration(): void
    {
        $crawler = $this->client->request('GET', '/admin/payment-methods/new/refberg_paynow');

        self::assertResponseIsSuccessful();
        foreach (['environment', 'api_key', 'signature_key'] as $field) {
            self::assertCount(1, $crawler->filterXPath(sprintf('//*[@name="%s"]', sprintf(self::FIELD, $field))), $field);
        }
    }

    public function test_edit_form_does_not_render_stored_secrets(): void
    {
        $this->createStoredMethod();

        $this->editPage();

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString(self::API_KEY, $html);
        self::assertStringNotContainsString(self::SIGNATURE_KEY, $html);
    }

    public function test_saving_with_empty_secret_fields_keeps_the_stored_encrypted_secrets(): void
    {
        $this->createStoredMethod();

        $this->submitEditForm(['api_key' => '', 'signature_key' => '']);

        self::assertResponseRedirects();
        $config = $this->storedConfig();
        self::assertSame(self::API_KEY, $config['api_key']);
        self::assertSame(self::SIGNATURE_KEY, $config['signature_key']);

        $rawConfig = $this->em()->getConnection()->fetchOne('SELECT config FROM sylius_gateway_config');
        self::assertIsString($rawConfig);
        self::assertStringNotContainsString(self::API_KEY, $rawConfig);
        self::assertStringNotContainsString(self::SIGNATURE_KEY, $rawConfig);
    }

    public function test_creating_a_paynow_method_stores_an_encrypted_configuration(): void
    {
        $crawler = $this->client->request('GET', '/admin/payment-methods/new/refberg_paynow');
        $form = $crawler->filterXPath('//form[@name="sylius_admin_payment_method"]')->form();
        $form['sylius_admin_payment_method[code]'] = self::METHOD_CODE;
        $form[sprintf(self::FIELD, 'api_key')] = self::API_KEY;
        $form[sprintf(self::FIELD, 'signature_key')] = self::SIGNATURE_KEY;

        $this->client->submit($form);

        self::assertResponseRedirects();
        $config = $this->storedConfig();
        self::assertSame(self::API_KEY, $config['api_key']);
        self::assertSame(self::SIGNATURE_KEY, $config['signature_key']);

        $rawConfig = $this->em()->getConnection()->fetchOne('SELECT config FROM sylius_gateway_config');
        self::assertIsString($rawConfig);
        self::assertStringNotContainsString(self::API_KEY, $rawConfig);
        self::assertStringNotContainsString(self::SIGNATURE_KEY, $rawConfig);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function requiredSecretFields(): iterable
    {
        yield 'API key' => ['api_key'];
        yield 'signature key' => ['signature_key'];
    }

    #[DataProvider('requiredSecretFields')]
    public function test_creating_a_paynow_method_without_a_secret_is_rejected_and_nothing_is_stored(string $emptyField): void
    {
        $crawler = $this->client->request('GET', '/admin/payment-methods/new/refberg_paynow');
        $form = $crawler->filterXPath('//form[@name="sylius_admin_payment_method"]')->form();
        $form['sylius_admin_payment_method[code]'] = self::METHOD_CODE;
        $form[sprintf(self::FIELD, 'api_key')] = self::API_KEY;
        $form[sprintf(self::FIELD, 'signature_key')] = self::SIGNATURE_KEY;
        $form[sprintf(self::FIELD, $emptyField)] = '';

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->em()->clear();
        self::assertNull(self::service(ObjectRepository::class, 'sylius.repository.payment_method')->findOneBy(['code' => self::METHOD_CODE]));
    }

    private function createStoredMethod(): void
    {
        $this->createPaynowMethod(self::METHOD_CODE);
        $this->em()->flush();
    }

    private function editPage(): Crawler
    {
        $id = $this->storedMethod()->getId();
        self::assertIsInt($id);
        $crawler = $this->client->request('GET', sprintf('/admin/payment-methods/%d/edit', $id));
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * @param array<string, string> $config
     */
    private function submitEditForm(array $config): Crawler
    {
        $form = $this->editPage()->filterXPath('//form[@name="sylius_admin_payment_method"]')->form();
        foreach ($config as $field => $value) {
            $form[sprintf(self::FIELD, $field)] = $value;
        }

        return $this->client->submit($form);
    }

    /**
     * @return array<string, mixed>
     */
    private function storedConfig(): array
    {
        $gatewayConfig = $this->storedMethod()->getGatewayConfig();
        self::assertInstanceOf(GatewayConfigInterface::class, $gatewayConfig);

        return $gatewayConfig->getConfig();
    }

    private function storedMethod(): PaymentMethodInterface
    {
        $this->em()->clear();
        $method = self::service(ObjectRepository::class, 'sylius.repository.payment_method')->findOneBy(['code' => self::METHOD_CODE]);
        self::assertInstanceOf(PaymentMethodInterface::class, $method);

        return $method;
    }
}
