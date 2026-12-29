# Zoho CRM Integration for a-blog cms

Zoho CRM とはオンラインの顧客管理システムです。a-blog cms のフォームと連携することによってお客様が入力した情報をZoho CRM 上に蓄積することができます。

## ダウンロード

[Zoho CRM Integration for a-blog cms](https://github.com/appleple/acms-zoho/releases/latest/download/Zoho.zip)

## 動作環境

- a-blog cms: Ver. 3.2.x (3.3+ not tested yet)
- PHP: 8.1 – 8.5 (8.6+ not tested yet)

## インストール

1. ダウンロードしたファイルを解凍し、`Zoho` ディレクトリを a-blog cms の `extensions` ディレクトリに配置します。
2. 管理画面にログインし、`拡張アプリ管理` から `Zoho` をインストールします。

### 注意

config.server.php で HOOK_ENABLE を有効にしておく必要があります。

```php
define('HOOK_ENABLE', 1);
```


## 認証

Zoho CRM との連携にはOAuth認証が必要です。OAuth認証を行うためには、Zoho CRM のAPIを利用するためのクライアントを作成する必要があります。

### 認証コードの生成

下記のURLより API Console 画面を開きます。<br>
[https://api-console.zoho.com/](https://api-console.zoho.com/)

初めてAPI追加する場合は「GET STARTED」から登録画面に遷移してください。
クライアント作成画面に遷移すると、Client Type 選択画面が表示されます。ここでは「Server-based Applications」を選択してください。

![Client Type 選択画面](images/choose-a-client-type.png)

Client ID と Client Secret はあとでCMS側に入力するので控えておきます。

![Client ID と Client Secret](images/client-id-and-client-secret.png)

### OAuth認証

次に、CMS側でOAuth認証を行います。

#### envファイルの設定

a-blog cms 設置ディレクトリの .env ファイルに以下の情報を設定します。
以下の設定は任意で、それぞれ初期値が用意されています。

```
# トークンファイルの保存先ディレクトリ
# 未設定時はドキュメントルートを使用
ZOHO_TOKEN_PERSISTENCE_PATH=

# Zoho SDK ログの出力先ファイルパス
# 未設定時はドキュメントルートにphp_zoho_sdk.logが出力
ZOHO_LOGGER_FILE_PATH=

# Zoho API レスポンスのキャッシュ有効期間（秒）
# 未設定時は3600
ZOHO_CACHE_LIFETIME=

# Zoho の選択リストにない値を送信したときの扱い（true / false）
# 未設定時は true
ZOHO_PICKLIST_VALIDATION=
```

`ZOHO_PICKLIST_VALIDATION` の動作は以下の通りです。

- `true`（未設定を含む）: Zoho の選択リスト（単一選択）にない値を送信するとエラーになり、レコードは送信されません。
- `false`: エラーにせず、値をそのまま Zoho に送信します。選択リスト（単一選択・複数選択）にない値を送信した場合は、a-blog cms の監査ログに警告を記録します。

**注意**: 警告の判定には、キャッシュした Zoho の項目情報を使用します。Zoho 側で選択肢を追加・変更した直後は、キャッシュが更新されるまで（`ZOHO_CACHE_LIFETIME` の期間、または拡張アプリ管理画面からキャッシュを削除するまで）、追加した選択肢に対しても警告が記録されることがあります。

#### 認証

次に、先ほど取得した、Client ID、Client Secretを拡張アプリ管理画面から入力し、「**認証**」ボタンをクリックします。

**接続環境（本番 / サンドボックス / 開発者）とデータセンター（US / EU / IN / JP / …）は、いずれも認証時に Zoho から自動判定** されるため、手動設定は不要です（Zoho の Multi-DC に対応）。認証中に Zoho の同意画面で **接続したい組織（org）** を選ぶと、その選択に応じて接続先が自動的に決まります。テスト用組織（サンドボックス等）に繋ぎたい場合は、この同意画面でテスト側の組織を選択してください。

認証が完了すると、下の図のように「認証済み」というラベルが表示され、認証に利用しているZohoアカウントに設定されているメールアドレス・接続環境・データセンター（自動判定結果）が表示されます。

![認証完了画面](images/success-authorization.png)


## 拡張アプリZohoの使い方

管理画面 > フォーム管理 > 設定したいフォームID よりフォームに対するZohoの設定を行うことができます。<br>
a-blog cmsのフォームから送信されたカスタムフィールドのフィールド名に対してZohoの項目のラベルを紐づけることで、a-blog cms側のフォームの送信結果をZohoに送信することができます。

Zohoの項目のラベルは設定 > タブと項目から確認できます。

### 送信のタイミング

a-blog cms 本体が応答後の実行（`Response::afterResponse()`）に対応しているときは、フォームの完了画面を先に表示し、Zoho CRM への送信は、そのあとに行います。Zoho が遅くても、完了画面が待たされません。

- 本体が対応していない場合は、これまでどおり、先に送信してから完了画面を表示します。
- 送信の前後の Hook（`afterZohoRequest` / `afterZohoRequestSuccess` / `afterZohoRequestError`）は、完了画面を表示したあとに実行されます。エラーの記録など、画面に影響しない用途を想定しています。`beforeZohoRequest` は、これまでどおり、送信の前に実行されます。
- デバッグモードでは、エラーを画面に出す動きを保つため、先に送信します。

以下3つの作業が必要になります。

1. フォームの権限設定
2. Zoho カスタムフィールドの設定
3. Zoho リレーショナル設定

### 1. タブのユニークキー設定

フォームIDごとに、Zohoのどのタブに対してデータの作成及びデータの更新ができるかを設定できます。
設定するにはAPI項目名が必要ですので、ZohoCRMの設定から 開発者向け情報 > APIとSDK で設定したいタブから項目のAPI名を確認してください。

例えば、下の画像の場合、商談タブの Drop_In_Number項目がユニークキーになっており、ユニークキーが共通のタブ同士の場合は、Emailのようにまとめて設定することができます。

![フォームの権限設定の例](images/zoho-permission-config.png)

### 2. Zoho と連携する a-blog cms フィールドのマッピング設定

次は、カスタムフィールドの設定です。ここでは a-blog cms のフォームから送信されたカスタムフィールドのフィールド名とZoho側のカスタムフィールドの項目のラベルの紐付けを行います。

例えば、一番最初の列では、nameの項目はZohoの 見込み客タブ と 連絡先タブ の 姓 に対応しています。

a-blog cmsのカスタムフィールド名横にあるチェックボックスにチェックを入れることで、フィールドに指定したテキストをそのまま送信できるようになります。また、グローバル変数も対応しています。

フォームの権限設定で追加するタブを設定している場合は、Zoho と連携する a-blog cms フィールドのマッピング設定に、ユニークキーになる項目のラベルを追加し、追加を有効にしてください。

また、フォームの権限設定で更新するタブを設定している場合は、Zoho と連携する a-blog cms フィールドのマッピング設定に、ユニークキーになるものの項目を追加し、更新を有効にしてください。

![Zoho カスタムフィールドの設定例](images/zoho-field-config.png)

### 3. Zoho リレーショナル設定

また、Zoho側に登録したデータどうしをlookupIDを通して紐づけることができます。

例えば商談タブに、見込み客または連絡先に登録されているユーザーの情報（誰との商談なのか）を紐付けることができます。以下の画像では、商談の関連見込み客というルックアップID（フィールド）に、見込み客タブのメール情報で比較して紐づけています。

![Zoho リレーショナル設定例](images/zoho-lookup-config.png)

## ルックアップフィールドタイプの仕様

### ルックアップフィールド（`lookup`）

通常のルックアップフィールドは **Zoho リレーショナル設定** を通じて自動解決されます。フォームの値（メールアドレス等）を元に既存レコードを検索し、見つかったレコードIDをセットします。

- 空値はスキップされます（警告ログなし）
- 数値（レコードID）以外の値が直接セットされた場合は警告ログを出力してスキップされます

### オーナー/ユーザールックアップフィールド（`ownerlookup` / `userlookup`）

`ownerlookup` および `userlookup` フィールドは、**Zoho ユーザーIDを直接値としてセット**する必要があります。メールアドレスやユーザー名から自動解決する機能は現時点では提供していません。

- 空値はスキップされます（警告ログなし）
- 数値（ユーザーID）以外の値が指定された場合は警告ログを出力してスキップされます

Zoho ユーザーIDは Zoho CRM の設定 > ユーザー管理から確認できます。

### 複数選択ルックアップフィールド（`multiselectlookup`）

`multiselectlookup` フィールドは現時点では**未対応**です。値が指定されてもエラーログを出力してスキップされます。

## フック

Zoho プラグインでは以下のフックポイントを提供しています。

### beforeZohoRequest

Zoho CRM へのデータ送信前に呼ばれます。

**引数**
- `$postModule` : ACMS_POST_Form_Submit インスタンス

### afterZohoRequestSuccess

Zoho CRM へのデータ送信が成功した後に呼ばれます。

**引数**
- `$postModule` : ACMS_POST_Form_Submit インスタンス

### afterZohoRequestError

Zoho CRM へのデータ送信でエラーが発生した場合に呼ばれます。

**引数**
- `$postModule` : ACMS_POST_Form_Submit インスタンス
- `$throwable` : 発生した例外オブジェクト

### afterZohoRequest

Zoho CRM へのデータ送信処理の完了後(成功/エラー問わず)に呼ばれます。

**引数**
- `$postModule` : ACMS_POST_Form_Submit インスタンス

## 開発者向け情報

プラグイン開発（テスト / 静的解析 / CI）については [CONTRIBUTING.md](CONTRIBUTING.md) を参照してください。
