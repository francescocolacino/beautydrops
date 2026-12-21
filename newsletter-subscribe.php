<?php
require_once __DIR__ . '/includes/newsletter.php';

header('Cache-Control: no-store, private');
$json = str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');

function newsletter_subscribe_reply(int $status, string $message, bool $json): never
{
    $title = $status === 200 ? newsletter_thanks()['title'] : '';
    if ($json) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $status === 200, 'title' => $title, 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    $_SESSION['newsletter_result'] = ['state' => $status === 200 ? 'received' : 'problem', 'title' => $title, 'message' => $message];
    header('Location: ' . url('newsletter.php'), true, 303);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Metodo non consentito.');
}
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 8192) {
    newsletter_subscribe_reply(413, 'Il modulo è troppo grande. Ricarica la pagina e riprova.', $json);
}
// Rifiuta richieste non valide prima di aprire il database.
$token = $_POST['csrf_token'] ?? null;
if (!request_is_same_origin() || !is_string($token) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
    newsletter_subscribe_reply(403, 'La sessione è scaduta: ricarica la pagina e riprova.', $json);
}
if (($_POST['consent'] ?? null) !== '1') {
    newsletter_subscribe_reply(422, 'Per iscriverti, acconsenti a ricevere offerte e novità via email.', $json);
}
if (!is_string($_POST['email'] ?? null) || newsletter_normalize_email($_POST['email']) === null) {
    newsletter_subscribe_reply(422, 'Inserisci un indirizzo email valido.', $json);
}
if (!is_string($_POST['website'] ?? '') || trim($_POST['website'] ?? '') !== '') {
    newsletter_subscribe_reply(200, newsletter_thanks()['message'], $json);
}
try {
    [$status, $message] = newsletter_handle_subscribe(get_db(), $_POST);
} catch (Throwable $e) {
    error_log('Newsletter: iscrizione temporaneamente non disponibile.');
    $status = 503;
    $message = 'Non siamo riusciti a registrare la richiesta. Riprova tra poco.';
}
newsletter_subscribe_reply($status, $message, $json);
