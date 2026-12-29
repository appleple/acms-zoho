<?php

declare(strict_types=1);

namespace Acms\Plugins\Zoho\Tests\Integration;

use Acms\Plugins\Zoho\Services\Zoho\Migration\LegacyFormConfig;
use Acms\Plugins\Zoho\Services\Zoho\Migration\LegacyFormConfigMigrator;
use Acms\TestingFramework\DatabaseTestCase;
use Field;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * コアの form テーブルに保存された 2 系形式のフォーム設定を、3 系形式へ書き換えて保存する処理を検証する。
 *
 * form_data は Field を直列化した文字列で、Zoho の設定は子フィールド「mail」に入っている。
 * 変換そのものは LegacyFormConfigTest（単体）で固定しているため、ここでは対象の選び方と保存だけを見る。
 * DatabaseTestCase がトランザクションで分離するため、入れた行はテスト後に残らない。
 */
final class LegacyFormConfigMigratorTest extends DatabaseTestCase
{
    /**
     * @param array<string, list<array<string, mixed>>> $fields
     */
    private function migrator(array $fields): LegacyFormConfigMigrator
    {
        return new LegacyFormConfigMigrator(
            new LegacyFormConfig(static fn (string $module): array => $fields[$module] ?? [])
        );
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function zohoFields(): array
    {
        return [
            'Leads' => [
                ['api_name' => 'Last_Name', 'field_label' => '姓', 'data_type' => 'text'],
                ['api_name' => 'Email', 'field_label' => 'メール', 'data_type' => 'email'],
            ],
        ];
    }

    /**
     * @param array<string, array<int, string>|string> $mailValues
     */
    private function insertForm(int $formId, int $blogId, array $mailValues): void
    {
        $mail = new Field();
        foreach ($mailValues as $key => $value) {
            $mail->set($key, $value);
        }
        $option = new Field();
        $data = new Field();
        $data->set('scope', 'local');
        $data->addChild('mail', $mail);
        $data->addChild('option', $option);

        $this->insertTestData('form', [
            'form_id' => $formId,
            'form_code' => 'zoho_migration_test_' . $formId,
            'form_name' => '移行テスト ' . $formId,
            'form_scope' => 'local',
            'form_log' => 1,
            'form_data' => acmsSerialize($data),
            'form_current_serial' => 0,
            'form_blog_id' => $blogId,
        ]);
    }

    private function loadMail(int $formId): Field
    {
        $row = $this->fetchTestData('form', ['form_id' => $formId]);
        self::assertNotNull($row);
        $data = acmsDangerUnserialize($row['form_data']);
        self::assertInstanceOf(Field::class, $data);

        return $data->getChild('mail');
    }

    /**
     * @return array<string, array<int, string>|string>
     */
    private function legacyMail(): array
    {
        return [
            'To' => ['info@example.com'],
            'zoho_void' => 'on',
            'zoho_form_group_index' => ['index'],
            'zoho_form_insert_scope' => ['Leads'],
            'zoho_form_update_scope' => ['Leads'],
            'zoho_form_unique_key' => ['メール'],
            'zoho_field_cms_key' => ['name', 'email'],
            'zoho_field_scope' => ['Leads', 'Leads'],
            'zoho_field_key' => ['姓', 'メール'],
            'zoho_field_insert' => ['true', 'true'],
            'zoho_field_update' => ['', 'true'],
        ];
    }

    #[Test]
    #[TestDox('2 系形式のフォーム設定を 3 系形式に書き換えて保存し、Zoho 以外の設定は保つ')]
    public function migratesLegacyFormAndSaves(): void
    {
        $this->insertForm(990001, BID, $this->legacyMail());

        $summary = $this->migrator($this->zohoFields())->migrate(BID);

        $this->assertSame([990001], $summary->convertedFormIds);
        $this->assertSame([], $summary->failedFormIds);
        $this->assertFalse($summary->connectionFailed);

        $mail = $this->loadMail(990001);
        $this->assertFalse(LegacyFormConfig::isLegacy($mail));
        $this->assertSame('[{"apiName":"Leads","moduleName":"","singularLabel":"Leads"}]', $mail->get('zoho_form_insert_scope'));
        $this->assertSame('Email', $mail->get('zoho_form_unique_key'));
        $this->assertSame(['name', 'email'], $mail->getArray('zoho_link_field_cms_field'));
        $this->assertFalse($mail->isExists('zoho_field_key'));
        $this->assertSame(['info@example.com'], $mail->getArray('To'));
        $this->assertSame('on', $mail->get('zoho_void'));
    }

    #[Test]
    #[TestDox('3 系形式のフォーム・Zoho 設定の無いフォーム・他のブログのフォームには触れない')]
    public function leavesOtherFormsUntouched(): void
    {
        $otherBlogId = $this->createTestBlog();
        $currentMail = [
            'zoho_form_group_index' => ['index'],
            'zoho_form_insert_scope' => ['[{"apiName":"Leads","moduleName":"Leads","singularLabel":"見込み客"}]'],
        ];
        $this->insertForm(990002, BID, $currentMail);
        $this->insertForm(990003, BID, ['To' => ['info@example.com']]);
        $this->insertForm(990004, $otherBlogId, $this->legacyMail());
        $before = [
            990002 => $this->fetchTestData('form', ['form_id' => 990002]),
            990003 => $this->fetchTestData('form', ['form_id' => 990003]),
            990004 => $this->fetchTestData('form', ['form_id' => 990004]),
        ];

        $summary = $this->migrator($this->zohoFields())->migrate(BID);

        $this->assertSame([], $summary->convertedFormIds);
        $this->assertSame([], $summary->failedFormIds);
        foreach ($before as $formId => $row) {
            $this->assertSame($row, $this->fetchTestData('form', ['form_id' => $formId]));
        }
    }

    #[Test]
    #[TestDox('Zoho の項目一覧を取得できないフォームは保存せず、失敗として返す')]
    public function reportsFailureWhenFieldsAreUnavailable(): void
    {
        $this->insertForm(990005, BID, $this->legacyMail());
        $before = $this->fetchTestData('form', ['form_id' => 990005]);

        $summary = $this->migrator([])->migrate(BID);

        $this->assertSame([], $summary->convertedFormIds);
        $this->assertSame([990005], $summary->failedFormIds);
        $this->assertTrue($summary->connectionFailed);
        $this->assertSame($before, $this->fetchTestData('form', ['form_id' => 990005]));
    }

    #[Test]
    #[TestDox('Zoho には接続できているが、設定されたタブが Zoho に無いフォームは、接続の失敗として扱わない')]
    public function unknownModuleIsNotConnectionFailure(): void
    {
        $this->insertForm(990007, BID, $this->legacyMail());
        $withUnknownModule = $this->legacyMail();
        $withUnknownModule['zoho_form_insert_scope'] = ['Typo'];
        $this->insertForm(990008, BID, $withUnknownModule);

        $summary = $this->migrator($this->zohoFields())->migrate(BID);

        $this->assertSame([990007], $summary->convertedFormIds);
        $this->assertSame([990008], $summary->failedFormIds);
        $this->assertFalse($summary->connectionFailed);
    }

    #[Test]
    #[TestDox('移行後にもう一度実行しても、保存し直さない')]
    public function secondRunDoesNothing(): void
    {
        $this->insertForm(990006, BID, $this->legacyMail());
        $migrator = $this->migrator($this->zohoFields());
        $migrator->migrate(BID);
        $afterFirst = $this->fetchTestData('form', ['form_id' => 990006]);

        $summary = $migrator->migrate(BID);

        $this->assertSame([], $summary->convertedFormIds);
        $this->assertSame([], $summary->failedFormIds);
        $this->assertSame($afterFirst, $this->fetchTestData('form', ['form_id' => 990006]));
    }
}
