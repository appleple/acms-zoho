<?php

namespace Acms\Plugins\Zoho\Services\Zoho\Migration;

/**
 * LegacyFormConfigMigrator::migrate() の結果
 */
class LegacyFormConfigSummary
{
    /**
     * @param list<int> $convertedFormIds 3 系形式に書き換えて保存したフォーム
     * @param list<int> $failedFormIds Zoho の項目一覧を取得できず、変換を見送ったフォーム
     * @param bool $connectionFailed 見送りの原因が Zoho への接続（項目一覧を 1 つも取得できない）か。
     *        false で見送りがある場合は、設定されたタブが Zoho に無いなど設定側の問題で、やり直しても変わらない
     */
    public function __construct(
        public array $convertedFormIds = [],
        public array $failedFormIds = [],
        public bool $connectionFailed = false
    ) {
    }
}
