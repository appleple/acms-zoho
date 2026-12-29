<?php

declare(strict_types=1);

namespace Acms\Plugins\Zoho\Tests\Unit\Migration;

use Acms\Plugins\Zoho\Services\Zoho\Builder\Record as RecordBuilder;
use Acms\Plugins\Zoho\Services\Zoho\Migration\LegacyFormConfig;
use Acms\Plugins\Zoho\Services\Zoho\Models\Record as RecordModel;
use Acms\TestingFramework\TestCase;
use Field;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Ver. 2 系で保存されたフォーム設定を Ver. 3 系の形式へ変換する LegacyFormConfig を固定する。
 *
 * 2 系は Zoho の項目を「表示名（ラベル）」で、タブをカンマ区切りで保存していた。
 * 3 系は API 名を含む JSON で保存するため、表示名 → API 名の対応（Zoho の項目一覧）が要る。
 * 項目一覧は引数の callable で受け取るので、ここでは Zoho に接続せず変換だけを検証する。
 */
final class LegacyFormConfigTest extends TestCase
{
    /**
     * FieldApi::getModuleFields() と同じ形の項目一覧。
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function zohoFields(): array
    {
        return [
            'Leads' => [
                ['api_name' => 'Last_Name', 'field_label' => '姓', 'data_type' => 'text'],
                ['api_name' => 'Email', 'field_label' => 'メール', 'data_type' => 'email'],
                ['api_name' => 'Company', 'field_label' => '会社', 'data_type' => 'text'],
            ],
            'Contacts' => [
                ['api_name' => 'Last_Name', 'field_label' => '姓', 'data_type' => 'text'],
                ['api_name' => 'Email', 'field_label' => 'メール', 'data_type' => 'email'],
            ],
            'Cases' => [
                ['api_name' => 'Subject', 'field_label' => '件名', 'data_type' => 'text'],
                ['api_name' => 'Email', 'field_label' => 'メール', 'data_type' => 'email'],
                ['api_name' => 'Related_To', 'field_label' => '連絡先名', 'data_type' => 'lookup'],
            ],
        ];
    }

    /**
     * @param array<string, list<array<string, mixed>>>|null $fields
     */
    private function converter(?array $fields = null): LegacyFormConfig
    {
        $fields ??= $this->zohoFields();

        return new LegacyFormConfig(static fn (string $module): array => $fields[$module] ?? []);
    }

    /**
     * @param array<string, array<int, string>|string> $values
     */
    private function field(array $values): Field
    {
        $field = new Field();
        foreach ($values as $key => $value) {
            $field->set($key, $value);
        }
        return $field;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function decode(string $json): array
    {
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded, "JSON ではありません: {$json}");
        return $decoded;
    }

    /**
     * 2 系で「見込み客へ追加・連絡先を更新、問い合わせを連絡先へ紐づける」と設定したフォーム。
     */
    private function legacyConfig(): Field
    {
        return $this->field([
            'zoho_form_group_index' => ['index', 'index'],
            'zoho_form_insert_scope' => ['Leads', 'Cases'],
            'zoho_form_update_scope' => ['Leads, Contacts', ''],
            'zoho_form_unique_key' => ['メール', ''],
            '@zoho_form_group' => ['zoho_form_insert_scope', 'zoho_form_update_scope', 'zoho_form_unique_key', 'zoho_form_group_index'],

            'zoho_field_cms_key' => ['name', 'email', 'subject'],
            'zoho_field_scope' => ['Leads,Contacts', 'Leads,Contacts,Cases', 'Cases'],
            'zoho_field_key' => ['姓', 'メール', '件名'],
            'zoho_field_insert' => ['true', 'true', 'true'],
            'zoho_field_update' => ['', 'true', ''],
            'zoho_form_index' => ['index', 'index', 'index'],
            '@zoho_field_group' => ['zoho_field_label', 'zoho_field_key', 'zoho_field_cms_key', 'zoho_field_scope', 'zoho_field_insert', 'zoho_field_update'],

            'zoho_related_scope' => ['Cases'],
            'zoho_related_lookup_id' => ['連絡先名'],
            'zoho_related_target_scope' => ['Contacts'],
            'zoho_related_compare_field' => ['メール'],
            '@zoho_related_group' => ['zoho_related_scope', 'zoho_related_target_scope', 'zoho_related_compare_field', 'zoho_related_lookup_id'],
        ]);
    }

    #[Test]
    #[TestDox('判定: 2 系形式（カンマ区切りのタブ・zoho_field_*・表示名のルックアップ）を 2 系と判定する')]
    public function detectsLegacyConfig(): void
    {
        $this->assertTrue(LegacyFormConfig::isLegacy($this->legacyConfig()));
        $this->assertTrue(LegacyFormConfig::isLegacy($this->field(['zoho_form_insert_scope' => ['Leads']])));
        $this->assertTrue(LegacyFormConfig::isLegacy($this->field(['zoho_field_key' => ['姓']])));
        $this->assertTrue(LegacyFormConfig::isLegacy($this->field(['zoho_related_lookup_id' => ['連絡先名']])));
        $this->assertTrue(LegacyFormConfig::isLegacy($this->field(['zoho_related_compare_field' => ['Email']])));
    }

    #[Test]
    #[TestDox('判定: 3 系形式の設定と、Zoho 設定の無いフォームは 2 系と判定しない')]
    public function doesNotDetectCurrentConfig(): void
    {
        $current = $this->field([
            'zoho_form_group_index' => ['index'],
            'zoho_form_insert_scope' => ['[{"apiName":"Leads","moduleName":"Leads","singularLabel":"見込み客"}]'],
            'zoho_form_update_scope' => [''],
            'zoho_form_unique_key' => ['Email'],
            'zoho_link_field_module_field' => ['{"apiName":"Last_Name","fieldName":"姓","dataType":"text"}'],
            'zoho_related_scope' => ['Cases'],
            'zoho_related_lookup_id' => ['{"apiName":"Related_To","fieldName":"連絡先名","dataType":"lookup"}'],
            'zoho_related_compare_field' => ['{"apiName":"Email","fieldName":"メール","dataType":"email"}'],
        ]);

        $this->assertFalse(LegacyFormConfig::isLegacy($current));
        $this->assertFalse(LegacyFormConfig::isLegacy(new Field()));
        $this->assertFalse(LegacyFormConfig::isLegacy($this->field(['To' => ['info@example.com']])));
    }

    #[Test]
    #[TestDox('送信ルール: カンマ区切りのタブを JSON 配列に、判定キーの表示名を API 名に変換する')]
    public function convertsSendRules(): void
    {
        $result = $this->converter()->convert($this->legacyConfig());
        $config = $result->config;

        $this->assertSame([], $result->missingModules);
        $this->assertSame(
            [['apiName' => 'Leads', 'moduleName' => '', 'singularLabel' => 'Leads']],
            $this->decode($config->get('zoho_form_insert_scope', '', 0))
        );
        $this->assertSame(
            [
                ['apiName' => 'Leads', 'moduleName' => '', 'singularLabel' => 'Leads'],
                ['apiName' => 'Contacts', 'moduleName' => '', 'singularLabel' => 'Contacts'],
            ],
            $this->decode($config->get('zoho_form_update_scope', '', 0))
        );
        $this->assertSame('Email', $config->get('zoho_form_unique_key', '', 0));
        $this->assertSame(
            [['apiName' => 'Cases', 'moduleName' => '', 'singularLabel' => 'Cases']],
            $this->decode($config->get('zoho_form_insert_scope', '', 1))
        );
        $this->assertSame('', $config->get('zoho_form_update_scope', '', 1));
        $this->assertSame(['index', 'index'], $config->getArray('zoho_form_group_index'));
    }

    #[Test]
    #[TestDox('フィールド対応: zoho_field_* を zoho_link_field_* に移し、旧キーを消す')]
    public function convertsFieldMappings(): void
    {
        $result = $this->converter()->convert($this->legacyConfig());
        $config = $result->config;

        $this->assertSame(['name', 'email', 'subject'], $config->getArray('zoho_link_field_cms_field'));
        // Field::getArray() は末尾の空文字を落とすため、固定値フラグは行ごとに確認する
        $this->assertSame('', $config->get('zoho_link_field_cms_field_fixed', '', 0));
        $this->assertSame('', $config->get('zoho_link_field_cms_field_fixed', '', 2));
        $this->assertSame(['on', 'on', 'on'], $config->getArray('zoho_link_field_insert'));
        $this->assertSame(['', 'on'], $config->getArray('zoho_link_field_update'));
        $this->assertSame(
            ['apiName' => 'Last_Name', 'fieldName' => '姓', 'dataType' => 'text'],
            $this->decode($config->get('zoho_link_field_module_field', '', 0))
        );
        $this->assertSame(
            [
                ['apiName' => 'Leads', 'moduleName' => '', 'singularLabel' => 'Leads'],
                ['apiName' => 'Contacts', 'moduleName' => '', 'singularLabel' => 'Contacts'],
            ],
            $this->decode($config->get('zoho_link_field_module', '', 0))
        );
        $this->assertSame(
            ['apiName' => 'Email', 'fieldName' => 'メール', 'dataType' => 'email'],
            $this->decode($config->get('zoho_link_field_module_field', '', 1))
        );
        $this->assertSame(
            [
                'zoho_link_field_cms_field',
                'zoho_link_field_cms_field_fixed',
                'zoho_link_field_module',
                'zoho_link_field_module_field',
                'zoho_link_field_insert',
                'zoho_link_field_update',
            ],
            $config->getArray('@zoho_link_field_group')
        );

        foreach (['zoho_field_cms_key', 'zoho_field_scope', 'zoho_field_key', 'zoho_field_insert', 'zoho_field_update', '@zoho_field_group'] as $legacyKey) {
            $this->assertFalse($config->isExists($legacyKey), "{$legacyKey} が残っています");
        }
        $this->assertFalse(LegacyFormConfig::isLegacy($config));
        $this->assertSame([], $result->warnings);
    }

    #[Test]
    #[TestDox('フィールド対応: 同じ表示名でもタブごとに API 名が違えば、API 名ごとの行に分ける')]
    public function splitsRowWhenApiNameDiffersPerModule(): void
    {
        $fields = [
            'Leads' => [['api_name' => 'Company', 'field_label' => '会社', 'data_type' => 'text']],
            'Contacts' => [['api_name' => 'Account_Label', 'field_label' => '会社', 'data_type' => 'text']],
        ];
        $legacy = $this->field([
            'zoho_field_cms_key' => ['company'],
            'zoho_field_scope' => ['Leads,Contacts'],
            'zoho_field_key' => ['会社'],
            'zoho_field_insert' => ['true'],
            'zoho_field_update' => ['true'],
        ]);

        $config = $this->converter($fields)->convert($legacy)->config;

        $this->assertSame(['company', 'company'], $config->getArray('zoho_link_field_cms_field'));
        $this->assertSame('Company', $this->decode($config->get('zoho_link_field_module_field', '', 0))['apiName']);
        $this->assertSame('Leads', $this->decode($config->get('zoho_link_field_module', '', 0))[0]['apiName']);
        $this->assertSame('Account_Label', $this->decode($config->get('zoho_link_field_module_field', '', 1))['apiName']);
        $this->assertSame('Contacts', $this->decode($config->get('zoho_link_field_module', '', 1))[0]['apiName']);
    }

    #[Test]
    #[TestDox('フィールド対応: 2 系のメモ（Note Title / Note Content）を 3 系のメモ項目に変換する')]
    public function convertsNoteFields(): void
    {
        $legacy = $this->field([
            'zoho_field_cms_key' => ['title', 'body'],
            'zoho_field_scope' => ['Leads', 'Leads'],
            'zoho_field_key' => ['Note Title', 'Note Content'],
            'zoho_field_insert' => ['true', 'true'],
            'zoho_field_update' => ['', ''],
        ]);

        $config = $this->converter()->convert($legacy)->config;

        $this->assertSame(
            ['apiName' => 'Note_Title', 'fieldName' => 'メモのタイトル', 'dataType' => 'note'],
            $this->decode($config->get('zoho_link_field_module_field', '', 0))
        );
        $this->assertSame(
            ['apiName' => 'Note_Content', 'fieldName' => 'メモの本文', 'dataType' => 'note'],
            $this->decode($config->get('zoho_link_field_module_field', '', 1))
        );
    }

    #[Test]
    #[TestDox('フィールド対応: Zoho に見つからない表示名の行は旧キーのまま残し、警告を返す')]
    public function keepsUnresolvedFieldRows(): void
    {
        $legacy = $this->field([
            'zoho_field_cms_key' => ['name', 'unknown'],
            'zoho_field_scope' => ['Leads', 'Leads'],
            'zoho_field_key' => ['姓', '存在しない項目'],
            'zoho_field_insert' => ['true', 'true'],
            'zoho_field_update' => ['', 'true'],
        ]);

        $result = $this->converter()->convert($legacy);
        $config = $result->config;

        $this->assertSame(['name'], $config->getArray('zoho_link_field_cms_field'));
        $this->assertSame(['unknown'], $config->getArray('zoho_field_cms_key'));
        $this->assertSame(['存在しない項目'], $config->getArray('zoho_field_key'));
        $this->assertSame(['Leads'], $config->getArray('zoho_field_scope'));
        $this->assertSame(['true'], $config->getArray('zoho_field_insert'));
        $this->assertSame(['true'], $config->getArray('zoho_field_update'));
        $this->assertCount(1, $result->warnings);
        $this->assertStringContainsString('存在しない項目', $result->warnings[0]);
    }

    #[Test]
    #[TestDox('フィールド対応: 2 系のグループ指定（@ で始まる行）は 3 系に機能が無いため残し、警告を返す')]
    public function keepsGroupRows(): void
    {
        $legacy = $this->field([
            'zoho_field_cms_key' => ['@members', 'name'],
            'zoho_field_scope' => ['Leads', 'Leads'],
            'zoho_field_key' => ['', '姓'],
            'zoho_field_insert' => ['true', 'true'],
            'zoho_field_update' => ['', ''],
        ]);

        $result = $this->converter()->convert($legacy);

        $this->assertSame(['name'], $result->config->getArray('zoho_link_field_cms_field'));
        $this->assertSame(['@members'], $result->config->getArray('zoho_field_cms_key'));
        $this->assertCount(1, $result->warnings);
        $this->assertStringContainsString('@members', $result->warnings[0]);
    }

    #[Test]
    #[TestDox('リレーショナル: 表示名を項目情報の JSON に変換し、CMS 側フィールドをフィールド対応から補う')]
    public function convertsRelatedSettings(): void
    {
        $config = $this->converter()->convert($this->legacyConfig())->config;

        $this->assertSame(['Cases'], $config->getArray('zoho_related_scope'));
        $this->assertSame(['Contacts'], $config->getArray('zoho_related_target_scope'));
        $this->assertSame(
            ['apiName' => 'Related_To', 'fieldName' => '連絡先名', 'dataType' => 'lookup'],
            $this->decode($config->get('zoho_related_lookup_id', '', 0))
        );
        $this->assertSame(
            ['apiName' => 'Email', 'fieldName' => 'メール', 'dataType' => 'email'],
            $this->decode($config->get('zoho_related_compare_field', '', 0))
        );
        $this->assertSame(['email'], $config->getArray('zoho_related_cms_field'));
        $this->assertContains('zoho_related_cms_field', $config->getArray('@zoho_related_group'));
    }

    #[Test]
    #[TestDox('リレーショナル: 3 系の画面で保存し直されて API 名の文字列になった値も JSON に直す')]
    public function convertsApiNameStringsInRelatedSettings(): void
    {
        $partlySaved = $this->field([
            'zoho_related_scope' => ['Cases'],
            'zoho_related_lookup_id' => ['Related_To'],
            'zoho_related_target_scope' => ['Contacts'],
            'zoho_related_compare_field' => ['Email'],
            'zoho_related_cms_field' => ['email'],
        ]);

        $result = $this->converter()->convert($partlySaved);

        $this->assertSame('Related_To', $this->decode($result->config->get('zoho_related_lookup_id', '', 0))['apiName']);
        $this->assertSame('Email', $this->decode($result->config->get('zoho_related_compare_field', '', 0))['apiName']);
        $this->assertSame(['email'], $result->config->getArray('zoho_related_cms_field'));
        $this->assertFalse(LegacyFormConfig::isLegacy($result->config));
    }

    #[Test]
    #[TestDox('リレーショナル: ルックアップが空の行（2 系の関連リスト）は変換せず残し、警告を返す')]
    public function keepsJunctionRelation(): void
    {
        $legacy = $this->field([
            'zoho_related_scope' => ['Cases'],
            'zoho_related_lookup_id' => [''],
            'zoho_related_target_scope' => ['Contacts'],
            'zoho_related_compare_field' => ['メール'],
        ]);

        $result = $this->converter()->convert($legacy);

        $this->assertSame('', $result->config->get('zoho_related_lookup_id', '', 0));
        $this->assertCount(1, $result->warnings);
        $this->assertStringContainsString('関連リスト', $result->warnings[0]);
    }

    #[Test]
    #[TestDox('リレーショナル: Zoho に見つからない表示名はそのまま残し、警告を返す')]
    public function keepsUnresolvedRelatedLabels(): void
    {
        $legacy = $this->field([
            'zoho_related_scope' => ['Cases'],
            'zoho_related_lookup_id' => ['存在しないルックアップ'],
            'zoho_related_target_scope' => ['Contacts'],
            'zoho_related_compare_field' => ['メール'],
        ]);

        $result = $this->converter()->convert($legacy);

        $this->assertSame('存在しないルックアップ', $result->config->get('zoho_related_lookup_id', '', 0));
        $this->assertSame('Email', $this->decode($result->config->get('zoho_related_compare_field', '', 0))['apiName']);
        $this->assertNotSame([], $result->warnings);
        $this->assertStringContainsString('存在しないルックアップ', implode("\n", $result->warnings));
    }

    #[Test]
    #[TestDox('項目一覧を取得できないタブがあれば、何も変換せず不足タブを返す')]
    public function abortsWhenFieldsAreUnavailable(): void
    {
        $fields = $this->zohoFields();
        unset($fields['Contacts']);
        $legacy = $this->legacyConfig();

        $result = $this->converter($fields)->convert($legacy);

        $this->assertSame(['Contacts'], $result->missingModules);
        $this->assertFalse($result->isConverted());
        $this->assertSame('Leads', $result->config->get('zoho_form_insert_scope', '', 0));
        $this->assertSame(['name', 'email', 'subject'], $result->config->getArray('zoho_field_cms_key'));
    }

    #[Test]
    #[TestDox('変換は元の設定を書き換えず、Zoho 以外の設定（宛先など）を保つ')]
    public function keepsOtherSettingsAndOriginal(): void
    {
        $legacy = $this->legacyConfig();
        $legacy->set('To', ['info@example.com']);
        $legacy->set('zoho_void', 'on');

        $result = $this->converter()->convert($legacy);

        $this->assertTrue($result->isConverted());
        $this->assertSame(['info@example.com'], $result->config->getArray('To'));
        $this->assertSame('on', $result->config->get('zoho_void'));
        $this->assertSame('Leads', $legacy->get('zoho_form_insert_scope', '', 0));
        $this->assertTrue($legacy->isExists('zoho_field_key'));
    }

    #[Test]
    #[TestDox('変換済みの設定をもう一度変換しても変わらない')]
    public function isIdempotent(): void
    {
        $once = $this->converter()->convert($this->legacyConfig())->config;
        $twice = $this->converter()->convert($once);

        $this->assertFalse($twice->isConverted());
        $this->assertSame($once->serialize(), $twice->config->serialize());
    }

    #[Test]
    #[TestDox('変換後の設定から、3 系のビルダーが 2 系と同じ送信内容のレコードを組み立てる')]
    public function convertedConfigBuildsExpectedRecords(): void
    {
        $config = $this->converter()->convert($this->legacyConfig())->config;
        $form = $this->field(['name' => 'Yamada', 'email' => 'a@example.com', 'subject' => '問い合わせ']);

        $builder = new RecordBuilder($form, $config);
        $builder->modulePriority = [];
        $records = $builder->buildRecords();

        $summary = array_map(
            static fn (RecordModel $record): string => $record->getModuleApiName() . '/' . $record->getType(),
            $records
        );
        $this->assertSame(['Leads/insert', 'Contacts/update', 'Cases/insert'], $summary);

        $leads = $records[0];
        $this->assertSame('Email', $leads->getUniqueKey());
        $this->assertSame('Yamada', $leads->getField('Last_Name'));
        $this->assertSame('a@example.com', $leads->getField('Email'));

        $contacts = $records[1];
        $this->assertSame('Email', $contacts->getUniqueKey());
        $this->assertSame('a@example.com', $contacts->getField('Email'));
        // 「姓」は 2 系で update が無効だったので、更新レコードには含めない。
        $this->assertNull($contacts->getField('Last_Name'));

        $cases = $records[2];
        $this->assertSame('問い合わせ', $cases->getField('Subject'));
        // ルックアップには比較値（メール）が入り、送信時に連絡先の ID へ解決される。
        $this->assertSame('a@example.com', $cases->getField('Related_To'));
        $this->assertSame(['Cases' => ['Contacts']], $builder->getDependencyMap());
    }
}
