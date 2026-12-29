<?php

namespace Acms\Plugins\Zoho;

use ACMS_App;
use Acms\Services\Common\HookFactory;
use Acms\Services\Common\InjectTemplate;
use Acms\Services\Facades\Config;
use Acms\Services\Facades\Application;
use Acms\Services\Facades\Common;
use Acms\Services\Facades\Logger;
use Acms\Plugins\Zoho\Services\Zoho\Api as ZohoApi;
use Acms\Plugins\Zoho\Services\Zoho\Client as ZohoClient;
use Acms\Plugins\Zoho\Services\Zoho\Migration\LegacyFormConfig;
use Acms\Plugins\Zoho\Services\Zoho\Migration\LegacyFormConfigMigrator;

class ServiceProvider extends ACMS_App
{
    /**
     * @var string
     */
    public $version = '3.2.2';

    /**
     * @var string
     */
    public $name = 'Zoho CRM連携';

    /**
     * @var string
     */
    public $author = 'com.appleple';

    /**
     * @var string|bool
     */
    public $module = false;

    /**
     * @var string
     */
    public $menu = 'zoho_index';

    /**
     * @var string
     */
    public $desc = 'Zoho API と連携し、お問い合わせフォームなどで送信された内容をZoho CRMに登録します。';

    /**
     * サービスの起動処理
     *
     * @return void
     */
    public function init()
    {
        require_once dirname(__FILE__) . '/vendor/autoload.php';

        $config = Config::loadDefaultField();
        $config->overload(Config::loadBlogConfig(BID));

        $userEmailId = $config->get('zoho_user_identifier', '');

        $_SERVER['user_email_id'] = $userEmailId;

        Application::singleton('zoho.api', Api::class);

        $hook = HookFactory::singleton();
        $hook->attach('Zoho', new Hook());
        $inject = InjectTemplate::singleton();

        if (ADMIN === 'app_zoho_index') {
            $inject->add('admin-topicpath', PLUGIN_DIR . 'Zoho/template/admin/topicpath.html');
            $inject->add('admin-main', PLUGIN_DIR . 'Zoho/template/admin/main.html');
        } elseif (ADMIN === 'app_zoho_callback') {
            $inject->add('admin-topicpath', PLUGIN_DIR . 'Zoho/template/admin/topicpath.html');
            $inject->add('admin-main', PLUGIN_DIR . 'Zoho/template/admin/callback.html');
        }
        $inject->add('admin-form', PLUGIN_DIR . 'Zoho/template/admin/form.html');
    }
    /**
     * インストールする前の環境チェック処理
     *
     * @return bool
     */
    public function checkRequirements()
    {
        return true;
    }

    /**
     * インストールするときの処理
     * データベーステーブルの初期化など
     *
     * @return void
     */
    public function install()
    {
    }

    /**
     * アンインストールするときの処理
     * データベーステーブルの始末など
     *
     * @return void
     */
    public function uninstall()
    {
    }

    /**
     * アップデートするときの処理
     *
     * @return bool
     */
    public function update()
    {
        $this->migrateLegacyFormConfig();

        return true;
    }

    /**
     * Ver. 2 系で保存されたフォーム設定を Ver. 3 系の形式に移行する
     *
     * 2 系は Zoho の項目を表示名で保存していたため、API 名への変換に Zoho の項目一覧が要る。
     * Zoho に接続できず取得できなかった場合は例外を投げてアップデートを失敗させ、接続を直したあとで
     * 同じアップデート操作からやり直せるようにする（移行済みのフォームは再実行しても変わらない）。
     * 設定されたタブが Zoho に無いなど、やり直しても変わらない見送りではアップデートを止めない。
     *
     * @throws \RuntimeException
     */
    private function migrateLegacyFormConfig(): void
    {
        $fieldApi = null;
        $isUnavailable = false;
        // 2 系形式のフォームが無いサイトでは Zoho に接続しないよう、項目一覧が必要になってから初期化する
        $fieldsProvider = function (string $moduleApiName) use (&$fieldApi, &$isUnavailable): array {
            if ($isUnavailable) {
                return [];
            }
            try {
                if ($fieldApi === null) {
                    $zohoClient = new ZohoClient();
                    $zohoClient->initialize();
                    if (is_null($zohoClient->getAccessToken())) {
                        $isUnavailable = true;
                        return [];
                    }
                    $fieldApi = (new ZohoApi($zohoClient))->field();
                }
                return $fieldApi->getModuleFields($moduleApiName);
            } catch (\Exception $e) {
                $isUnavailable = true;
                Logger::warning('【Zoho plugin】フォーム設定の移行で Zoho に接続できませんでした。', Common::exceptionArray($e));
                return [];
            }
        };

        $migrator = new LegacyFormConfigMigrator(new LegacyFormConfig($fieldsProvider));
        $summary = $migrator->migrate(BID);

        if ($summary->connectionFailed) {
            throw new \RuntimeException(
                'Zoho に接続できず項目一覧を取得できなかったため、Ver. 2 系のフォーム設定を移行できませんでした（フォーム ID: '
                . implode(', ', $summary->failedFormIds)
                . '）。Zoho との連携を確認してから、もう一度アップデートしてください。'
            );
        }
    }

    /**
     * 有効化するときの処理
     *
     * @return bool
     */
    public function activate()
    {
        return true;
    }

    /**
     * 無効化するときの処理
     *
     * @return bool
     */
    public function deactivate()
    {
        return true;
    }
}
