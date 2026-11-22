<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\Api;

use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowApiException;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use ReflectionClass;
use function array_values;

final class ModelTest extends TestCase
{
    public function test_payment_statuses_match_the_paynow_api(): void
    {
        self::assertSame(
            ['NEW', 'PENDING', 'CONFIRMED', 'REJECTED', 'ERROR', 'EXPIRED', 'ABANDONED', 'CANCELLED', 'WAITING_FOR_CONFIRMATION'],
            array_values((new ReflectionClass(PaymentStatus::class))->getConstants()),
        );
    }

    public function test_api_exception_classification(): void
    {
        self::assertTrue((new PaynowApiException('x', 404))->isNotFound());
        self::assertFalse((new PaynowApiException('x', 400))->isNotFound());
        self::assertTrue((new PaynowApiException('x', 401))->isAuthenticationFailure());
        self::assertTrue((new PaynowApiException('x', 403))->isAuthenticationFailure());
        self::assertFalse((new PaynowApiException('x', 404))->isAuthenticationFailure());
        self::assertTrue((new PaynowApiException('x', 500))->isTransient());
        self::assertFalse((new PaynowApiException('x', 499))->isTransient());
        self::assertFalse((new PaynowApiException('x', 400))->isTransient());
        self::assertNull((new PaynowApiException('x', 400))->getErrorType());
        self::assertSame('VALIDATION_ERROR', (new PaynowApiException('x', 400, 'VALIDATION_ERROR'))->getErrorType());
    }
}
