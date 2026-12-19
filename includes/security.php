<?php
/**
 * Protezioni comuni a tutte le pagine PHP, incluse da includes/auth.php prima
 * dell'avvio della sessione:
 * - intestazioni HTTP di sicurezza (CSP, anti-clickjacking, HSTS…);
 * - cookie di sessione "secure" quando il sito è servito in HTTPS (su Railway
 *   l'HTTPS termina sul proxy, che lo segnala con X-Forwarded-Proto);
 * - limiti di frequenza salvati nel database (tabella rate_limit_events),
 *   usati dal login admin e dall'invio dei preventivi.
 */

function request_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/**
 * Le pagine usano script e stili propri, Google Fonts e AOS da cdnjs; alcune
 * pagine admin hanno piccoli script inline (conferme di eliminazione), per
 * questo 'unsafe-inline' resta consentito sugli script.
 */
const CONTENT_SECURITY_POLICY = "default-src 'self'; "
    . "script-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com; "
    . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdnjs.cloudflare.com; "
    . "font-src 'self' https://fonts.gstatic.com; "
    . "img-src 'self' data: blob:; "
    . "connect-src 'self'; "
    . "frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'";

function send_security_headers(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    header('Content-Security-Policy: ' . CONTENT_SECURITY_POLICY);
    if (request_is_https()) {
        header('Strict-Transport-Security: max-age=15552000');
    }
    header_remove('X-Powered-By');
}

function start_secure_session(): void
{
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => request_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/**
 * Indirizzo del visitatore. Dietro il proxy di Railway REMOTE_ADDR è quello
 * del proxy: si usa l'ultimo indirizzo di X-Forwarded-For, cioè quello
 * aggiunto dal proxy stesso (i precedenti li può scrivere chiunque).
 */
function client_ip(): string
{
    $forwarded = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($forwarded !== '') {
        $parts = array_map('trim', explode(',', $forwarded));
        $last = end($parts);
        if (filter_var($last, FILTER_VALIDATE_IP)) {
            return $last;
        }
    }
    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'sconosciuto');
}

/**
 * Le richieste che modificano dati devono arrivare da una pagina di questo
 * sito: si rifiutano quelle che il browser segnala come provenienti da un
 * altro sito (Sec-Fetch-Site o Origin diverso dall'host).
 */
function request_is_same_origin(): bool
{
    $fetchSite = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
    if ($fetchSite === 'cross-site') {
        return false;
    }
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '') {
        return true;
    }
    $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
    if ($originHost === '') {
        return false;
    }
    // Host della richiesta, più quello inoltrato dal proxy (Railway) nel caso
    // in cui il proxy riscriva Host. Un altro sito non può impostare
    // X-Forwarded-Host da un browser senza una richiesta preliminare CORS,
    // che qui non viene mai autorizzata.
    $hosts = [(string) ($_SERVER['HTTP_HOST'] ?? '')];
    $forwardedHost = trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? ''))[0]);
    if ($forwardedHost !== '') {
        $hosts[] = $forwardedHost;
    }
    foreach ($hosts as $host) {
        if ($originHost === strtolower((string) preg_replace('/:\d+$/', '', $host))) {
            return true;
        }
    }
    return false;
}

/**
 * Identificativo anonimo per i limiti di frequenza: nel database finisce
 * solo un'impronta, mai l'indirizzo IP o l'email in chiaro.
 */
function rate_limit_key(string $value): string
{
    return hash('sha256', 'beautydrops-rate-limit|' . $value);
}

/** Eventi registrati per questo tipo e questo client nella finestra indicata. */
function rate_limit_count(PDO $pdo, string $bucket, string $client, int $windowSeconds): int
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM rate_limit_events
         WHERE bucket = :bucket AND client_key = :client
           AND created_at > NOW() - (:window * INTERVAL '1 second')"
    );
    $stmt->execute(['bucket' => $bucket, 'client' => rate_limit_key($client), 'window' => $windowSeconds]);
    return (int) $stmt->fetchColumn();
}

function rate_limit_record(PDO $pdo, string $bucket, string $client): void
{
    $pdo->prepare('INSERT INTO rate_limit_events (bucket, client_key) VALUES (:bucket, :client)')
        ->execute(['bucket' => $bucket, 'client' => rate_limit_key($client)]);
    // Pulizia occasionale: gli eventi servono solo per poche ore.
    if (random_int(1, 50) === 1) {
        $pdo->exec("DELETE FROM rate_limit_events WHERE created_at < NOW() - INTERVAL '1 day'");
    }
}

function rate_limit_clear(PDO $pdo, string $bucket, string $client): void
{
    $pdo->prepare('DELETE FROM rate_limit_events WHERE bucket = :bucket AND client_key = :client')
        ->execute(['bucket' => $bucket, 'client' => rate_limit_key($client)]);
}

/**
 * Registra un evento se il client è ancora sotto il limite ($max eventi in
 * $windowSeconds) e dice se l'azione è consentita.
 */
function rate_limit_allow(PDO $pdo, string $bucket, string $client, int $max, int $windowSeconds): bool
{
    if (rate_limit_count($pdo, $bucket, $client, $windowSeconds) >= $max) {
        return false;
    }
    rate_limit_record($pdo, $bucket, $client);
    return true;
}
