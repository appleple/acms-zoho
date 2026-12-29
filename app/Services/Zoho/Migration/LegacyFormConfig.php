<?php

namespace Acms\Plugins\Zoho\Services\Zoho\Migration;

use Field;

/**
 * Ver. 2 系で保存されたフォーム設定を Ver. 3 系の形式へ変換する
 *
 * 2 系は Zoho の項目を表示名（ラベル）で、タブをカンマ区切りで保存していた。
 * 3 系は API 名を含む JSON で保存するため、キー名が同じ設定（送信ルール・リレーショナル）は
 * 画面に残るのに送信では使われず、キー名が変わった設定（フィールド対応）は表示されない。
 *
 * Zoho への通信はここでは行わない。項目一覧は callable で受け取る。
 */
class LegacyFormConfig
{
    private const SEND_RULE_SCOPE_KEYS = ['zoho_form_insert_scope', 'zoho_form_update_scope'];

    private const LEGACY_FIELD_KEYS = [
        'zoho_field_cms_key',
        'zoho_field_scope',
        'zoho_field_key',
        'zoho_field_insert',
        'zoho_field_update',
    ];

    private const LINK_FIELD_KEYS = [
        'zoho_link_field_cms_field',
        'zoho_link_field_cms_field_fixed',
        'zoho_link_field_module',
        'zoho_link_field_module_field',
        'zoho_link_field_insert',
        'zoho_link_field_update',
    ];

    private const RELATED_FIELD_KEYS = ['zoho_related_lookup_id', 'zoho_related_compare_field'];

    /**
     * Zoho の項目ではなく本プラグインが扱うメモ。2 系は「Note Title」「Note Content」という名前で指定していた。
     */
    private const NOTE_FIELDS = [
        'Note Title' => ['api_name' => 'Note_Title', 'field_label' => 'メモのタイトル', 'data_type' => 'note'],
        'Note Content' => ['api_name' => 'Note_Content', 'field_label' => 'メモの本文', 'data_type' => 'note'],
    ];

    /**
     * @var callable(string): array<int, array<string, mixed>>
     */
    private $fieldsProvider;

    /**
     * @var array<string, array<int, array<string, mixed>>>
     */
    private array $fieldsCache = [];

    /**
     * @var list<string>
     */
    private array $warnings = [];

    /**
     * @param callable(string): array<int, array<string, mixed>> $fieldsProvider
     *        タブの API 名を受け取り、FieldApi::getModuleFields() と同じ形の項目一覧を返す。取得できなければ空配列。
     */
    public function __construct(callable $fieldsProvider)
    {
        $this->fieldsProvider = $fieldsProvider;
    }

    /**
     * 項目一覧を 1 つでも取得できたか。1 つも取得できなければ、Zoho に接続できていないとみなせる
     */
    public function hasFetchedFields(): bool
    {
        foreach ($this->fieldsCache as $fields) {
            if ($fields !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * 2 系形式の値が残っているか
     */
    public static function isLegacy(Field $config): bool
    {
        foreach (['zoho_field_key', 'zoho_field_cms_key'] as $key) {
            if (self::nonEmptyValues($config, $key) !== []) {
                return true;
            }
        }
        foreach (self::SEND_RULE_SCOPE_KEYS as $key) {
            foreach (self::nonEmptyValues($config, $key) as $value) {
                if (!self::isJsonArray($value)) {
                    return true;
                }
            }
        }
        foreach (self::RELATED_FIELD_KEYS as $key) {
            foreach (self::nonEmptyValues($config, $key) as $value) {
                if (!self::isJsonArray($value)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 2 系形式の設定を 3 系形式へ変換する。元の設定は書き換えない。
     */
    public function convert(Field $source): LegacyFormConfigResult
    {
        $config = new Field($source, true);
        if (!self::isLegacy($config)) {
            return new LegacyFormConfigResult($config, false);
        }

        // 一部のタブだけ変換すると、同じ行のタブ間で API 名の対応が崩れる。取得できないタブがあれば全体を見送る
        $missingModules = $this->findMissingModules($config);
        if ($missingModules !== []) {
            return new LegacyFormConfigResult($config, false, [], $missingModules);
        }

        $this->warnings = [];
        $before = $config->serialize();
        $legacyRows = $this->legacyFieldRows($config);

        $this->convertSendRules($config, $legacyRows !== []);
        $this->convertRelatedSettings($config, $legacyRows);
        $this->convertFieldMappings($config, $legacyRows);

        return new LegacyFormConfigResult($config, $config->serialize() !== $before, $this->warnings);
    }

    /**
     * 送信ルール（タブごとの追加・更新）
     */
    private function convertSendRules(Field $config, bool $hasLegacyFieldRows): void
    {
        $count = max(
            count($config->getArray('zoho_form_group_index')),
            count($config->getArray('zoho_form_insert_scope')),
            count($config->getArray('zoho_form_update_scope'))
        );
        if ($count === 0) {
            return;
        }

        $values = ['zoho_form_insert_scope' => [], 'zoho_form_update_scope' => [], 'zoho_form_unique_key' => []];
        for ($i = 0; $i < $count; $i++) {
            $isLegacyRow = $hasLegacyFieldRows;
            $modules = [];
            foreach (array_reverse(self::SEND_RULE_SCOPE_KEYS) as $key) {
                $raw = $config->get($key, '', $i);
                if ($raw !== '' && !self::isJsonArray($raw)) {
                    $isLegacyRow = true;
                    $names = self::splitModules($raw);
                    $modules = array_merge($modules, $names);
                    $raw = self::modulesJson($names);
                } else {
                    $modules = array_merge($modules, self::moduleNamesFromJson($raw));
                }
                $values[$key][$i] = $raw;
            }

            // 判定キーは 2 系も 3 系も素の文字列のため、2 系の行と分かる場合だけ表示名として読み替える
            $uniqueKey = $config->get('zoho_form_unique_key', '', $i);
            if ($isLegacyRow && $uniqueKey !== '') {
                $field = $this->resolveFieldInModules($modules, $uniqueKey);
                if ($field === null) {
                    $this->warnings[] = "送信ルールの判定キー「{$uniqueKey}」が Zoho の項目に見つからないため、そのまま残しました。";
                } else {
                    $uniqueKey = (string) $field['api_name'];
                }
            }
            $values['zoho_form_unique_key'][$i] = $uniqueKey;
        }

        foreach ($values as $key => $list) {
            ksort($list);
            $config->set($key, array_values($list));
        }
    }

    /**
     * リレーショナル設定
     *
     * @param list<array{cmsKey: string, modules: list<string>, label: string, insert: bool, update: bool}> $legacyRows
     */
    private function convertRelatedSettings(Field $config, array $legacyRows): void
    {
        $scopes = $config->getArray('zoho_related_scope');
        if ($scopes === []) {
            return;
        }

        $lookupIds = [];
        $compareFields = [];
        $cmsFields = [];
        foreach (array_values($scopes) as $i => $scope) {
            $scope = trim((string) $scope);
            $targetScope = trim($config->get('zoho_related_target_scope', '', $i));
            $lookupId = $config->get('zoho_related_lookup_id', '', $i);
            $compareField = $config->get('zoho_related_compare_field', '', $i);
            $cmsField = $config->get('zoho_related_cms_field', '', $i);
            $compareLabel = self::isJsonArray($compareField) ? '' : $compareField;

            if ($lookupId === '') {
                if ($scope !== '' || $targetScope !== '') {
                    $this->warnings[] = "リレーショナル設定「{$scope} → {$targetScope}」はルックアップ ID が空です。"
                        . '2 系の関連リストによる紐づけは 3 系に無いため、変換していません。';
                }
            } elseif (!self::isJsonArray($lookupId)) {
                $lookupId = $this->convertRelatedField($scope, $lookupId, 'ルックアップ ID');
            }
            if ($compareField !== '' && !self::isJsonArray($compareField)) {
                $compareField = $this->convertRelatedField($targetScope, $compareField, '比較フィールド');
            }

            // 2 系は「比較フィールドの値が両方のレコードで一致したら紐づける」方式だった。
            // 3 系は CMS 側フィールドの値で関連先を検索するため、比較フィールドに対応づけられた CMS フィールドを補う
            if ($cmsField === '' && $compareLabel !== '' && $lookupId !== '') {
                $cmsField = $this->findCmsKey($legacyRows, $compareLabel, $scope)
                    ?? $this->findCmsKey($legacyRows, $compareLabel, $targetScope)
                    ?? '';
                if ($cmsField === '') {
                    $this->warnings[] = "リレーショナル設定「{$scope} → {$targetScope}」の a-blog cms 側フィールドを特定できませんでした。"
                        . '設定画面で指定してください。';
                }
            }

            $lookupIds[] = $lookupId;
            $compareFields[] = $compareField;
            $cmsFields[] = $cmsField;
        }

        $config->set('zoho_related_lookup_id', $lookupIds);
        $config->set('zoho_related_compare_field', $compareFields);
        $config->set('zoho_related_cms_field', $cmsFields);

        $group = $config->getArray('@zoho_related_group');
        if ($group !== [] && !in_array('zoho_related_cms_field', $group, true)) {
            $group[] = 'zoho_related_cms_field';
            $config->set('@zoho_related_group', array_values($group));
        }
    }

    /**
     * フィールド対応（zoho_field_* → zoho_link_field_*）
     *
     * @param list<array{cmsKey: string, modules: list<string>, label: string, insert: bool, update: bool}> $legacyRows
     */
    private function convertFieldMappings(Field $config, array $legacyRows): void
    {
        if ($legacyRows === []) {
            return;
        }

        $linkRows = [];
        $remaining = [];
        foreach ($legacyRows as $row) {
            if (str_starts_with($row['cmsKey'], '@')) {
                $this->warnings[] = "フィールド対応「{$row['cmsKey']}」はフィールドグループの指定です。"
                    . '3 系には相当する機能が無いため、変換していません。';
                $remaining[] = $row;
                continue;
            }
            if ($row['label'] === '' || $row['modules'] === []) {
                $this->warnings[] = "フィールド対応「{$row['cmsKey']}」は Zoho の項目またはタブが空のため、変換していません。";
                $remaining[] = $row;
                continue;
            }

            // 同じ表示名でもタブごとに API 名が違うことがあるため、API 名ごとに行をまとめる
            $byApiName = [];
            $unresolved = [];
            foreach ($row['modules'] as $module) {
                $field = $this->resolveField($module, $row['label']);
                if ($field === null) {
                    $unresolved[] = $module;
                    continue;
                }
                $apiName = (string) $field['api_name'];
                $byApiName[$apiName] ??= ['field' => $field, 'modules' => []];
                $byApiName[$apiName]['modules'][] = $module;
            }

            foreach ($byApiName as $entry) {
                $linkRows[] = [
                    'zoho_link_field_cms_field' => $row['cmsKey'],
                    'zoho_link_field_cms_field_fixed' => '',
                    'zoho_link_field_module' => self::modulesJson($entry['modules']),
                    'zoho_link_field_module_field' => self::fieldJson($entry['field']),
                    'zoho_link_field_insert' => $row['insert'] ? 'on' : '',
                    'zoho_link_field_update' => $row['update'] ? 'on' : '',
                ];
            }
            if ($unresolved !== []) {
                $this->warnings[] = "フィールド対応「{$row['cmsKey']}」の項目「{$row['label']}」が Zoho のタブ（"
                    . implode(', ', $unresolved) . '）に見つからないため、変換していません。';
                $row['modules'] = $unresolved;
                $remaining[] = $row;
            }
        }

        if ($linkRows !== []) {
            // 3 系の行が既にあれば、その後ろに足す
            $existingCount = count($config->getArray('zoho_link_field_module_field'));
            foreach (self::LINK_FIELD_KEYS as $key) {
                $values = [];
                for ($i = 0; $i < $existingCount; $i++) {
                    $values[] = $config->get($key, '', $i);
                }
                foreach ($linkRows as $linkRow) {
                    $values[] = $linkRow[$key];
                }
                $config->set($key, $values);
            }
            $config->set('@zoho_link_field_group', self::LINK_FIELD_KEYS);
        }

        $this->replaceLegacyFieldRows($config, $remaining);
    }

    /**
     * 変換できなかった行だけを旧キーに残す。すべて変換できたら旧キーを消す
     *
     * @param list<array{cmsKey: string, modules: list<string>, label: string, insert: bool, update: bool}> $remaining
     */
    private function replaceLegacyFieldRows(Field $config, array $remaining): void
    {
        if ($remaining === []) {
            foreach (self::LEGACY_FIELD_KEYS as $key) {
                $config->delete($key);
            }
            $config->delete('zoho_field_label');
            $config->delete('@zoho_field_group');
            return;
        }

        $config->set('zoho_field_cms_key', array_column($remaining, 'cmsKey'));
        $config->set('zoho_field_key', array_column($remaining, 'label'));
        $config->set('zoho_field_scope', array_map(
            static fn (array $row): string => implode(',', $row['modules']),
            $remaining
        ));
        $config->set('zoho_field_insert', array_map(static fn (array $row): string => $row['insert'] ? 'true' : '', $remaining));
        $config->set('zoho_field_update', array_map(static fn (array $row): string => $row['update'] ? 'true' : '', $remaining));
    }

    /**
     * @return list<array{cmsKey: string, modules: list<string>, label: string, insert: bool, update: bool}>
     */
    private function legacyFieldRows(Field $config): array
    {
        $count = max(
            count($config->getArray('zoho_field_cms_key')),
            count($config->getArray('zoho_field_key'))
        );

        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $cmsKey = trim($config->get('zoho_field_cms_key', '', $i));
            $label = trim($config->get('zoho_field_key', '', $i));
            if ($cmsKey === '' && $label === '') {
                continue;
            }
            $rows[] = [
                'cmsKey' => $cmsKey,
                'modules' => self::splitModules($config->get('zoho_field_scope', '', $i)),
                'label' => $label,
                'insert' => (bool) $config->get('zoho_field_insert', '', $i),
                'update' => (bool) $config->get('zoho_field_update', '', $i),
            ];
        }

        return $rows;
    }

    /**
     * 変換に使うタブのうち、項目一覧を取得できないもの
     *
     * @return list<string>
     */
    private function findMissingModules(Field $config): array
    {
        $modules = [];
        foreach (self::SEND_RULE_SCOPE_KEYS as $key) {
            foreach (self::nonEmptyValues($config, $key) as $value) {
                $names = self::isJsonArray($value) ? self::moduleNamesFromJson($value) : self::splitModules($value);
                $modules = array_merge($modules, $names);
            }
        }
        foreach (self::nonEmptyValues($config, 'zoho_field_scope') as $value) {
            $modules = array_merge($modules, self::splitModules($value));
        }
        foreach (['zoho_related_scope', 'zoho_related_target_scope'] as $key) {
            foreach (self::nonEmptyValues($config, $key) as $value) {
                $modules[] = trim($value);
            }
        }

        $missing = [];
        foreach (array_unique($modules) as $module) {
            if ($module !== '' && $this->fieldsOf($module) === []) {
                $missing[] = $module;
            }
        }

        return $missing;
    }

    private function convertRelatedField(string $module, string $name, string $columnLabel): string
    {
        $field = $module === '' ? null : $this->resolveField($module, $name);
        if ($field === null) {
            $this->warnings[] = "リレーショナル設定の{$columnLabel}「{$name}」が Zoho のタブ（{$module}）に見つからないため、そのまま残しました。";
            return $name;
        }

        return self::fieldJson($field);
    }

    /**
     * @param list<array{cmsKey: string, modules: list<string>, label: string, insert: bool, update: bool}> $legacyRows
     */
    private function findCmsKey(array $legacyRows, string $label, string $module): ?string
    {
        foreach ($legacyRows as $row) {
            if ($row['label'] === $label && $row['cmsKey'] !== '' && in_array($module, $row['modules'], true)) {
                return $row['cmsKey'];
            }
        }

        return null;
    }

    /**
     * @param list<string> $modules
     * @return array<string, mixed>|null
     */
    private function resolveFieldInModules(array $modules, string $name): ?array
    {
        foreach ($modules as $module) {
            $field = $this->resolveField($module, $name);
            if ($field !== null) {
                return $field;
            }
        }

        return null;
    }

    /**
     * 表示名から項目を探す。3 系の画面で保存し直されて API 名になっている値にも対応するため、API 名でも探す
     *
     * @return array<string, mixed>|null
     */
    private function resolveField(string $module, string $name): ?array
    {
        $name = trim($name);
        if (isset(self::NOTE_FIELDS[$name])) {
            return self::NOTE_FIELDS[$name];
        }

        $fields = $this->fieldsOf($module);
        foreach (['field_label', 'api_name'] as $column) {
            foreach ($fields as $field) {
                if (($field[$column] ?? null) === $name && (string) ($field['api_name'] ?? '') !== '') {
                    return $field;
                }
            }
        }
        foreach (self::NOTE_FIELDS as $noteField) {
            if ($noteField['api_name'] === $name) {
                return $noteField;
            }
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fieldsOf(string $module): array
    {
        if (!array_key_exists($module, $this->fieldsCache)) {
            $this->fieldsCache[$module] = ($this->fieldsProvider)($module);
        }

        return $this->fieldsCache[$module];
    }

    /**
     * @return list<string>
     */
    private static function nonEmptyValues(Field $config, string $key): array
    {
        $values = [];
        foreach ($config->getArray($key) as $value) {
            if (is_string($value) && trim($value) !== '') {
                $values[] = $value;
            }
        }

        return $values;
    }

    private static function isJsonArray(string $value): bool
    {
        return is_array(json_decode($value, true));
    }

    /**
     * @return list<string>
     */
    private static function splitModules(string $value): array
    {
        return array_values(array_filter(
            array_map(trim(...), explode(',', $value)),
            static fn (string $name): bool => $name !== ''
        ));
    }

    /**
     * @return list<string>
     */
    private static function moduleNamesFromJson(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }

        $names = [];
        foreach ($decoded as $module) {
            $name = is_array($module) ? ($module['apiName'] ?? '') : $module;
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * 設定画面のタブ選択が保存する形式。表示名は画面がタブ一覧の取得後に補う
     *
     * @param list<string> $modules
     */
    private static function modulesJson(array $modules): string
    {
        return self::encode(array_map(
            static fn (string $module): array => ['apiName' => $module, 'moduleName' => '', 'singularLabel' => $module],
            array_values(array_unique($modules))
        ));
    }

    /**
     * 設定画面の項目選択が保存する形式
     *
     * @param array<string, mixed> $field
     */
    private static function fieldJson(array $field): string
    {
        return self::encode([
            'apiName' => $field['api_name'],
            'fieldName' => $field['field_label'] ?? $field['api_name'],
            'dataType' => $field['data_type'] ?? null,
        ]);
    }

    /**
     * @param array<int|string, mixed> $data
     */
    private static function encode(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE);
    }
}
