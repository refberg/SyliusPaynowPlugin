<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\Notification;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Config\Environment;
use Refberg\SyliusPaynowPlugin\Config\PaynowCredentials;
use Refberg\SyliusPaynowPlugin\Notification\Notification;
use Refberg\SyliusPaynowPlugin\Notification\NotificationParser;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifier;
use Tests\Refberg\SyliusPaynowPlugin\Support\FakePaynow;
use function base64_encode;
use function hash_hmac;
use function implode;
use function json_encode;
use function str_repeat;
use function str_replace;
use const JSON_THROW_ON_ERROR;

final class NotificationParserTest extends TestCase
{
    /** Example of the Paynow v3 documentation (https://docs.paynow.pl/docs/v3/integration), signed with FakePaynow::SIGNATURE_KEY. */
    private const DOCUMENTED_SIGNATURE = 'F69sbjUxBX4eFjfUal/Y9XGREbfaRjh/zdq9j4MWeHM=';

    public function test_documented_notification_is_parsed(): void
    {
        self::assertEquals(
            new Notification('NOLV-8F9-08K-WGD', '9fea23c7-cd5c-4884-9842-6f8592be65df'),
            self::parser()->parse(self::documentedBody(), self::DOCUMENTED_SIGNATURE, self::credentials()),
        );
    }

    public function test_external_id_of_100_characters_is_accepted(): void
    {
        $body = self::body(['paymentId' => 'P-1', 'externalId' => str_repeat('ą', 100)]);

        self::assertSame(str_repeat('ą', 100), self::parser()->parse($body, self::sign($body), self::credentials())?->externalId);
    }

    public function test_body_of_8_levels_is_accepted(): void
    {
        $body = '{"a":[[[[[[1]]]]]],"paymentId":"P-1","externalId":"E-1"}';

        self::assertSame('P-1', self::parser()->parse($body, self::sign($body), self::credentials())?->paymentId);
    }

    public function test_notification_with_a_wrong_or_missing_signature_or_changed_body_is_rejected(): void
    {
        $parser = self::parser();

        self::assertNull($parser->parse(self::documentedBody(), null, self::credentials()));
        self::assertNull($parser->parse(self::documentedBody(), self::sign('other'), self::credentials()));
        self::assertNull($parser->parse(str_replace('": "CONFIRMED', '":"CONFIRMED', self::documentedBody()), self::DOCUMENTED_SIGNATURE, self::credentials()));
        self::assertNull($parser->parse(self::documentedBody(), self::DOCUMENTED_SIGNATURE, new PaynowCredentials(FakePaynow::API_KEY, 'other-key', Environment::Sandbox)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'empty body' => [''];
        yield 'not JSON' => ['paymentId=P-1'];
        yield 'JSON string' => ['"P-1"'];
        yield 'JSON deeper than 8 levels' => ['{"a":[[[[[[[1]]]]]]],"paymentId":"P-1","externalId":"E-1"}'];
        yield 'missing paymentId' => [self::body(['externalId' => 'E-1'])];
        yield 'empty paymentId' => [self::body(['paymentId' => '', 'externalId' => 'E-1'])];
        yield 'paymentId not a string' => [self::body(['paymentId' => ['P-1'], 'externalId' => 'E-1'])];
        yield 'paymentId with a trailing newline' => [self::body(['paymentId' => "P-1\n", 'externalId' => 'E-1'])];
        yield 'paymentId with a slash' => [self::body(['paymentId' => 'P/1', 'externalId' => 'E-1'])];
        yield 'paymentId of 65 characters' => [self::body(['paymentId' => str_repeat('P', 65), 'externalId' => 'E-1'])];
        yield 'missing externalId' => [self::body(['paymentId' => 'P-1'])];
        yield 'empty externalId' => [self::body(['paymentId' => 'P-1', 'externalId' => ''])];
        yield 'externalId not a string' => [self::body(['paymentId' => 'P-1', 'externalId' => true])];
        yield 'externalId of 101 characters' => [self::body(['paymentId' => 'P-1', 'externalId' => str_repeat('E', 101)])];
    }

    #[DataProvider('invalidBodies')]
    public function test_signed_body_that_is_not_a_valid_notification_is_rejected(string $body): void
    {
        self::assertNull(self::parser()->parse($body, self::sign($body), self::credentials()));
    }

    public function test_payment_id_of_64_characters_is_accepted(): void
    {
        $body = self::body(['paymentId' => str_repeat('P', 64), 'externalId' => 'E-1']);

        self::assertSame(str_repeat('P', 64), self::parser()->parse($body, self::sign($body), self::credentials())?->paymentId);
    }

    public function test_numeric_payment_id_and_external_id_are_read_as_strings(): void
    {
        $body = self::body(['paymentId' => 123, 'externalId' => 456]);

        self::assertEquals(new Notification('123', '456'), self::parser()->parse($body, self::sign($body), self::credentials()));
    }

    public function test_stored_payload_is_parsed_from_the_http_request_content_and_signature_header(): void
    {
        $parser = self::parser();
        $headers = ['signature' => [self::DOCUMENTED_SIGNATURE]];

        self::assertEquals(
            new Notification('NOLV-8F9-08K-WGD', '9fea23c7-cd5c-4884-9842-6f8592be65df'),
            $parser->parseStoredPayload(['http_request' => ['content' => self::documentedBody(), 'headers' => $headers]], self::credentials()),
        );
        self::assertNull($parser->parseStoredPayload(['http_request' => ['content' => self::documentedBody()]], self::credentials()));
        self::assertNull($parser->parseStoredPayload(['http_request' => ['content' => self::documentedBody(), 'headers' => 'text']], self::credentials()));
        self::assertNull($parser->parseStoredPayload(['http_request' => ['content' => self::documentedBody(), 'headers' => ['signature' => self::DOCUMENTED_SIGNATURE]]], self::credentials()));
        self::assertNull($parser->parseStoredPayload(['http_request' => ['content' => self::documentedBody(), 'headers' => ['signature' => [1]]]], self::credentials()));
        self::assertNull($parser->parseStoredPayload(['http_request' => ['content' => null, 'headers' => $headers]], self::credentials()));
        self::assertNull($parser->parseStoredPayload(['http_request' => 'text'], self::credentials()));
        self::assertNull($parser->parseStoredPayload(null, self::credentials()));
    }

    private static function parser(): NotificationParser
    {
        return new NotificationParser(new SignatureVerifier());
    }

    private static function credentials(): PaynowCredentials
    {
        return new PaynowCredentials(FakePaynow::API_KEY, FakePaynow::SIGNATURE_KEY, Environment::Sandbox);
    }

    private static function sign(string $body): string
    {
        return base64_encode(hash_hmac('sha256', $body, FakePaynow::SIGNATURE_KEY, true));
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function body(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    private static function documentedBody(): string
    {
        return implode("\n", [
            '{',
            '    "paymentId": "NOLV-8F9-08K-WGD",',
            '    "externalId": "9fea23c7-cd5c-4884-9842-6f8592be65df",',
            '    "status": "CONFIRMED",',
            '    "modifiedAt": "2018-12-12T13:24:52"',
            '}',
        ]);
    }
}
