<?php

namespace Acms\Plugins\Zoho\Services\Zoho\Migration;

use Field;

/**
 * LegacyFormConfig::convert() の結果
 */
class LegacyFormConfigResult
{
    /**
     * @param Field $config 変換後の設定（変換しなかった場合は元の設定のコピー）
     * @param bool $converted 設定に変更があったか
     * @param list<string> $warnings 自動で移せなかった設定の説明
     * @param list<string> $missingModules 項目一覧を取得できなかったタブ（空でなければ変換は中止している）
     */
    public function __construct(
        public Field $config,
        private bool $converted,
        public array $warnings = [],
        public array $missingModules = []
    ) {
    }

    /**
     * 設定に変更があったか（保存が必要か）
     */
    public function isConverted(): bool
    {
        return $this->converted;
    }
}
