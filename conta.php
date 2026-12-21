<?php
/**
 * Riceve da assets/js/main.js i conteggi per le statistiche del pannello:
 *   {"type": "view", "id": 12}             scheda prodotto aperta
 *   {"type": "search", "term": "kerastase"} ricerca senza risultati
 * Risponde sempre 204 quando la richiesta è valida, anche se poi non conta
 * nulla (titolare collegato, programmi automatici): al sito non interessa.
 */
require_once __DIR__ . '/includes/stats.php';

const STATS_SESSION_HOURLY_LIMIT = 200;

header('Cache-Control: no-store');

function conta_end(int $status): never
{
    http_response_code($status);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    conta_end(405);
}
if (!request_is_same_origin()) {
    conta_end(403);
}
$input = json_decode((string) file_get_contents('php://input', false, null, 0, 1024), true);
$type = is_array($input) ? ($input['type'] ?? null) : null;
$productId = $type === 'view' ? filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) : false;
$term = $type === 'search' && is_string($input['term'] ?? null) ? $input['term'] : '';
if ($productId === false && $term === '') {
    conta_end(400);
}
if (!stats_visitor_counts()) {
    conta_end(204);
}

// Limite per sessione: solo un numero e l'ora in cui riparte, non cosa si guarda.
$hour = intdiv(time(), 3600);
$count = ($_SESSION['stats_hour'] ?? null) === $hour ? (int) ($_SESSION['stats_count'] ?? 0) : 0;
$_SESSION['stats_hour'] = $hour;
$_SESSION['stats_count'] = $count + 1;
session_write_close();
if ($count >= STATS_SESSION_HOURLY_LIMIT) {
    conta_end(429);
}

try {
    $pdo = get_db();
    if ($productId !== false) {
        stats_count_view($pdo, $productId);
    } else {
        stats_count_missed_search($pdo, $term);
    }
} catch (Throwable $e) {
    error_log('Statistiche: ' . $e->getMessage());
    conta_end(503);
}
conta_end(204);
