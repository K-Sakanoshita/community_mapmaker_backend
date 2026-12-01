<?php
declare(strict_types=1);
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
?>
<!doctype html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <title>アプリとの連携 | Community Map Maker</title>
  <link rel="stylesheet" href="theme.css">
  <link rel="stylesheet" href="external-apps.css?v=1">
  <script defer src="external-authorize.js?v=2"></script>
</head>
<body>
  <main class="external-page">
    <h1>アプリとの連携</h1>
    <p id="authorizationStatus" role="status">認証状態を確認しています…</p>
    <section id="appOnboarding" hidden>
      <dl>
        <dt>アプリ</dt><dd id="onboardingApp"></dd>
        <dt>ドメイン</dt><dd id="onboardingOrigin"></dd>
        <dt>参加先</dt><dd id="onboardingProject"></dd>
        <dt>OpenStreetMap の表示名</dt><dd id="onboardingOsmName"></dd>
      </dl>
      <form id="registerAccount" hidden>
        <h2>新規アカウントを作成</h2>
        <p>コミュニティマップメーカーのアカウントを作成し、このプロジェクトに投稿者として参加します。</p>
        <p><label><input id="registrationPrivacy" type="checkbox" required>
          <a href="privacy.html" target="_blank" rel="noopener">プライバシーポリシー</a>を読み、アカウント作成とプロジェクトへの参加に同意します。投稿内容とユーザー ID は公開され、アカウント削除後も公開済みの投稿データが残ります。
        </label></p>
        <button class="primary" type="submit">同意して登録・参加する</button>
      </form>
      <p id="registrationClosed" hidden>現在、このプロジェクト向けの新規登録は受け付けていません。</p>
      <details id="existingAccount">
        <summary>既存のアカウントに連携する</summary>
        <form id="linkAccount">
          <p id="currentLinkUser" hidden></p>
          <div id="linkCredentials">
            <label class="field">ユーザー ID またはメールアドレス
              <input id="linkIdentity" autocomplete="username" maxlength="255" required>
            </label>
            <label class="field">パスワード
              <input id="linkPassword" type="password" autocomplete="current-password" required>
            </label>
          </div>
          <p>既存のアカウントは、表示されたプロジェクトで投稿権限がある場合に連携できます。</p>
          <button type="submit">既存のアカウントに連携する</button>
        </form>
      </details>
      <p><button id="denyOnboarding" type="button">キャンセル</button></p>
    </section>
    <section id="appConsent" hidden>
      <dl>
        <dt>アプリ</dt><dd id="appName"></dd>
        <dt>ドメイン</dt><dd id="appOrigin"></dd>
        <dt>プロジェクト</dt><dd id="appProject"></dd>
        <dt>アカウント</dt><dd id="appUser"></dd>
      </dl>
      <h2>許可する操作</h2>
      <ul id="appScopes"></ul>
      <p id="ownerRestriction" hidden>投稿者権限では、更新・削除は自分の投稿に限られます。</p>
      <div class="external-actions">
        <button id="allowApp" class="primary" type="button">許可する</button>
        <button id="denyApp" type="button">許可しない</button>
      </div>
    </section>
    <p><a href="mypage.html">マイページ</a></p>
  </main>
</body>
</html>
