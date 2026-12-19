<?php
/**
 * Endpoint dell'assistente virtuale (assets/js/chatbot.js). Riceve in JSON la
 * domanda, il prodotto della pagina e i prodotti dell'ultima risposta, e
 * restituisce testo, schede prodotto e domande suggerite. Nessun servizio
 * esterno: la risposta la costruisce chatbot_answer() in includes/chatbot.php.
 */
require_once __DIR__ . '/includes/chatbot.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function chat_json(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    chat_json(405, ['error' => 'Metodo non consentito.']);
}
if (!chatbot_is_enabled()) {
    chat_json(503, ['error' => 'L\'assistente non è attivo in questo momento.']);
}

$token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (empty($_SESSION['csrf_token']) || !is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
    chat_json(403, ['error' => 'La sessione è scaduta: ricarica la pagina e riprova.']);
}

$raw = (string) file_get_contents('php://input', false, null, 0, 8192);
$input = json_decode($raw, true);
$message = is_array($input) && is_string($input['message'] ?? null) ? trim($input['message']) : '';
if ($message === '') {
    chat_json(400, ['error' => 'Scrivi una domanda per iniziare.']);
}
if (mb_strlen($message) > CHATBOT_MAX_USER_CHARS) {
    $message = mb_substr($message, 0, CHATBOT_MAX_USER_CHARS);
}

$productId = filter_var($input['productId'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) ?: 0;
$contextIds = [];
foreach (array_slice(is_array($input['contextIds'] ?? null) ? $input['contextIds'] : [], 0, CHATBOT_MAX_CONTEXT_IDS) as $id) {
    $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id !== false) {
        $contextIds[$id] = $id;
    }
}

if (!chatbot_session_allows_question()) {
    chat_json(429, ['error' => 'Hai fatto molte domande in poco tempo: riprova tra qualche minuto.']);
}
// La sessione non serve più: si libera subito per le altre pagine aperte.
session_write_close();

try {
    $answer = chatbot_answer(get_db(), $message, $productId, array_values($contextIds));
} catch (Throwable $e) {
    error_log('Chatbot: ' . $e->getMessage());
    chat_json(500, ['error' => 'Non sono riuscito a rispondere. Riprova tra qualche istante.']);
}

chat_json(200, $answer);
