<?php

declare(strict_types=1);

namespace Acms\Plugins\Zoho\Tests\Unit;

use Acms\Plugins\Zoho\Services\Zoho\Client;
use Acms\TestingFramework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * 環境変数 ZOHO_PICKLIST_VALIDATION の値から、Zoho SDK の選択リスト検証（pickListValidation）を
 * 有効にするかどうかを決める Client の振る舞いを固定する。
 *
 * 何を保証するか:
 *  - 未設定・空・解釈できない値は true（従来どおり SDK が選択リスト外の値をエラーにする）
 *  - false / 0 / off / no（大文字・前後の空白を許容）のときだけ false になる
 */
final class ClientPickListValidationTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function pickListValidationCases(): array
    {
        return [
            'true' => ['true', true],
            '数値の 1' => ['1', true],
            'on' => ['on', true],
            'yes' => ['yes', true],
            '空は true' => ['', true],
            '空白だけは true' => ['   ', true],
            '解釈できない値は true' => ['unknown', true],
            'false' => ['false', false],
            '数値の 0' => ['0', false],
            'off' => ['off', false],
            'no' => ['no', false],
            '大文字・空白は正規化される' => ['  FALSE ', false],
            '大文字の Off' => ['Off', false],
        ];
    }

    #[Test]
    #[TestDox('sanitizePickListValidation: 環境変数の値を真偽値に正規化する')]
    #[DataProvider('pickListValidationCases')]
    public function itSanitizesPickListValidation(string $value, bool $expected): void
    {
        $this->assertSame($expected, Client::sanitizePickListValidation($value));
    }

    #[Test]
    #[TestDox('isPickListValidationEnabled: 環境変数未設定なら true を返す')]
    public function pickListValidationIsEnabledByDefault(): void
    {
        // ZOHO_PICKLIST_VALIDATION が未設定のテスト環境では既定値（true）を返す。
        $this->assertTrue(Client::isPickListValidationEnabled());
    }
}
