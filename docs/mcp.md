# 運営者向け MCP

CMM の投稿スキーマを読み、既存投稿を探し、データの不備や外部資料との差分を確認できます。MCP クライアント側で資料を読み取り、CMM の項目に対応付けて渡します。取得元には CSV、Google Sheets、WordPress、外部 API、手元の資料などを使えます。

## 有効化

既存 DB に `migrations/019_mcp_changes.sql` を適用し、非公開の CMM 設定に次の項目を追加します。空の `tokens` では接続できません。

```php
'mcp' => [
    'review_url' => 'https://example.jp/community-mapmaker-backend/api/mcp-review.php',
    'tokens' => [
        '<トークンの SHA-256 ハッシュ>' => [
            'user_id' => 123, // CMM アカウントの内部数値 ID
            'projects' => ['playgrounds'],
            'write' => true,
            'expires_at' => strtotime('2027-01-01T00:00:00+09:00'),
        ],
    ],
],
```

トークンとハッシュは `php -r '$token = bin2hex(random_bytes(32)); echo $token, PHP_EOL, hash("sha256", $token), PHP_EOL;'` で生成できます。１行目をクライアントの秘密設定に、２行目を CMM 設定のキーに保存します。失効させるには設定からキーを外します。閲覧専用にするには `write` を `false` に設定します。CMM 側ではデータ閲覧にスプレッドシート権限、変更には同じプロジェクトの書き込み権限が必要です。

クライアントには Streamable HTTP の URL `https://example.jp/community-mapmaker-backend/api/mcp.php` と、`Authorization: Bearer <トークン>` を設定します。固定ヘッダーを設定できる非ブラウザークライアントを対象とします。OAuth 自動認可は未対応です。対応プロトコル版は `2025-11-25`、`2025-06-18`、`2025-03-26` です。

## 投稿の点検・取り込み

1. `list_projects` と `get_activity_schema` で対象プロジェクトと項目を確認します。
2. `search_activities` で既存投稿を ID や項目の完全一致で確認します。検索や `inspect_activities` が `next_cursor` を返したときは、続きのページを取得できます。点検ツールは保存座標と必須項目の欠落を報告します。既存投稿の照合候補は、AI が検索結果と元資料から提示できます。
3. `preview_activity_changes` に対象プロジェクトと変更候補を渡します。対応する既存投稿が分かっていれば `activity_id` を指定し、新規登録には `create: true` を指定します。安定した `source_key` があれば、次回はそのキーから同じ投稿を解決します。キーには取得元を区別できる名前と、記事 ID や永続的な行 ID を含めてください。OSM ID は新規投稿に必須です。資料の出典は `source_note` に添えられます。
4. 運営者は返された `review_url` を CMM にログインしたブラウザーで開き、差分を確認して反映します。初回のナビゲーションでログイン画面が案内された場合は、CMM 管理画面でログインしてから確認ページを再読み込みします。プレビューは作成から１時間有効です。
5. `get_activity_change_status` で結果と投稿 ID を確認します。反映後の同じプレビューの再送は既存結果を返します。プレビュー作成後に対象投稿やスキーマが変わった場合は、プレビューを作り直します。

```json
{
  "app": "playgrounds",
  "rows": [
    {
      "source_key": "example-import:parks:entry-42",
      "source_note": "施設調査 2026-12",
      "create": true,
      "fields": {"osmid": "way/123456", "title": "現地調査の記録"}
    }
  ]
}
```

入力に含めなかった項目は保持します。OSM ID を変更したときは、座標の指定がなければ旧地物の保存座標を消します。プレビューに入力エラーがある場合は、修正してから再作成します。反映履歴には操作した CMM アカウント、変更項目、指定した出典を記録します。
