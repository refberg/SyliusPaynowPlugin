<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\Api;

use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\Json;

final class JsonTest extends TestCase
{
    public function test_string_accepts_non_empty_strings_and_integers(): void
    {
        $data = ['text' => 'abc', 'int' => 42, 'empty' => '', 'float' => 1.5, 'null' => null, 'list' => ['a']];

        self::assertSame('abc', Json::string($data, 'text'));
        self::assertSame('42', Json::string($data, 'int'));
        self::assertNull(Json::string($data, 'empty'));
        self::assertNull(Json::string($data, 'float'));
        self::assertNull(Json::string($data, 'null'));
        self::assertNull(Json::string($data, 'list'));
        self::assertNull(Json::string($data, 'missing'));
    }
}
