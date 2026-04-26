<?php
declare(strict_types=1);

function json_response($data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_error(string $message, int $status = 400): void {
    json_response(['error' => $message], $status);
}

function read_json(): array {
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) return [];
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        json_error('Invalid JSON body', 400);
    }
    return $data;
}

function now_utc(): string {
    return gmdate('Y-m-d\TH:i:s\Z');
}

function to_utc_iso(string $dt): string {
    try {
        $d = new DateTimeImmutable($dt);
        return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    } catch (Exception $e) {
        json_error('Invalid datetime: ' . $dt, 400);
    }
    return '';
}

function cors(): void {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

function hydrate_entry(PDO $pdo, array $row): array {
    $stmt = $pdo->prepare(
        'SELECT t.name FROM tags t
         JOIN time_entry_tags tet ON tet.tag_id = t.id
         WHERE tet.time_entry_id = ? ORDER BY t.name'
    );
    $stmt->execute([$row['id']]);
    $tags = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if ($row['end_at'] === null) {
        $start = new DateTimeImmutable($row['start_at']);
        $now   = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $row['duration_sec'] = max(0, $now->getTimestamp() - $start->getTimestamp());
        $row['is_running']   = true;
    } else {
        $row['is_running'] = false;
    }

    $row['tags']         = $tags;
    $row['duration_sec'] = (int)$row['duration_sec'];
    $row['project_id']   = $row['project_id'] !== null ? (int)$row['project_id'] : null;
    return $row;
}

function upsert_tag(PDO $pdo, string $name): int {
    $name = trim($name);
    if ($name === '') {
        throw new InvalidArgumentException('Empty tag name');
    }
    $stmt = $pdo->prepare('SELECT id, archived FROM tags WHERE name = ?');
    $stmt->execute([$name]);
    $row = $stmt->fetch();
    if ($row !== false) {
        // アーカイブ済みの同名タグがあれば自動復元する
        // （ユーザーが入力したのは再利用の意思と解釈）
        if ((int)$row['archived'] === 1) {
            $pdo->prepare('UPDATE tags SET archived = 0 WHERE id = ?')->execute([$row['id']]);
        }
        return (int)$row['id'];
    }

    $stmt = $pdo->prepare('INSERT INTO tags (name) VALUES (?)');
    $stmt->execute([$name]);
    return (int)$pdo->lastInsertId();
}

function sync_entry_tags(PDO $pdo, int $entryId, array $tagNames): void {
    $pdo->prepare('DELETE FROM time_entry_tags WHERE time_entry_id = ?')->execute([$entryId]);
    if (empty($tagNames)) return;

    $ins = $pdo->prepare('INSERT OR IGNORE INTO time_entry_tags (time_entry_id, tag_id) VALUES (?, ?)');
    foreach ($tagNames as $name) {
        if (!is_string($name)) continue;
        $tagId = upsert_tag($pdo, $name);
        $ins->execute([$entryId, $tagId]);
    }
}
