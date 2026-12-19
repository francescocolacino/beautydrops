<?php
/**
 * Router del server PHP integrato (`php -S ... -t /app /app/router.php`, usato
 * in produzione dal Dockerfile). Il server pubblicherebbe tutta la cartella
 * del progetto e ignora i file .htaccess: qui si decide cosa il browser può
 * raggiungere, con un elenco di cose ammesse invece che di cose vietate.
 *
 * Ammessi:
 * - le pagine PHP nella radice (tranne config.php e router.php);
 * - le pagine PHP di admin/ (che controllano da sole il login);
 * - i file statici di assets/, tranne i preventivi in assets/orders/ (si
 *   scaricano da order-pdf.php) e qualunque file eseguibile come PHP.
 * Tutto il resto (scripts/, includes/, lib/, data/, file nascosti,
 * Dockerfile, schema.sql…) risponde 404.
 *
 * Restituendo false il server gestisce la richiesta come farebbe senza router.
 */

const ROUTER_PRIVATE_ROOT_FILES = ['config.php', 'router.php'];
const ROUTER_EXECUTABLE_EXTENSIONS = ['php', 'phtml', 'phar', 'pht', 'phps', 'php3', 'php4', 'php5', 'php7', 'php8', 'inc'];

function router_not_found(): bool
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo 'Not found';
    return true;
}

// Percorso normalizzato ("//scripts", "/./scripts", "/x/../scripts" e
// "%2e%2e/scripts" finiscono tutti sullo stesso elenco di segmenti). Niente
// parse_url(): leggerebbe "//scripts/..." come nome di un host.
$path = rawurldecode(explode('?', (string) ($_SERVER['REQUEST_URI'] ?? '/'), 2)[0]);
if (str_contains($path, "\0")) {
    return router_not_found();
}
$segments = [];
foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
    if ($segment === '' || $segment === '.') {
        continue;
    }
    if ($segment === '..') {
        array_pop($segments);
        continue;
    }
    $segments[] = $segment;
}
$lower = array_map('strtolower', $segments);

// File e cartelle nascosti (.git, .env, .htaccess, .github…).
foreach ($lower as $segment) {
    if ($segment[0] === '.') {
        return router_not_found();
    }
}

$count = count($lower);
$extension = $count > 0 ? strtolower(pathinfo($lower[$count - 1], PATHINFO_EXTENSION)) : '';

if ($count === 0) {
    return false;
}
if ($count === 1) {
    $isPage = $extension === 'php' && !in_array($lower[0], ROUTER_PRIVATE_ROOT_FILES, true);
    return $isPage || in_array($lower[0], ['admin', 'assets'], true) ? false : router_not_found();
}
if ($lower[0] === 'admin') {
    return $count === 2 && $extension === 'php' ? false : router_not_found();
}
if ($lower[0] === 'assets') {
    if ($lower[1] === 'orders' || in_array($extension, ROUTER_EXECUTABLE_EXTENSIONS, true)) {
        return router_not_found();
    }
    // File statico: lo serve il server integrato, che scarta le intestazioni
    // impostate qui. Non serve: i file di assets/ non sono pagine eseguibili.
    return false;
}

return router_not_found();
