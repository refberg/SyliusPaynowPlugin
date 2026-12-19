<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\Api;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowApiException;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\Model\RefundStatus;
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

    #[TestWith(['NEW', false, false])]
    #[TestWith(['PENDING', false, false])]
    #[TestWith(['WAITING_FOR_CONFIRMATION', false, false])]
    #[TestWith(['CONFIRMED', false, true])]
    #[TestWith(['REJECTED', true, false])]
    #[TestWith(['ERROR', true, false])]
    #[TestWith(['EXPIRED', true, true])]
    #[TestWith(['ABANDONED', true, true])]
    #[TestWith(['CANCELLED', true, true])]
    #[TestWith(['UNKNOWN', false, false])]
    #[TestWith([null, false, false])]
    public function test_failed_and_closed_payment_statuses(?string $status, bool $failed, bool $closed): void
    {
        self::assertSame($failed, PaymentStatus::isFailed($status));
        self::assertSame($closed, PaymentStatus::isClosed($status));
    }

    public function test_refund_statuses_match_the_paynow_api(): void
    {
        self::assertSame(
            ['NEW', 'PENDING', 'SUCCESSFUL', 'FAILED', 'CANCELLED'],
            array_values((new ReflectionClass(RefundStatus::class))->getConstants()),
        );
    }

    #[TestWith(['NEW', false, false])]
    #[TestWith(['PENDING', false, false])]
    #[TestWith(['SUCCESSFUL', true, false])]
    #[TestWith(['FAILED', true, true])]
    #[TestWith(['CANCELLED', true, true])]
    #[TestWith(['UNKNOWN', false, false])]
    #[TestWith([null, false, false])]
    public function test_final_and_unsuccessful_refund_statuses(?string $status, bool $final, bool $unsuccessful): void
    {
        self::assertSame($final, RefundStatus::isFinal($status));
        self::assertSame($unsuccessful, RefundStatus::isUnsuccessful($status));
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
