<?php
declare(strict_types=1);

// スキーマの現在のバージョン。マイグレーションを追加するたびに+1する。
const SCHEMA_VERSION = 2;

function db(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $dbPath = __DIR__ . '/tracker.sqlite';
    $isNew  = !file_exists($dbPath);

    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    // 外部キーは毎接続で必ず有効化
    $pdo->exec('PRAGMA foreign_keys = ON');

    // ロック競合時に最大5秒待つ（Windows/Apacheでのdatabase is locked対策）
    $pdo->exec('PRAGMA busy_timeout = 5000');

    // WALは Windows + Apache で不安定になるため使わない（DELETEモード=デフォルト）
    $pdo->exec('PRAGMA synchronous = NORMAL');

    if ($isNew) {
        // 初回: schema.sqlを一括適用してバージョンを記録
        $schema = file_get_contents(__DIR__ . '/schema.sql');
        if ($schema === false) {
            throw new RuntimeException('schema.sql not found');
        }
        $pdo->exec($schema);
        $pdo->exec('PRAGMA user_version = ' . SCHEMA_VERSION);
    } else {
        // 既存DB: user_versionをチェックして差分マイグレーションのみ適用
        migrate_if_needed($pdo);
    }

    return $pdo;
}

/**
 * 必要に応じてマイグレーションを実行。
 * user_version (SQLiteの組み込みPRAGMA) でスキーマバージョンを管理。
 */
function migrate_if_needed(PDO $pdo): void {
    $current = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($current >= SCHEMA_VERSION) return;

    // v1 → v2: tags テーブルに archived カラムを追加
    if ($current < 2) {
        try {
            $pdo->exec("ALTER TABLE tags ADD COLUMN archived INTEGER NOT NULL DEFAULT 0");
        } catch (PDOException $e) {
            // 既にカラムが存在する場合（user_version未設定で手動追加された場合など）は無視
            if (strpos($e->getMessage(), 'duplicate column') === false) {
                throw $e;
            }
        }
    }

    $pdo->exec('PRAGMA user_version = ' . SCHEMA_VERSION);
}
