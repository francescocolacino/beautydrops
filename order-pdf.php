<?php
/**
 * Scarica il PDF di un preventivo. I file in assets/orders/ non sono
 * raggiungibili direttamente (li blocca router.php): passano da qui, che
 * controlla il codice segreto dell'ordine oppure la sessione admin.
 * Link generati da order_pdf_url() in includes/functions.php.
 */
require_once __DIR__ . '/includes/functions.php';

function order_pdf_not_found(): never
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Preventivo non trovato.';
    exit;
}

$orderId = filter_var($_GET['order'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$token = (string) ($_GET['token'] ?? '');
if ($orderId === false) {
    order_pdf_not_found();
}

$stmt = get_db()->prepare('SELECT id, access_token, pdf_path FROM orders WHERE id = :id');
$stmt->execute(['id' => $orderId]);
$order = $stmt->fetch();

$allowed = $order && (is_admin_logged_in() || ($token !== '' && hash_equals((string) $order['access_token'], $token)));
if (!$allowed || empty($order['pdf_path'])) {
    order_pdf_not_found();
}

// Solo il nome del file: un percorso salvato nel database non può portare
// fuori dalla cartella dei preventivi.
$file = ORDERS_DIR . basename((string) $order['pdf_path']);
if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'pdf' || !is_file($file)) {
    order_pdf_not_found();
}

session_write_close();
// La CSP delle pagine HTML bloccherebbe il visualizzatore PDF del browser.
header_remove('Content-Security-Policy');
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="preventivo-' . (int) $order['id'] . '.pdf"');
header('Content-Length: ' . filesize($file));
header('Cache-Control: private, no-store');
readfile($file);
