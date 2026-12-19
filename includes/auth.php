<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/security.php';

send_security_headers();
start_secure_session();

/** Dopo 4 ore senza attività l'admin deve rifare il login. */
const ADMIN_IDLE_TIMEOUT = 4 * 3600;

function is_admin_logged_in(): bool
{
    if (empty($_SESSION['admin_id'])) {
        return false;
    }
    $lastSeen = (int) ($_SESSION['admin_last_seen'] ?? 0);
    if ($lastSeen > 0 && time() - $lastSeen > ADMIN_IDLE_TIMEOUT) {
        end_admin_session();
        return false;
    }
    $_SESSION['admin_last_seen'] = time();
    return true;
}

function require_admin(): void
{
    if (!headers_sent()) {
        // Le pagine admin (ordini, prezzi d'acquisto) non devono restare in cache.
        header('Cache-Control: no-store, private');
    }
    if (!is_admin_logged_in()) {
        header('Location: ' . url('admin/login.php'));
        exit;
    }
}

function end_admin_session(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        if (ini_get('session.use_cookies') && !headers_sent()) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 3600,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }
        session_destroy();
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token()) . '">';
}

function csrf_verify(): void
{
    $submitted = $_POST['csrf_token'] ?? '';
    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $submitted)) {
        http_response_code(403);
        exit('Richiesta non valida (token di sicurezza mancante o scaduto). Torna indietro e riprova.');
    }
}
