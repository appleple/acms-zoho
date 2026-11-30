<?php

namespace Acms\Plugins\Zoho\POST\Zoho;

use ACMS_POST;
use Acms\Plugins\Zoho\Services\Zoho\RequiresAdministrator;
use Acms\Services\Facades\Logger;
use Acms\Services\Facades\Common;
use Acms\Plugins\Zoho\Services\Zoho\Client as ZohoClient;

class Deauthorize extends ACMS_POST
{
    use RequiresAdministrator;

    public function post()
    {
        $this->adminGuard()->enforce(static::class);

        $tokenId = $this->Post->get('zoho_token_id', '');

        // 必要な情報が揃っているか確認
        if (!(bool) $tokenId) {
            $this->addError('認証情報が不足しています。');
            return $this->Post;
        }

        try {
            // Zoho Clientの作成とトークンIDの設定
            $zohoClient = new ZohoClient();
            // 現在のブログに紐づくトークン以外は解除させない（POST 値は信用しない）
            if (!$zohoClient->isTokenOwnedByBlog((int)$tokenId, BID)) {
                $this->addError('このブログの認証情報ではありません。');
                return $this->Post;
            }
            $zohoClient->setTokenId((int)$tokenId);

            // 初期化はしない。Zoho 側で API 設定（Sandbox 等）を先に削除済みだと
            // リフレッシュトークンが無効で初期化が失敗し、解除できなくなるため。
            // トークンを削除
            $zohoClient->deauthorize();

            Logger::info('【Zoho plugin】OAuth認証を解除しました。');

            $this->addMessage('Zoho APIの認証を解除しました。');

            $this->redirect(acmsLink([
                'bid' => BID,
                'admin' => 'app_zoho_index',
            ]));
        } catch (\Exception $e) {
            Logger::error('【Zoho plugin】OAuth認証解除に失敗しました。', Common::exceptionArray($e));
            $this->addError('認証解除に失敗しました: ' . $e->getMessage());
        }

        return $this->Post;
    }
}
