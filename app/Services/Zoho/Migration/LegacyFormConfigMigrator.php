<?php

namespace Acms\Plugins\Zoho\Services\Zoho\Migration;

use Acms\Services\Facades\Database;
use Acms\Services\Facades\Logger;
use Field;
use SQL;

/**
 * ブログ内のフォームに残っている Ver. 2 系形式の設定を、Ver. 3 系形式へ書き換えて保存する
 */
class LegacyFormConfigMigrator
{
    public function __construct(private LegacyFormConfig $converter)
    {
    }

    /**
     * Zoho の接続設定はブログごとのため、指定したブログのフォームだけを対象にする
     */
    public function migrate(int $blogId): LegacyFormConfigSummary
    {
        $summary = new LegacyFormConfigSummary();

        foreach ($this->findForms($blogId) as $row) {
            $formId = (int) $row['form_id'];
            $data = acmsDangerUnserialize((string) $row['form_data']);
            if (!$data instanceof Field || !$data->isChildExists('mail')) {
                continue;
            }
            $mail = $data->getChild('mail');
            if (!LegacyFormConfig::isLegacy($mail)) {
                continue;
            }

            $context = ['formId' => $formId, 'formCode' => $row['form_code']];
            $result = $this->converter->convert($mail);

            if ($result->missingModules !== []) {
                $summary->failedFormIds[] = $formId;
                Logger::warning('【Zoho plugin】Zoho の項目一覧を取得できないため、フォーム設定の移行を見送りました。', $context + [
                    'modules' => $result->missingModules,
                ]);
                continue;
            }
            if ($result->warnings !== []) {
                Logger::warning('【Zoho plugin】フォーム設定の一部を自動で移行できませんでした。', $context + [
                    'warnings' => $result->warnings,
                ]);
            }
            if (!$result->isConverted()) {
                continue;
            }

            $data->removeChild('mail');
            $data->addChild('mail', $result->config);
            $this->saveFormData($formId, $blogId, $data);
            $summary->convertedFormIds[] = $formId;
            Logger::info('【Zoho plugin】フォーム設定を Ver. 3 系の形式に移行しました。', $context);
        }

        $summary->connectionFailed = $summary->failedFormIds !== [] && !$this->converter->hasFetchedFields();

        return $summary;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function findForms(int $blogId): array
    {
        $sql = SQL::newSelect('form');
        $sql->addSelect('form_id');
        $sql->addSelect('form_code');
        $sql->addSelect('form_data');
        $sql->addWhereOpr('form_blog_id', $blogId);
        $sql->addOrder('form_id', 'ASC');
        $rows = Database::query($sql->get(dsn()), 'all');

        return is_array($rows) ? $rows : [];
    }

    private function saveFormData(int $formId, int $blogId, Field $data): void
    {
        $sql = SQL::newUpdate('form');
        $sql->addUpdate('form_data', acmsSerialize($data));
        $sql->addWhereOpr('form_id', $formId);
        $sql->addWhereOpr('form_blog_id', $blogId);
        Database::query($sql->get(dsn()), 'exec');
    }
}
