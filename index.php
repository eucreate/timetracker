<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/auth.php';

cors();

// ============================================================
// ルーティング: まずリソース名を決定する
// ============================================================
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';

// スクリプトが置かれているディレクトリ（例: /timetracker）を前から除去
$scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
if ($scriptDir !== '' && strpos($uri, $scriptDir) === 0) {
    $uri = substr($uri, strlen($scriptDir));
}

// /api プレフィックスを取り除く
$path = preg_replace('#^/api(\.php)?#', '', $uri) ?? '';
$path = '/' . ltrim($path, '/');

$method   = $_SERVER['REQUEST_METHOD'];
$segments = array_values(array_filter(explode('/', $path), fn($s) => $s !== ''));
$resource = $segments[0] ?? '';

$isNumericSecond = isset($segments[1]) && ctype_digit((string)$segments[1]);
$id     = $isNumericSecond ? (int)$segments[1] : null;
$action = $isNumericSecond ? ($segments[2] ?? null) : ($segments[1] ?? null);

// ============================================================
// 認証ゲート: /api/auth/* 以外はログイン必須
// （auth.phpが認証状態を返し、未認証なら401 JSONを返して終了する）
// ============================================================
require_auth_for_api($resource, $action);

try {
    switch ($resource) {
        case 'auth':     handle_auth($method, $action); break;
        case 'entries':  handle_entries($method, $id, $action); break;
        case 'projects': handle_projects($method, $id); break;
        case 'tags':     handle_tags($method, $id); break;
        case 'report':   handle_report($method, $action); break;
        case 'export':   handle_export($method); break;
        case '':         json_response(['name' => 'TimeTracker API', 'version' => '1.1']);
        default:         json_error('Not found: ' . $resource, 404);
    }
} catch (PDOException $e) {
    json_error('DB error: ' . $e->getMessage(), 500);
} catch (Throwable $e) {
    json_error('Server error: ' . $e->getMessage(), 500);
}

// ===================== Entries =====================

function handle_entries(string $method, ?int $id, ?string $action): void {
    $pdo = db();

    if ($method === 'GET' && $id === null && $action === 'current') {
        $row = $pdo->query('SELECT * FROM time_entries WHERE end_at IS NULL ORDER BY start_at DESC LIMIT 1')->fetch();
        json_response($row ? hydrate_entry($pdo, $row) : null);
    }

    if ($method === 'POST' && $id !== null && $action === 'stop') {
        $stmt = $pdo->prepare('SELECT * FROM time_entries WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row)          json_error('Entry not found', 404);
        if ($row['end_at']) json_error('Already stopped', 409);

        $start    = new DateTimeImmutable($row['start_at']);
        $end      = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $duration = $end->getTimestamp() - $start->getTimestamp();

        $pdo->prepare('UPDATE time_entries SET end_at = ?, duration_sec = ? WHERE id = ?')
            ->execute([$end->format('Y-m-d\TH:i:s\Z'), $duration, $id]);

        $stmt->execute([$id]);
        json_response(hydrate_entry($pdo, $stmt->fetch()));
    }

    if ($id === null) {
        if ($method === 'GET')  list_entries();
        if ($method === 'POST') create_entry();
        json_error('Method not allowed', 405);
    }

    if ($method === 'GET') {
        $stmt = $pdo->prepare('SELECT * FROM time_entries WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) json_error('Not found', 404);
        json_response(hydrate_entry($pdo, $row));
    }
    if ($method === 'PUT' || $method === 'PATCH') update_entry($id);
    if ($method === 'DELETE') {
        $pdo->prepare('DELETE FROM time_entries WHERE id = ?')->execute([$id]);
        json_response(['deleted' => true]);
    }

    json_error('Method not allowed', 405);
}

function list_entries(): void {
    $pdo = db();
    $params = [];
    $where  = [];

    if (!empty($_GET['from'])) {
        $where[] = 'start_at >= ?';
        $params[] = to_utc_iso($_GET['from']);
    }
    if (!empty($_GET['to'])) {
        $where[] = 'start_at < ?';
        $params[] = to_utc_iso($_GET['to']);
    }
    if (!empty($_GET['project_id'])) {
        $where[] = 'project_id = ?';
        $params[] = (int)$_GET['project_id'];
    }

    $sql = 'SELECT * FROM time_entries';
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    $sql .= ' ORDER BY start_at DESC LIMIT 500';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $out  = array_map(fn($r) => hydrate_entry($pdo, $r), $rows);
    json_response($out);
}

function create_entry(): void {
    $pdo  = db();
    $data = read_json();

    $running = $pdo->query('SELECT id, start_at FROM time_entries WHERE end_at IS NULL LIMIT 1')->fetch();
    if ($running) {
        $start    = new DateTimeImmutable($running['start_at']);
        $end      = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $duration = $end->getTimestamp() - $start->getTimestamp();
        $pdo->prepare('UPDATE time_entries SET end_at = ?, duration_sec = ? WHERE id = ?')
            ->execute([$end->format('Y-m-d\TH:i:s\Z'), $duration, $running['id']]);
    }

    $description = (string)($data['description'] ?? '');
    $projectId   = isset($data['project_id']) && $data['project_id'] !== '' ? (int)$data['project_id'] : null;
    $startAt     = !empty($data['start_at']) ? to_utc_iso($data['start_at']) : now_utc();
    $endAt       = !empty($data['end_at'])   ? to_utc_iso($data['end_at'])   : null;
    $duration    = null;

    if ($endAt !== null) {
        $s = new DateTimeImmutable($startAt);
        $e = new DateTimeImmutable($endAt);
        $duration = max(0, $e->getTimestamp() - $s->getTimestamp());
    }

    $pdo->prepare(
        'INSERT INTO time_entries (description, project_id, start_at, end_at, duration_sec)
         VALUES (?, ?, ?, ?, ?)'
    )->execute([$description, $projectId, $startAt, $endAt, $duration]);

    $id = (int)$pdo->lastInsertId();

    if (!empty($data['tags']) && is_array($data['tags'])) {
        sync_entry_tags($pdo, $id, $data['tags']);
    }

    $stmt = $pdo->prepare('SELECT * FROM time_entries WHERE id = ?');
    $stmt->execute([$id]);
    json_response(hydrate_entry($pdo, $stmt->fetch()), 201);
}

function update_entry(int $id): void {
    $pdo  = db();
    $data = read_json();

    $stmt = $pdo->prepare('SELECT * FROM time_entries WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) json_error('Not found', 404);

    $description = array_key_exists('description', $data) ? (string)$data['description'] : $row['description'];
    $projectId   = array_key_exists('project_id', $data)
        ? ($data['project_id'] === null || $data['project_id'] === '' ? null : (int)$data['project_id'])
        : $row['project_id'];
    $startAt = array_key_exists('start_at', $data) && $data['start_at'] ? to_utc_iso($data['start_at']) : $row['start_at'];
    $endAt   = array_key_exists('end_at',   $data)
        ? ($data['end_at'] ? to_utc_iso($data['end_at']) : null)
        : $row['end_at'];

    $duration = null;
    if ($endAt !== null) {
        $s = new DateTimeImmutable($startAt);
        $e = new DateTimeImmutable($endAt);
        $duration = max(0, $e->getTimestamp() - $s->getTimestamp());
    }

    $pdo->prepare(
        'UPDATE time_entries SET description = ?, project_id = ?, start_at = ?, end_at = ?, duration_sec = ? WHERE id = ?'
    )->execute([$description, $projectId, $startAt, $endAt, $duration, $id]);

    if (array_key_exists('tags', $data) && is_array($data['tags'])) {
        sync_entry_tags($pdo, $id, $data['tags']);
    }

    $stmt->execute([$id]);
    json_response(hydrate_entry($pdo, $stmt->fetch()));
}

// ===================== Projects =====================

function handle_projects(string $method, ?int $id): void {
    $pdo = db();

    if ($id === null) {
        if ($method === 'GET') {
            $includeArchived = !empty($_GET['include_archived']);
            $sql = $includeArchived
                ? 'SELECT * FROM projects ORDER BY archived ASC, name ASC'
                : 'SELECT * FROM projects WHERE archived = 0 ORDER BY name';
            $rows = $pdo->query($sql)->fetchAll();
            foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['archived'] = (bool)$r['archived']; }
            json_response($rows);
        }
        if ($method === 'POST') {
            $data = read_json();
            $name = trim((string)($data['name'] ?? ''));
            if ($name === '') json_error('name is required');
            $color = (string)($data['color'] ?? '#9e9e9e');
            $client = $data['client'] ?? null;
            try {
                $pdo->prepare('INSERT INTO projects (name, color, client) VALUES (?, ?, ?)')
                    ->execute([$name, $color, $client]);
            } catch (PDOException $e) {
                json_error('同名のプロジェクトが既に存在します', 409);
            }
            $pid  = (int)$pdo->lastInsertId();
            $stmt = $pdo->prepare('SELECT * FROM projects WHERE id = ?');
            $stmt->execute([$pid]);
            json_response($stmt->fetch(), 201);
        }
        json_error('Method not allowed', 405);
    }

    if ($method === 'PUT' || $method === 'PATCH') {
        $data = read_json();
        $stmt = $pdo->prepare('SELECT * FROM projects WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) json_error('Not found', 404);

        $name   = (string)($data['name']   ?? $row['name']);
        $color  = (string)($data['color']  ?? $row['color']);
        $client = array_key_exists('client', $data) ? $data['client'] : $row['client'];
        $arch   = array_key_exists('archived', $data) ? ($data['archived'] ? 1 : 0) : (int)$row['archived'];

        $pdo->prepare('UPDATE projects SET name = ?, color = ?, client = ?, archived = ? WHERE id = ?')
            ->execute([$name, $color, $client, $arch, $id]);
        $stmt->execute([$id]);
        json_response($stmt->fetch());
    }
    if ($method === 'DELETE') {
        $pdo->prepare('DELETE FROM projects WHERE id = ?')->execute([$id]);
        json_response(['deleted' => true]);
    }
    json_error('Method not allowed', 405);
}

// ===================== Tags =====================

function handle_tags(string $method, ?int $id): void {
    $pdo = db();

    if ($id === null) {
        if ($method === 'GET') {
            $includeArchived = !empty($_GET['include_archived']);
            $sql = $includeArchived
                ? 'SELECT * FROM tags ORDER BY archived ASC, name ASC'
                : 'SELECT * FROM tags WHERE archived = 0 ORDER BY name';
            $rows = $pdo->query($sql)->fetchAll();
            foreach ($rows as &$r) {
                $r['id']       = (int)$r['id'];
                $r['archived'] = (bool)$r['archived'];
            }
            json_response($rows);
        }
        if ($method === 'POST') {
            $data = read_json();
            $name = trim((string)($data['name'] ?? ''));
            if ($name === '') json_error('name is required');
            $id = upsert_tag($pdo, $name);
            $stmt = $pdo->prepare('SELECT * FROM tags WHERE id = ?');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            $row['id']       = (int)$row['id'];
            $row['archived'] = (bool)$row['archived'];
            json_response($row, 201);
        }
        json_error('Method not allowed', 405);
    }

    if ($method === 'PATCH' || $method === 'PUT') {
        $data = read_json();
        $stmt = $pdo->prepare('SELECT * FROM tags WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) json_error('Not found', 404);

        $name = array_key_exists('name', $data) ? trim((string)$data['name']) : $row['name'];
        if ($name === '') json_error('name cannot be empty');
        $archived = array_key_exists('archived', $data)
            ? ($data['archived'] ? 1 : 0)
            : (int)$row['archived'];

        try {
            $pdo->prepare('UPDATE tags SET name = ?, archived = ? WHERE id = ?')
                ->execute([$name, $archived, $id]);
        } catch (PDOException $e) {
            json_error('同名のタグが既に存在します', 409);
        }
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        $row['id']       = (int)$row['id'];
        $row['archived'] = (bool)$row['archived'];
        json_response($row);
    }

    if ($method === 'DELETE') {
        $pdo->prepare('DELETE FROM tags WHERE id = ?')->execute([$id]);
        json_response(['deleted' => true]);
    }
    json_error('Method not allowed', 405);
}

// ===================== Report =====================

function handle_report(string $method, ?string $action): void {
    if ($method !== 'GET') json_error('Method not allowed', 405);
    $pdo  = db();
    $from = !empty($_GET['from']) ? to_utc_iso($_GET['from']) : null;
    $to   = !empty($_GET['to'])   ? to_utc_iso($_GET['to'])   : null;

    $where  = ['end_at IS NOT NULL'];
    $params = [];
    if ($from) { $where[] = 'start_at >= ?'; $params[] = $from; }
    if ($to)   { $where[] = 'start_at <  ?'; $params[] = $to; }
    $whereSql = implode(' AND ', $where);

    if ($action === 'by-project') {
        $sql = "SELECT COALESCE(p.id, 0) AS project_id,
                       COALESCE(p.name, '(未割当)') AS project_name,
                       COALESCE(p.color, '#9e9e9e') AS color,
                       SUM(te.duration_sec) AS total_sec,
                       COUNT(te.id) AS entry_count
                FROM time_entries te
                LEFT JOIN projects p ON p.id = te.project_id
                WHERE $whereSql
                GROUP BY project_id, project_name, color
                ORDER BY total_sec DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['total_sec']   = (int)$r['total_sec'];
            $r['entry_count'] = (int)$r['entry_count'];
        }
        json_response($rows);
    }

    if ($action === 'by-day') {
        $offMin = (int)($_GET['tz_offset_min'] ?? 0);
        $sql = "SELECT date(datetime(start_at, ? || ' minutes')) AS day,
                       SUM(duration_sec) AS total_sec
                FROM time_entries
                WHERE $whereSql
                GROUP BY day ORDER BY day";
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([$offMin], $params));
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) { $r['total_sec'] = (int)$r['total_sec']; }
        json_response($rows);
    }

    $sql = "SELECT SUM(duration_sec) AS total_sec, COUNT(id) AS entry_count
            FROM time_entries WHERE $whereSql";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $sum = $stmt->fetch() ?: ['total_sec' => 0, 'entry_count' => 0];
    json_response([
        'total_sec'   => (int)($sum['total_sec']   ?? 0),
        'entry_count' => (int)($sum['entry_count'] ?? 0),
    ]);
}

// ===================== CSV Export =====================

function handle_export(string $method): void {
    if ($method !== 'GET') json_error('Method not allowed', 405);
    $pdo = db();

    $where  = ['te.end_at IS NOT NULL'];
    $params = [];
    if (!empty($_GET['from'])) { $where[] = 'te.start_at >= ?'; $params[] = to_utc_iso($_GET['from']); }
    if (!empty($_GET['to']))   { $where[] = 'te.start_at <  ?'; $params[] = to_utc_iso($_GET['to']); }

    $sql = "SELECT te.id, te.description, te.start_at, te.end_at, te.duration_sec,
                   p.name AS project_name, p.client AS client_name
            FROM time_entries te
            LEFT JOIN projects p ON p.id = te.project_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY te.start_at DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $filename = 'time_entries_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['ID', 'Description', 'Project', 'Client', 'Start', 'End', 'Duration (sec)', 'Duration (h:m:s)', 'Tags']);

    $tagStmt = $pdo->prepare(
        'SELECT t.name FROM tags t
         JOIN time_entry_tags tet ON tet.tag_id = t.id
         WHERE tet.time_entry_id = ?'
    );

    while ($r = $stmt->fetch()) {
        $tagStmt->execute([$r['id']]);
        $tags = $tagStmt->fetchAll(PDO::FETCH_COLUMN);
        $dur  = (int)$r['duration_sec'];
        $hms  = sprintf('%02d:%02d:%02d', intdiv($dur, 3600), intdiv($dur % 3600, 60), $dur % 60);
        fputcsv($out, [
            $r['id'], $r['description'], $r['project_name'], $r['client_name'],
            $r['start_at'], $r['end_at'], $dur, $hms, implode(', ', $tags),
        ]);
    }
    fclose($out);
    exit;
}

// ===================== Auth =====================

function handle_auth(string $method, ?string $action): void {
    // GET /auth/status - 認証状態を問い合わせ
    if ($method === 'GET' && ($action === 'status' || $action === 'state')) {
        json_response(['state' => auth_state()]);
    }

    // POST /auth/setup - 初回パスワード設定
    if ($method === 'POST' && $action === 'setup') {
        $data = read_json();
        $password = (string)($data['password'] ?? '');
        try {
            setup_password($password);
        } catch (RuntimeException $e) {
            json_error($e->getMessage(), 400);
        }
        // 設定完了後、そのままログイン状態にしてしまう
        attempt_login($password);
        json_response(['state' => 'authenticated']);
    }

    // POST /auth/login - ログイン
    if ($method === 'POST' && $action === 'login') {
        $data = read_json();
        $password = (string)($data['password'] ?? '');
        $result = attempt_login($password);
        if ($result === 'locked') {
            usleep(300000);
            json_error('ログイン試行回数が多すぎます。しばらく待ってから再試行してください。', 429);
        }
        if ($result !== 'ok') {
            // タイミング攻撃を難しくするため少し待たせる
            usleep(800000);
            json_error('パスワードが違います', 401);
        }
        json_response(['state' => 'authenticated']);
    }

    // POST /auth/logout
    if ($method === 'POST' && $action === 'logout') {
        do_logout();
        json_response(['state' => 'anonymous']);
    }

    json_error('Not found', 404);
}
