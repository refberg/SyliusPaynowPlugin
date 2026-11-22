<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\Signature;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifier;
use function base64_decode;
use function bin2hex;
use function implode;
use function str_replace;
use function strtolower;

final class SignatureVerifierTest extends TestCase
{
    /** Keys and signatures from the Paynow v3 documentation (https://docs.paynow.pl/docs/v3/integration), recomputed independently (Python hmac). */
    private const SIGNATURE_KEY = 'b305b996-bca5-4404-a0b7-2ccea3d2b64b';

    private const API_KEY = '97a55694-5478-43b5-b406-fb49ebfdd2b5';

    private const IDEMPOTENCY_KEY = 'd243fdb3-c287-484a-bb9c-58536f2794c1';

    private const NOTIFICATION_SIGNATURE = 'F69sbjUxBX4eFjfUal/Y9XGREbfaRjh/zdq9j4MWeHM=';

    public function test_request_signature_matches_the_documented_example(): void
    {
        self::assertSame(
            'fXwLZRwo0WiGll90PPl5oULX9VKA0gpFA/3+E+NRp5E=',
            (new SignatureVerifier())->signRequest(self::API_KEY, self::SIGNATURE_KEY, self::IDEMPOTENCY_KEY),
        );
    }

    public function test_request_signature_covers_the_body_with_unescaped_slashes(): void
    {
        // Computed independently from {"headers":{...},"parameters":{},"body":"<body>"} with the documentation keys.
        self::assertSame(
            'vF3AjUaaitcXqlBxqzSuULw+RIupvVCBlApvg5sBimI=',
            (new SignatureVerifier())->signRequest(
                self::API_KEY,
                self::SIGNATURE_KEY,
                self::IDEMPOTENCY_KEY,
                '{"amount":12345,"externalId":"ord-1/2","description":"Zam\u00f3wienie \"A\""}',
            ),
        );
    }

    public function test_request_signature_with_a_body_matches_the_documented_expire_example(): void
    {
        self::assertSame(
            'NK6TMwZIA7CE1ncGVwvC5PB61mhMcMIE2WqwtawGCgk=',
            (new SignatureVerifier())->signRequest(
                self::API_KEY,
                self::SIGNATURE_KEY,
                '59c6dd26-f905-487b-96c9-fd1d2bd76885',
                implode("\n", ['{', '    "expireRecoveredPayments": false', '}']),
            ),
        );
    }

    public function test_every_request_input_changes_the_signature(): void
    {
        $verifier = new SignatureVerifier();
        $signature = $verifier->signRequest(self::API_KEY, self::SIGNATURE_KEY, self::IDEMPOTENCY_KEY, 'body');

        self::assertNotSame($signature, $verifier->signRequest('other', self::SIGNATURE_KEY, self::IDEMPOTENCY_KEY, 'body'));
        self::assertNotSame($signature, $verifier->signRequest(self::API_KEY, 'other', self::IDEMPOTENCY_KEY, 'body'));
        self::assertNotSame($signature, $verifier->signRequest(self::API_KEY, self::SIGNATURE_KEY, 'other', 'body'));
        self::assertNotSame($signature, $verifier->signRequest(self::API_KEY, self::SIGNATURE_KEY, self::IDEMPOTENCY_KEY, 'other'));
    }

    public function test_notification_with_a_correct_signature_is_accepted(): void
    {
        $verifier = new SignatureVerifier();

        self::assertTrue($verifier->verifyNotification(self::notification(), self::NOTIFICATION_SIGNATURE, self::SIGNATURE_KEY));
        // Example of the Paynow PHP SDK (tests/NotificationTest.php, tests/resources/notification.json).
        self::assertTrue($verifier->verifyNotification(
            implode("\n", ['{', '  "paymentId": "NOLV-8F9-08K-WGD",', '  "status": "CONFIRMED",', '  "modifiedAt": "2018-12-12T13:24:52"', '}']),
            'Aq/VmN15rtjVbuy9F7Yw+Ym76H+VZjVSuHGpg4dwitY=',
            's3ecret-k3y',
        ));
    }

    /**
     * @return iterable<string, array{string, string|null, string}>
     */
    public static function invalidNotifications(): iterable
    {
        yield 'changed body byte' => [str_replace('": "CONFIRMED', '":"CONFIRMED', self::notification()), self::NOTIFICATION_SIGNATURE, self::SIGNATURE_KEY];
        yield 'another key' => [self::notification(), self::NOTIFICATION_SIGNATURE, 'other-signature-key'];
        // HMAC of the notification with an empty key, and of an empty body with the documentation key.
        yield 'empty key' => [self::notification(), 'eRbWTDLiiuY17MeCCtyxJw33CwrEeKOa7O5wcuRLwks=', ''];
        yield 'empty body' => ['', 'Xd1bEqv2cdjw1gvOX4eMcHinDNlLg+N5R4IPyb1/Aps=', self::SIGNATURE_KEY];
        yield 'missing signature' => [self::notification(), null, self::SIGNATURE_KEY];
        yield 'empty signature' => [self::notification(), '', self::SIGNATURE_KEY];
        yield 'hex signature' => [self::notification(), bin2hex(base64_decode(self::NOTIFICATION_SIGNATURE, true)), self::SIGNATURE_KEY];
        yield 'signature in another case' => [self::notification(), strtolower(self::NOTIFICATION_SIGNATURE), self::SIGNATURE_KEY];
        yield 'signature with a trailing space' => [self::notification(), self::NOTIFICATION_SIGNATURE . ' ', self::SIGNATURE_KEY];
    }

    #[DataProvider('invalidNotifications')]
    public function test_notification_with_a_wrong_signature_body_or_key_is_rejected(string $body, ?string $signature, string $signatureKey): void
    {
        self::assertFalse((new SignatureVerifier())->verifyNotification($body, $signature, $signatureKey));
    }

    private static function notification(): string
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
