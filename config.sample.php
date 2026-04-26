<?php
// TimeTracker 設定ファイルのサンプル
// 通常は Web UI 経由でセットアップされるため、このファイルを直接編集する必要はありません。
// セットアップ画面が使えない環境向けに手動で作成する場合のみ参考にしてください。
//
// ■ 手動で config.php を作成する場合の手順:
//   1. このファイルを config.php としてコピー
//   2. password_hash を自分のパスワードから生成
//      コマンド例:
//        php -r "echo password_hash('your-password-here', PASSWORD_BCRYPT), PHP_EOL;"
//   3. 生成されたハッシュ文字列で下の '' を置き換える

return [
    // bcryptでハッシュ化したパスワード
    'password_hash' => '',

    // セッションCookie名（通常このままでOK）
    'session_name'  => 'TIMETRACKER_SID',

    // 設定日時（情報のみ）
    'created_at'    => '',
];
