<?php

namespace Acms\Plugins\Zoho\Services\Zoho\Api;

use Acms\Services\Facades\Logger;
use Acms\Services\Facades\Common;
use Acms\Plugins\Zoho\Services\Zoho\Api as ZohoApi;
use Acms\Services\Facades\Cache;
use com\zoho\crm\api\HeaderMap;
use com\zoho\crm\api\ParameterMap;
use com\zoho\crm\api\fields\ResponseWrapper as FieldsResponseWrapper;
use com\zoho\crm\api\fields\FieldsOperations;
use com\zoho\crm\api\fields\APIException;
use com\zoho\crm\api\fields\GetFieldsParam;

class FieldApi extends ApiBase
{
    /**
     * モジュールフィールド情報を取得する
     *
     * @param string $moduleApiName モジュールAPI名
     * @return array フィールド情報の配列
     */
    public function getModuleFields(string $moduleApiName): array
    {
        try {
            $cache = Cache::module();
            $cacheKey = 'zoho-module-fields-' . $moduleApiName;

            if ($cache->has($cacheKey)) {
                return $cache->get($cacheKey);
            }
        } catch (\Exception $e) {
            Logger::warning('【Zoho plugin】キャッシュの取得に失敗しました。APIから取得します。', Common::exceptionArray($e, [
                'module' => $moduleApiName,
            ]));
            $cache = null;
            $cacheKey = null;
        }

        try {
            $fieldsOperations = new FieldsOperations();
            $paramInstance = new ParameterMap();
            $paramInstance->add(GetFieldsParam::module(), $moduleApiName);
            $headerInstance = new HeaderMap();
            $response = $fieldsOperations->getFields($paramInstance, $headerInstance);

            if ($response->isExpected()) {
                $responseHandler = $response->getObject();

                if ($responseHandler instanceof FieldsResponseWrapper) {
                    $fields = $responseHandler->getFields();
                    $result = [];

                    foreach ($fields as $field) {
                        $dataType = $field->getDataType();

                        // dataTypeの値を取得（オブジェクトまたは文字列の可能性がある）
                        $dataTypeValue = null;
                        if ($dataType) {
                            if (is_object($dataType) && method_exists($dataType, 'getValue')) {
                                $dataTypeValue = $dataType->getValue();
                            } elseif (is_string($dataType)) {
                                $dataTypeValue = $dataType;
                            }
                        }

                        // getSystemMandatory()/getReadOnly() は ?bool、getUnique() は Unique|null。
                        // Mapper の厳密比較(=== true)やフロントの真偽判定に載せるため bool へ正規化する。
                        // ※このSDKの fields\Fields に getRequired() は存在しないため getSystemMandatory() を使う。
                        $fieldData = [
                            'api_name' => $field->getAPIName(),
                            'field_label' => $field->getFieldLabel(),
                            'data_type' => $dataTypeValue,
                            'required' => $field->getSystemMandatory() === true,
                            'unique' => $field->getUnique() !== null,
                            'read_only' => $field->getReadOnly() === true,
                        ];

                        // 選択リストの選択肢（選択リスト外の値を送ったときの警告に使う）
                        $pickListValues = $this->extractPickListValues($dataTypeValue, $field->getPickListValues());
                        if ($pickListValues !== null) {
                            $fieldData['pick_list_values'] = $pickListValues;
                        }

                        $result[] = $fieldData;
                    }

                    // キャッシュに保存
                    if ($cache !== null && $cacheKey !== null) {
                        try {
                            $cache->put($cacheKey, $result, ZohoApi::cacheLifetime());
                            $this->registerCacheKey($cache, $cacheKey);
                        } catch (\Exception $e) {
                            Logger::warning('【Zoho plugin】キャッシュの保存に失敗しました。', Common::exceptionArray($e, [
                                'module' => $moduleApiName,
                            ]));
                        }
                    }

                    return $result;
                } elseif ($responseHandler instanceof APIException) {
                    Logger::warning('【Zoho plugin】モジュールフィールドの取得でAPIエラーが発生しました。', [
                        'module' => $moduleApiName,
                        'code' => $responseHandler->getCode(),
                        'message' => $responseHandler->getMessage(),
                        'details' => $responseHandler->getDetails(),
                    ]);
                }
            }
        } catch (\Exception $e) {
            Logger::warning('【Zoho plugin】モジュールフィールドの取得で例外が発生しました。', Common::exceptionArray($e, [
                'module' => $moduleApiName,
            ]));
        }

        return [];
    }

    /**
     * 選択リスト（単一・複数）の選択肢を、照合用の値の一覧として取り出す。
     * Zoho は表示値（display_value）と実際の値（actual_value）が異なる場合があるため、両方を含める。
     *
     * @param string|null $dataType フィールドのデータタイプ
     * @param array<int, \com\zoho\crm\api\fields\PickListValue>|null $pickListValues SDK の選択肢
     * @return array<int, string>|null 選択肢の一覧。選択リスト以外や選択肢が無い場合は null
     */
    private function extractPickListValues(?string $dataType, ?array $pickListValues): ?array
    {
        if (!in_array($dataType, ['picklist', 'multiselectpicklist'], true)) {
            return null;
        }
        if ($pickListValues === null || $pickListValues === []) {
            return null;
        }

        $values = [];
        foreach ($pickListValues as $pickListValue) {
            // SDK の PHPDoc 上は string だが、未設定の場合は実際には null が返る
            /** @var array<int, string|null> $candidates */
            $candidates = [$pickListValue->getDisplayValue(), $pickListValue->getActualValue()];
            foreach ($candidates as $value) {
                if ($value !== null && !in_array($value, $values, true)) {
                    $values[] = $value;
                }
            }
        }

        return $values;
    }

    /**
     * 特定のフィールド情報を取得する
     *
     * @param string $moduleApiName モジュールAPI名
     * @param string $fieldApiName フィールドAPI名
     * @return array<string, mixed>|null フィールド情報、失敗時はnull
     */
    public function getField(string $moduleApiName, string $fieldApiName): ?array
    {
        try {
            $fieldsOperations = new FieldsOperations($moduleApiName);
            $paramInstance = new ParameterMap();
            $headerInstance = new HeaderMap();
            $response = $fieldsOperations->getField($fieldApiName, $paramInstance, $headerInstance);

            if ($response->isExpected()) {
                $responseHandler = $response->getObject();

                if ($responseHandler instanceof FieldsResponseWrapper) {
                    $fields = $responseHandler->getFields();

                    if ($fields !== []) {
                        $field = $fields[0];
                        $fieldData = [
                            'api_name' => $field->getAPIName(),
                            'field_label' => $field->getFieldLabel(),
                            'data_type' => $field->getDataType(),
                            'length' => $field->getLength(),
                            'required' => $field->getRequired(),
                            'unique' => $field->getUnique(),
                            'read_only' => $field->getReadOnly(),
                            'custom_field' => $field->getCustomField(),
                            'default_value' => $field->getDefaultValue(),
                            'sequence_number' => $field->getSequenceNumber(),
                            'id' => $field->getId(),
                            'tooltip' => $field->getTooltip(),
                            'created_source' => $field->getCreatedSource(),
                            'field_read_only' => $field->getFieldReadOnly(),
                            'display_label' => $field->getDisplayLabel(),
                            'validation_rule' => $field->getValidationRule(),
                            'convert_mapping' => $field->getConvertMapping(),
                        ];

                        // 選択肢フィールドの場合
                        $pickListValues = $field->getPickListValues();
                        if ($pickListValues !== null && $pickListValues !== []) {
                            $fieldData['pick_list_values'] = [];
                            foreach ($pickListValues as $pickListValue) {
                                $fieldData['pick_list_values'][] = [
                                    'display_value' => $pickListValue->getDisplayValue(),
                                    'actual_value' => $pickListValue->getActualValue(),
                                    'sequence_number' => $pickListValue->getSequenceNumber(),
                                    'maps' => $pickListValue->getMaps(),
                                ];
                            }
                        }

                        return $fieldData;
                    }
                } elseif ($responseHandler instanceof APIException) {
                    Logger::warning('【Zoho plugin】フィールド情報の取得でAPIエラーが発生しました。', [
                        'module' => $moduleApiName,
                        'field' => $fieldApiName,
                        'code' => $responseHandler->getCode(),
                        'message' => $responseHandler->getMessage(),
                        'details' => $responseHandler->getDetails(),
                    ]);
                }
            }
        } catch (\Exception $e) {
            Logger::warning('【Zoho plugin】フィールド情報の取得で例外が発生しました。', Common::exceptionArray($e, [
                'module' => $moduleApiName,
                'field' => $fieldApiName,
            ]));
        }

        return null;
    }

    /**
     * ラベル名からAPI名への変換マップを生成する
     *
     * @param string $moduleApiName モジュールAPI名
     * @return array<array-key, mixed> ラベル名 => API名 のマップ
     */
    public function createLabelToApiNameMap(string $moduleApiName): array
    {
        $fields = $this->getModuleFields($moduleApiName);
        $map = [];

        foreach ($fields as $field) {
            $fieldLabel = $field['field_label'];
            $apiName = $field['api_name'];

            if ((bool) $fieldLabel && (bool) $apiName) {
                $map[$fieldLabel] = $apiName;
            }
        }

        return $map;
    }

    /**
     * 複数モジュールのラベル名からAPI名への変換マップを生成する
     *
     * @param array<array-key, mixed> $moduleApiNames モジュールAPI名の配列
     * @return array<int, array<string, mixed>> モジュール別のマップ情報
     */
    public function createMultiModuleLabelToApiNameMap(array $moduleApiNames): array
    {
        $result = [];

        foreach ($moduleApiNames as $moduleApiName) {
            $map = $this->createLabelToApiNameMap($moduleApiName);
            if ($map !== []) {
                $result[] = [
                    'moduleName' => $moduleApiName,
                    'map' => $map
                ];
            }
        }

        return $result;
    }

    /**
     * キャッシュキーを一覧に登録（クリア時に使用）
     *
     * @param \Acms\Services\Cache\Contracts\AdapterInterface $cache
     * @param string $cacheKey
     * @return void
     */
    private function registerCacheKey($cache, string $cacheKey): void
    {
        $registryKey = 'zoho-cached-field-keys';
        $cached = $cache->get($registryKey);
        $keys = is_array($cached) ? $cached : [];
        if (!in_array($cacheKey, $keys, true)) {
            $keys[] = $cacheKey;
            $cache->put($registryKey, $keys, 0);
        }
    }
}
