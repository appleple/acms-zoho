<?php

declare(strict_types=1);

namespace Acms\Plugins\Zoho\Tests\Unit\Api;

use Acms\Plugins\Zoho\Services\Zoho\Api\RecordApi;
use Acms\TestingFramework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use ReflectionClass;
use ReflectionMethod;

/**
 * 送信する値のうち、Zoho 側の選択リストに無い値を見つける RecordApi の純粋ヘルパを固定する。
 *
 * 選択リスト検証を無効（ZOHO_PICKLIST_VALIDATION=false）にしたとき、この結果をもとに警告ログを出す。
 * 値そのものは変更せず、そのまま Zoho へ送る。
 */
final class RecordApiPickListTest extends TestCase
{
    /**
     * @param array<int, string>|null $allowedValues
     * @return array<int, string>
     */
    private function find(mixed $value, ?array $allowedValues): array
    {
        /** @var RecordApi $api */
        $api = (new ReflectionClass(RecordApi::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($api, 'findUnlistedPickListValues');

        return $method->invoke($api, $value, $allowedValues);
    }

    #[Test]
    #[TestDox('findUnlistedPickListValues: 単一選択で選択リストに無い値を返す')]
    public function itFindsUnlistedSingleValue(): void
    {
        $this->assertSame(['その他'], $this->find('その他', ['広告', '紹介']));
    }

    #[Test]
    #[TestDox('findUnlistedPickListValues: 選択リストにある値なら空配列を返す')]
    public function itReturnsEmptyWhenListed(): void
    {
        $this->assertSame([], $this->find('広告', ['広告', '紹介']));
    }

    #[Test]
    #[TestDox('findUnlistedPickListValues: 複数選択では選択リストに無い値だけを返す')]
    public function itFindsUnlistedValuesInMultiSelect(): void
    {
        $this->assertSame(['その他', '不明'], $this->find(['広告', 'その他', '不明'], ['広告', '紹介']));
    }

    #[Test]
    #[TestDox('findUnlistedPickListValues: 選択肢が分からない場合（古いキャッシュなど）は判定しない')]
    public function itSkipsWhenAllowedValuesUnknown(): void
    {
        $this->assertSame([], $this->find('その他', null));
    }

    #[Test]
    #[TestDox('findUnlistedPickListValues: 数値などの文字列以外の値は文字列として照合する')]
    public function itComparesAsString(): void
    {
        $this->assertSame([], $this->find(10, ['10', '20']));
        $this->assertSame(['30'], $this->find(30, ['10', '20']));
    }
}
