<?php
declare(strict_types=1);

const CONFIG_PATH        = __DIR__ . '/config.php';
const LOGIN_LOCK_PATH    = __DIR__ . '/.login_attempts.json';
const LOGIN_MAX_ATTEMPTS = 5;      // この回数連続で失敗したら
const LOGIN_LOCK_SEC     = 15 * 60; // 15分ロック
const MIN_PASSWORD_LEN   = 4;

// ============================================================
// config.php の読み書き
// ============================================================

function load_config(): ?array {
    if (!file_exists(CONFIG_PATH)) return null;
    $config = @require CONFIG_PATH;
    if (!is_array($config) || empty($config['password_hash'])) return null;
    return $config;
}

function save_config(array $config): void {
    $content  = "<?php\n";
    $content .= "// TimeTracker 設定ファイル (自動生成)\n";
    $content .= "// 生成日時: " . date('c') . "\n";
    $content .= "// このファイルを直接編集する際は構文に注意してください。\n";
    $content .= "return " . var_export($config, true) . ";\n";

    if (file_put_contents(CONFIG_PATH, $content, LOCK_EX) === false) {
        throw new RuntimeException('config.php の書き込みに失敗しました。ディレクトリの書き込み権限を確認してください。');
    }
    @chmod(CONFIG_PATH, 0600);
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate(CONFIG_PATH, true);
    }
}

// ============================================================
// セッション管理
// ============================================================

function ensure_session(?array $config = null): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;

    $config = $config ?? load_config();
    $name = $config['session_name'] ?? 'TIMETRACKER_SID';
    session_name($name);

    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $secure,
        'httponly' => true,
        // Strict にすると外部サイトからこのアプリへのfetch/XHRでCookieが送られなくなるため、
        // 実質CSRF対策として機能する。個人用のローカルツールには十分。
        'samesite' => 'Strict',
    ]);
    session_start();
}

// ============================================================
// 認証状態判定
// ============================================================

/**
 * 認証状態を返す:
 *   'unconfigured' - config.php が未作成
 *   'anonymous'    - 設定済だが未ログイン
 *   'authenticated'- ログイン済
 */
function auth_state(): string {
    $config = load_config();
    if ($config === null) return 'unconfigured';

    ensure_session($config);

    if (empty($_SESSION['authenticated'])) return 'anonymous';

    // セッション固定攻撃 / ハイジャック対策: UA・IPが変わっていたら破棄
    $fp = session_fingerprint();
    if (!empty($_SESSION['fingerprint']) && $_SESSION['fingerprint'] !== $fp) {
        session_destroy_cleanly();
        return 'anonymous';
    }

    // セッションタイムアウト（最終アクセスから24時間でログアウト）
    $last = $_SESSION['last_activity'] ?? 0;
    if ($last > 0 && time() - $last > 86400) {
        session_destroy_cleanly();
        return 'anonymous';
    }
    $_SESSION['last_activity'] = time();

    return 'authenticated';
}

function session_fingerprint(): string {
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return hash('sha256', $ua . '|' . $ip);
}

function session_destroy_cleanly(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        @setcookie(
            session_name(), '', time() - 42000,
            $params['path'], $params['domain'],
            $params['secure'], $params['httponly']
        );
    }
    @session_destroy();
}

// ============================================================
// ログイン失敗のレートリミット
// ============================================================

function login_rate_check(): array {
    if (!file_exists(LOGIN_LOCK_PATH)) return ['locked' => false, 'attempts' => 0];
    $raw = @file_get_contents(LOGIN_LOCK_PATH);
    $data = $raw ? @json_decode($raw, true) : null;
    if (!is_array($data)) return ['locked' => false, 'attempts' => 0];

    $attempts  = (int)($data['attempts']  ?? 0);
    $last_fail = (int)($data['last_fail'] ?? 0);
    $now = time();

    // ロック期間が経過していればリセット
    if ($attempts >= LOGIN_MAX_ATTEMPTS && ($now - $last_fail) < LOGIN_LOCK_SEC) {
        return [
            'locked'      => true,
            'attempts'    => $attempts,
            'retry_after' => LOGIN_LOCK_SEC - ($now - $last_fail),
        ];
    }
    if ($attempts >= LOGIN_MAX_ATTEMPTS && ($now - $last_fail) >= LOGIN_LOCK_SEC) {
        @unlink(LOGIN_LOCK_PATH);
        return ['locked' => false, 'attempts' => 0];
    }
    return ['locked' => false, 'attempts' => $attempts];
}

function login_record_fail(): void {
    $info = login_rate_check();
    $attempts = ($info['attempts'] ?? 0) + 1;
    @file_put_contents(LOGIN_LOCK_PATH, json_encode([
        'attempts'  => $attempts,
        'last_fail' => time(),
    ]), LOCK_EX);
}

function login_reset_attempts(): void {
    if (file_exists(LOGIN_LOCK_PATH)) @unlink(LOGIN_LOCK_PATH);
}

// ============================================================
// ログイン / ログアウト
// ============================================================

/**
 * パスワード検証。成功時はセッションを認証済みにする。
 * 戻り値: 'ok' / 'bad_password' / 'locked'
 */
function attempt_login(string $password): string {
    $rate = login_rate_check();
    if ($rate['locked']) return 'locked';

    $config = load_config();
    if ($config === null) return 'bad_password';

    if (!password_verify($password, $config['password_hash'])) {
        login_record_fail();
        return 'bad_password';
    }

    login_reset_attempts();

    ensure_session($config);
    session_regenerate_id(true); // セッション固定攻撃対策
    $_SESSION['authenticated'] = true;
    $_SESSION['login_at']      = time();
    $_SESSION['last_activity'] = time();
    $_SESSION['fingerprint']   = session_fingerprint();
    return 'ok';
}

function do_logout(): void {
    $config = load_config();
    if ($config !== null) ensure_session($config);
    session_destroy_cleanly();
}

// ============================================================
// 初回セットアップ
// ============================================================

function setup_password(string $password): void {
    if (load_config() !== null) {
        throw new RuntimeException('既にセットアップ済みです');
    }
    if (strlen($password) < MIN_PASSWORD_LEN) {
        throw new RuntimeException('パスワードは' . MIN_PASSWORD_LEN . '文字以上必要です');
    }
    save_config([
        'password_hash' => password_hash($password, PASSWORD_BCRYPT),
        'session_name'  => 'TIMETRACKER_SID',
        'created_at'    => gmdate('c'),
    ]);
}

// ============================================================
// APIゲート: 未認証リクエストを401で弾く（認証系エンドポイントは例外）
// ============================================================

function require_auth_for_api(string $resource, ?string $action): void {
    // /api/auth/* は誰でも呼べる（ログイン・状態確認・セットアップ用）
    if ($resource === 'auth') return;

    $state = auth_state();
    if ($state === 'authenticated') return;

    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'unauthorized', 'state' => $state], JSON_UNESCAPED_UNICODE);
    exit;
}
