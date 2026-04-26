# TimeTracker

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.0%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![SQLite](https://img.shields.io/badge/SQLite-3.x-003B57?logo=sqlite&logoColor=white)](https://www.sqlite.org/)
[![React](https://img.shields.io/badge/React-18-61DAFB?logo=react&logoColor=black)](https://react.dev/)

Toggl Trackライクな時間計測ツール。PHP + SQLite + React の単一ファイル構成で、Apacheに置くだけで動くシンプルな自前ホスティング型。個人やフリーランスの作業時間管理を想定しています。

## 特長

- **シンプル配置**: PHPファイルとHTMLを Apache の DocumentRoot に置くだけ
- **データはローカル**: SQLite単一ファイル、外部サービス不要
- **依存最小**: ビルドツール・npm不要、CDNから直接読み込み
- **認証付き**: bcryptハッシュとセッションでパスワード保護
- **日本語UI**

## 機能

### タイマー
- ストップウォッチ式の即時計測
- `9:00 〜 10:30` のような時刻指定での手動入力
- 過去日付のエントリー追加・編集
- 柔軟な時刻パース (`9:00`, `09:00`, `930`, `9時30分`, `9pm` など)

### プロジェクト・タグ
- プロジェクト（色 + クライアント名）の作成・編集・アーカイブ
- タグ（文字列）の作成・編集・アーカイブ
- アーカイブ済みは自動で非表示、必要時のみ表示切替
- アーカイブされたタグ名を再入力すると自動復元

### レポート
- 期間プリセット 9種類: 今日 / 昨日 / 今週 / 先週 / 今月 / 先月 / 過去7日 / 過去30日 / すべて
- カスタム期間（任意の開始日〜終了日）
- 日別/週別の稼働時間バーグラフ（長期間は自動的に週別集約）
- プロジェクト別ツリー集計（クリックで「何をしたか」内訳を展開）
- 「何をしたか」別ツリー集計（プロジェクト未割当も含む）
- 配分円グラフ
- 10進数表記併記（`02:30:00 (2.50h)`）
- CSVエクスポート

### セキュリティ
- bcryptパスワードハッシュ
- セッションCookie (`HttpOnly` + `SameSite=Strict`)
- セッションフィンガープリント（UA + IP）で乗っ取り検知
- ログイン失敗5回で15分ロック
- 24時間の無操作でセッションタイムアウト
- 機密ファイル（DB・config）への直接アクセスを `.htaccess` で拒否

## 動作要件

- PHP 8.0以上（`pdo_sqlite` 拡張）
- Apache 2.4 + mod_rewrite

## インストール

```bash
git clone https://github.com/<your-account>/timetracker.git
```

クローンしたディレクトリをApacheのドキュメントルート配下に配置:

```
htdocs/timetracker/   (または htdocs/ 直下)
├── .htaccess
├── index.html
├── index.php
├── auth.php
├── db.php
├── helpers.php
├── schema.sql
└── config.sample.php
```

`.htaccess` を有効にするため、Apache設定で `AllowOverride All` を確認してください。

## 初回セットアップ

ブラウザで `http://localhost/timetracker/` を開くと、初回はパスワード設定画面が表示されます。設定したパスワードはbcryptでハッシュ化され、`config.php` に自動保存されます。

`config.php` と `tracker.sqlite` は実行時に自動生成されるため、リポジトリには含まれません。

## ルート直下で動かす場合

バーチャルホストを切るのが推奨です:

```apache
Listen 8080
<VirtualHost *:8080>
    DocumentRoot "D:/path/to/timetracker"
    <Directory "D:/path/to/timetracker">
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

これで `http://localhost:8080/` で直接アクセスできます。

## アーキテクチャ

```
[Browser]
    │
    ├── index.html  ← React SPA (CDN: React 18 + Tailwind + Babel Standalone)
    │       │
    │       └── fetch('./api/...')
    │
[Apache + .htaccess]
    │
    │   /api/*  →  index.php
    │
[PHP REST API]
    │
    ├── auth.php      認証・セッション管理
    ├── index.php     ルーター + 各リソースハンドラ
    ├── db.php        PDO接続 + マイグレーション
    └── helpers.php   ユーティリティ
        │
        └── tracker.sqlite (SQLite, WALオフ・DELETEモード)
```

### APIエンドポイント

| Method | Path | 用途 |
|---|---|---|
| GET | `/api/auth/state` | 認証状態 |
| POST | `/api/auth/setup` | 初回パスワード設定 |
| POST | `/api/auth/login` | ログイン |
| POST | `/api/auth/logout` | ログアウト |
| GET | `/api/entries` | 履歴取得 |
| GET | `/api/entries/current` | 計測中エントリー |
| POST | `/api/entries` | 新規開始 |
| PATCH | `/api/entries/{id}` | 編集 |
| POST | `/api/entries/{id}/stop` | 停止 |
| DELETE | `/api/entries/{id}` | 削除 |
| GET / POST / PATCH / DELETE | `/api/projects[/{id}]` | プロジェクト |
| GET / POST / PATCH / DELETE | `/api/tags[/{id}]` | タグ |
| GET | `/api/report?from=&to=` | 期間合計 |
| GET | `/api/report/by-project?from=&to=` | プロジェクト別 |
| GET | `/api/report/by-day?from=&to=&tz_offset_min=` | 日別 |
| GET | `/api/export?from=&to=` | CSVエクスポート |

`/api/auth/*` 以外は認証必須。未認証時は 401 JSON を返却。

## トラブルシューティング

### `database is locked` エラー

Windows + Apache + SQLite WAL モードの相性問題。`db.php` で WAL を無効化済み。既存DBがある場合は `tracker.sqlite` (および `-wal`, `-shm`) を削除して再生成してください。

### パスワードを忘れた

`config.php` を削除してブラウザをリロード → セットアップ画面で再設定。既存のエントリー・プロジェクト・タグデータは保持されます。

### ログインできない（試行回数超過）

`.login_attempts.json` を削除するか、15分待ってから再試行。

## ⚠️ Git管理時の注意

このリポジトリで **絶対にコミットしてはいけないファイル**（`.gitignore` で除外済み）:

- `config.php` — パスワードハッシュ
- `tracker.sqlite` (および `-wal`, `-shm`) — 全データ
- `.login_attempts.json`

万一これらをコミット・プッシュしてしまった場合は、すぐにパスワードを変更し、`git filter-repo` 等で履歴から削除してください。

## 開発

ビルドステップ無し。`index.html` を編集して、ブラウザでハードリロード (Ctrl+F5) するだけで反映されます。フロントエンドはBabel Standaloneでブラウザ内トランスパイルしているため、本番ビルド最適化はされていません（個人用ツール想定）。

## ライセンス

[MIT](LICENSE)
