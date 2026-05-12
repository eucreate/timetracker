# TimeTracker

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.0%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![SQLite](https://img.shields.io/badge/SQLite-3.x-003B57?logo=sqlite&logoColor=white)](https://www.sqlite.org/)
[![React](https://img.shields.io/badge/React-18-61DAFB?logo=react&logoColor=black)](https://react.dev/)

🇯🇵 **日本語** | [🇬🇧 English](#english)

---

Toggl Trackライクな時間計測ツール。PHP + SQLite + React の単一ファイル構成で、Apacheに置くだけで動くシンプルな自前ホスティング型です。個人やフリーランスの作業時間管理を想定しています。

## 特長

- **シンプル配置** — PHPファイルとHTMLを Apache の DocumentRoot に置くだけ
- **データはローカル** — SQLite単一ファイル、外部サービス不要
- **依存最小** — ビルドツール・npm不要、CDNから直接読み込み
- **認証付き** — bcryptハッシュとセッションでパスワード保護
- **多言語対応** — 日本語 / 英語のUI切替

## 機能

### タイマー
- ストップウォッチ式の即時計測
- `9:00 〜 10:30` のような時刻指定での手動入力
- 過去日付のエントリー追加・編集
- 柔軟な時刻パース (`9:00`, `09:00`, `930`, `9時30分`, `9pm` など)

### プロジェクト管理
- 専用タブで一覧表示、集計時間と件数を確認可能
- プロジェクト（色 + クライアント名）の作成・編集・アーカイブ
- アーカイブ済みは自動で非表示、必要時のみ表示切替

### タグ管理
- 専用タブで一覧表示、使用回数と累計時間を確認可能
- タグ（文字列）の作成・編集・アーカイブ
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

### 多言語対応 (i18n)
- ヘッダーの地球アイコンから言語を切替（日本語 / English）
- 選択は `localStorage` に永続化
- 日付フォーマットも自動でロケールに追従
- 新しい言語を追加する場合は `index.html` 内の `messages` オブジェクトに辞書を追加するだけ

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
├── index.html           ← フロントエンド (React SPA)
├── index.php            ← REST APIルーター
├── auth.php             ← 認証・セッション管理
├── db.php               ← DB接続・マイグレーション
├── helpers.php          ← ユーティリティ
├── schema.sql           ← 初期スキーマ
└── config.sample.php    ← 設定ファイルの雛形（参考用）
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
| GET | `/api/auth/state` | 認証状態 (unconfigured/anonymous/authenticated) |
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

`?include_archived=1` をクエリパラメータに付けるとアーカイブ済みのプロジェクト/タグも取得できます。

## トラブルシューティング

### `database is locked` エラー
Windows + Apache + SQLite WAL モードの相性問題。`db.php` で WAL を無効化済み。既存DBがある場合は `tracker.sqlite` (および `-wal`, `-shm`) を削除して再生成してください。

### パスワードを忘れた
`config.php` を削除してブラウザをリロード → セットアップ画面で再設定。既存のエントリー・プロジェクト・タグデータは保持されます。

### ログインできない（試行回数超過）
`.login_attempts.json` を削除するか、15分待ってから再試行。

### スキーマ更新後にカラム不足エラー
`db.php` は `PRAGMA user_version` でマイグレーションを管理しています。既存DBは自動で最新スキーマに移行されますが、不具合があれば `tracker.sqlite` を削除して再生成してください。

## ⚠️ Git管理時の注意

このリポジトリで **絶対にコミットしてはいけないファイル**（`.gitignore` で除外済み）:

- `config.php` — パスワードハッシュ
- `tracker.sqlite` (および `-wal`, `-shm`) — 全データ
- `.login_attempts.json` — ログイン失敗カウンタ

万一これらをコミット・プッシュしてしまった場合は、すぐにパスワードを変更し、`git filter-repo` 等で履歴から削除してください。

## 開発

ビルドステップ無し。`index.html` を編集して、ブラウザでハードリロード (Ctrl+F5) するだけで反映されます。フロントエンドはBabel Standaloneでブラウザ内トランスパイルしているため、本番ビルド最適化はされていません（個人用ツール想定）。

### 言語の追加方法

`index.html` の冒頭にある `LOCALES` 配列と `messages` オブジェクトに新しい言語を追加するだけで、ヘッダーのドロップダウンに自動的に追加されます。

```javascript
const LOCALES = [
  { code: 'ja', label: '日本語', dateLocale: 'ja-JP' },
  { code: 'en', label: 'English', dateLocale: 'en-US' },
  { code: 'zh', label: '中文', dateLocale: 'zh-CN' },  // ← 追加例
];

const messages = {
  ja: { /* ... */ },
  en: { /* ... */ },
  zh: { /* 翻訳辞書 */ },
};
```

## 貢献・ライセンス

- ライセンス: [MIT](LICENSE)

---

<a id="english"></a>

# TimeTracker (English)

[🇯🇵 日本語に戻る](#timetracker)

A Toggl Track-like self-hosted time tracking tool. Built with PHP + SQLite + React in a single-file architecture — drop the files into Apache's DocumentRoot and you're done. Designed for personal or freelancer use.

## Features

- **Simple deployment** — Just place PHP files and HTML under Apache's DocumentRoot
- **Local data** — Single SQLite file, no external services required
- **Minimal dependencies** — No build tools, no npm; CDN loads only
- **Password protected** — bcrypt hashing + secure session management
- **Bilingual UI** — Switch between Japanese / English from the header

### Timer
- One-click stopwatch tracking
- Manual entry with flexible time formats (`9:00`, `09:00`, `930`, `9pm`, etc.)
- Add/edit entries for past dates

### Projects & Tags
- Dedicated management pages with usage statistics
- Create, edit, archive projects (color + client name) and tags
- Re-entering an archived tag name auto-restores it

### Reports
- 9 period presets: Today / Yesterday / This week / Last week / This month / Last month / Last 7 days / Last 30 days / All time
- Custom date ranges
- Daily/weekly activity bar chart (auto-collapses to weekly view for long periods)
- Project-based tree aggregation with expandable "what you did" breakdowns
- "By description" tree view (including unassigned entries)
- Distribution pie chart
- Decimal hours alongside HH:MM:SS (`02:30:00 (2.50h)`)
- CSV export

### Security
- bcrypt password hashing
- Session cookies with `HttpOnly` + `SameSite=Strict`
- Session fingerprinting (UA + IP) to detect hijacking
- 5 failed login attempts → 15-minute lockout
- 24-hour idle session timeout
- Direct access to sensitive files (DB, config) blocked via `.htaccess`

## Requirements

- PHP 8.0+ with `pdo_sqlite` extension
- Apache 2.4 + mod_rewrite

## Installation

```bash
git clone https://github.com/<your-account>/timetracker.git
```

Place the cloned directory under Apache's DocumentRoot:

```
htdocs/timetracker/   (or htdocs/ root)
├── .htaccess
├── index.html           ← Frontend (React SPA)
├── index.php            ← REST API router
├── auth.php             ← Auth & session management
├── db.php               ← DB connection & migration
├── helpers.php          ← Utilities
├── schema.sql           ← Initial schema
└── config.sample.php    ← Config template (reference only)
```

Make sure Apache is configured with `AllowOverride All` so `.htaccess` rules apply.

## Initial Setup

Open `http://localhost/timetracker/` in your browser. On first visit, you'll see a password setup screen. Your password will be bcrypt-hashed and saved to `config.php` automatically.

Both `config.php` and `tracker.sqlite` are generated at runtime and are **not** included in the repository.

## Running at Root

Recommended: configure a VirtualHost on a separate port.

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

Then access via `http://localhost:8080/`.

## Architecture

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
    ├── auth.php      Auth & session management
    ├── index.php     Router + resource handlers
    ├── db.php        PDO connection + migration
    └── helpers.php   Utilities
        │
        └── tracker.sqlite (SQLite, WAL off, DELETE journal mode)
```

### API Endpoints

| Method | Path | Description |
|---|---|---|
| GET | `/api/auth/state` | Auth state (unconfigured/anonymous/authenticated) |
| POST | `/api/auth/setup` | Initial password setup |
| POST | `/api/auth/login` | Log in |
| POST | `/api/auth/logout` | Log out |
| GET | `/api/entries` | List entries |
| GET | `/api/entries/current` | Running entry |
| POST | `/api/entries` | Start new entry |
| PATCH | `/api/entries/{id}` | Update entry |
| POST | `/api/entries/{id}/stop` | Stop entry |
| DELETE | `/api/entries/{id}` | Delete entry |
| GET / POST / PATCH / DELETE | `/api/projects[/{id}]` | Projects CRUD |
| GET / POST / PATCH / DELETE | `/api/tags[/{id}]` | Tags CRUD |
| GET | `/api/report?from=&to=` | Period total |
| GET | `/api/report/by-project?from=&to=` | By project |
| GET | `/api/report/by-day?from=&to=&tz_offset_min=` | Daily |
| GET | `/api/export?from=&to=` | CSV export |

All endpoints except `/api/auth/*` require authentication. Unauthenticated requests return 401 JSON.

Add `?include_archived=1` to fetch archived projects/tags as well.

## Troubleshooting

### `database is locked` error
A known compatibility issue with Windows + Apache + SQLite WAL mode. WAL is disabled in `db.php`. If you have an existing DB, delete `tracker.sqlite` (and `-wal`, `-shm`) to regenerate it.

### Forgot password
Delete `config.php` and reload the browser — the setup screen will appear again. Your existing data (entries, projects, tags) is preserved.

### Can't log in (too many attempts)
Delete `.login_attempts.json` or wait 15 minutes.

### Column missing after schema update
`db.php` manages migrations via `PRAGMA user_version`. Existing DBs are auto-migrated to the latest schema; if something goes wrong, delete `tracker.sqlite` to regenerate.

## ⚠️ Git Hygiene

The following files **must never be committed** (already in `.gitignore`):

- `config.php` — contains bcrypt password hash
- `tracker.sqlite` (and `-wal`, `-shm`) — contains all your data
- `.login_attempts.json` — login failure counter

If you accidentally commit and push these, change your password immediately and remove them from history using `git filter-repo` or similar.

## Development

No build step required. Edit `index.html` and hard-reload (Ctrl+F5) in the browser. The frontend uses Babel Standalone for in-browser JSX transpilation, so production bundling is not done — this is a personal-use tool by design.

### Adding a Language

Just add an entry to the `LOCALES` array and a translation dictionary to the `messages` object at the top of `index.html`. It will appear in the header's language dropdown automatically.

```javascript
const LOCALES = [
  { code: 'ja', label: '日本語', dateLocale: 'ja-JP' },
  { code: 'en', label: 'English', dateLocale: 'en-US' },
  { code: 'zh', label: '中文', dateLocale: 'zh-CN' },  // ← example
];

const messages = {
  ja: { /* ... */ },
  en: { /* ... */ },
  zh: { /* translation dictionary */ },
};
```

## Contributing & License

- License: [MIT](LICENSE)
