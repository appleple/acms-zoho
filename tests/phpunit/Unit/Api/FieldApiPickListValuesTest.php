<?php

declare(strict_types=1);

namespace Acms\Plugins\Zoho\Tests\Unit\Api;

use Acms\Plugins\Zoho\Services\Zoho\Api\FieldApi;
use Acms\TestingFramework\TestCase;
use com\zoho\crm\api\fields\PickListValue;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use ReflectionClass;
use ReflectionMethod;

/**
 * Zoho のフィールド定義から、選択リストの選択肢（照合用の値の一覧）を取り出す FieldApi の純粋ヘルパを固定する。
 *
 * HTTP を伴わないロジックだが private のため、Client を必要とするコンストラクタを避けて
 * newInstanceWithoutConstructor でインスタンス化し、Reflection で直接叩く。
 */
final class FieldApiPickListValuesTest extends TestCase
{
    /**
     * @param array<int, PickListValue>|null $pickListValues
     * @return array<int, string>|null
     */
    private function extract(?string $dataType, ?array $pickListValues): ?array
    {
        /** @var FieldApi $api */
        $api = (new ReflectionClass(FieldApi::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($api, 'extractPickListValues');

        return $method->invoke($api, $dataType, $pickListValues);
    }

    private function pickListValue(string $displayValue, string $actualValue): PickListValue
    {
        $pickListValue = new PickListValue();
        $pickListValue->setDisplayValue($displayValue);
        $pickListValue->setActualValue($actualValue);

        return $pickListValue;
    }

    #[Test]
    #[TestDox('extractPickListValues: 選択リストの表示値と実際の値を重複なく返す')]
    public function itReturnsDisplayAndActualValues(): void
    {
        // Arrange
        $pickListValues = [
            $this->pickListValue('広告', '広告'),
            $this->pickListValue('紹介', 'Referral'),
        ];

        // Act
        $result = $this->extract('picklist', $pickListValues);

        // Assert
        $this->assertSame(['広告', '紹介', 'Referral'], $result);
    }

    #[Test]
    #[TestDox('extractPickListValues: 複数選択リストも対象にする')]
    public function itSupportsMultiSelectPickList(): void
    {
        $result = $this->extract('multiselectpicklist', [$this->pickListValue('A', 'A')]);

        $this->assertSame(['A'], $result);
    }

    #[Test]
    #[TestDox('extractPickListValues: 選択リスト以外の型や、選択肢を取得できない場合は null')]
    public function itReturnsNullWhenNotPickList(): void
    {
        $this->assertNull($this->extract('text', [$this->pickListValue('A', 'A')]));
        $this->assertNull($this->extract(null, [$this->pickListValue('A', 'A')]));
        $this->assertNull($this->extract('picklist', null));
        $this->assertNull($this->extract('picklist', []));
    }
}
