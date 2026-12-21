<?php
/**
 * Statistiche del pannello (admin/stats.php): quante volte viene aperta ogni
 * scheda prodotto e quali ricerche non trovano nulla.
 *
 * Per scelta del titolare si contano solo i numeri: nel database c'è un totale
 * per giorno, mai chi ha guardato o cercato, l'indirizzo di rete o l'ora. Per
 * questo qui non si usa nemmeno rate_limit_allow(), che salva un'impronta
 * dell'indirizzo: gli abusi li fermano il limite per sessione in conta.php e
 * il numero massimo di parole diverse al giorno.
 */
require_once __DIR__ . '/chatbot.php';

const STATS_MIN_TERM_CHARS = 3;
const STATS_MAX_TERM_CHARS = 40;
/** Ricerche diverse salvate in un giorno: oltre, si aggiornano solo quelle già viste. */
const STATS_MAX_TERMS_PER_DAY = 300;
/** Oltre un anno i totali per giorno non servono più. */
const STATS_KEEP_DAYS = 400;
/** Giorni che si possono scegliere nel pannello. */
const STATS_PERIODS = [7 => '7 giorni', 30 => '30 giorni', 90 => '3 mesi', 365 => 'Un anno'];
const STATS_TODAY_SQL = "(NOW() AT TIME ZONE 'Europe/Rome')::date";

/** Non si contano il titolare che controlla il sito e i programmi automatici. */
function stats_visitor_counts(): bool
{
    $agent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    return $agent !== ''
        && preg_match('/bot|crawl|spider|slurp|preview|facebookexternalhit|headless|curl|wget|python/i', $agent) !== 1
        && !is_admin_logged_in();
}

function stats_count_view(PDO $pdo, int $productId): void
{
    $pdo->prepare(
        'INSERT INTO product_views (product_id, day, views)
         SELECT id, ' . STATS_TODAY_SQL . ', 1 FROM products WHERE id = :id
         ON CONFLICT (product_id, day) DO UPDATE SET views = product_views.views + 1'
    )->execute(['id' => $productId]);
}

/**
 * Parole cercate, ripulite. Null se è troppo corto o lungo, o se somiglia a
 * una mail o a un numero di telefono finito per sbaglio nella ricerca.
 */
function stats_clean_term(string $term): ?string
{
    if (str_contains($term, '@') || preg_match('/\d[\d\s.\/-]{5,}/', $term) === 1) {
        return null;
    }
    $term = stats_normalize($term);
    $length = strlen($term);
    return $length >= STATS_MIN_TERM_CHARS && $length <= STATS_MAX_TERM_CHARS ? $term : null;
}

/** Come normalizeSearch() in assets/js/main.js: "E.L.F." diventa "elf". */
function stats_normalize(string $text): string
{
    $text = strtr(mb_strtolower($text, 'UTF-8'), CHATBOT_ACCENTS);
    return trim((string) preg_replace(['/[^a-z0-9\s]+/', '/\s+/'], ['', ' '], $text));
}

function stats_count_missed_search(PDO $pdo, string $term): void
{
    $term = stats_clean_term($term);
    if ($term === null) {
        return;
    }
    $update = $pdo->prepare('UPDATE missed_searches SET times = times + 1 WHERE term = :term AND day = ' . STATS_TODAY_SQL);
    $update->execute(['term' => $term]);
    if ($update->rowCount() > 0) {
        return;
    }
    $pdo->prepare(
        'INSERT INTO missed_searches (term, day, times)
         SELECT :term, ' . STATS_TODAY_SQL . ', 1
         WHERE (SELECT COUNT(*) FROM missed_searches WHERE day = ' . STATS_TODAY_SQL . ') < ' . STATS_MAX_TERMS_PER_DAY . '
         ON CONFLICT (term, day) DO UPDATE SET times = missed_searches.times + 1'
    )->execute(['term' => $term]);
}

function stats_forget_old(PDO $pdo): void
{
    foreach (['product_views', 'missed_searches'] as $table) {
        $pdo->exec("DELETE FROM $table WHERE day < " . STATS_TODAY_SQL . ' - ' . STATS_KEEP_DAYS);
    }
}

/** @return list<array> prodotti con 'views', dal più guardato */
function stats_top_products(PDO $pdo, int $days, int $limit = 30): array
{
    $stmt = $pdo->prepare(
        'SELECT p.id, p.brand, p.name, p.variants, p.image_path, SUM(v.views) AS views
         FROM product_views v INNER JOIN products p ON p.id = v.product_id
         WHERE v.day > ' . STATS_TODAY_SQL . ' - CAST(:days AS INTEGER)
         GROUP BY p.id
         ORDER BY views DESC, p.brand ASC, p.name ASC
         LIMIT ' . $limit
    );
    $stmt->execute(['days' => $days]);
    return $stmt->fetchAll();
}

/**
 * Ricerche rimaste senza risultati, dalla più frequente. 'in_catalog' dice se
 * oggi un prodotto c'è: aggiunto dopo, oppure cercato nella categoria sbagliata.
 *
 * @return list<array{term: string, times: int, last_day: string, in_catalog: bool}>
 */
function stats_missed_searches(PDO $pdo, int $days, int $limit = 40): array
{
    $stmt = $pdo->prepare(
        'SELECT term, SUM(times) AS times, MAX(day) AS last_day
         FROM missed_searches
         WHERE day > ' . STATS_TODAY_SQL . ' - CAST(:days AS INTEGER)
         GROUP BY term
         ORDER BY times DESC, last_day DESC, term ASC
         LIMIT ' . $limit
    );
    $stmt->execute(['days' => $days]);
    $rows = $stmt->fetchAll();
    if ($rows === []) {
        return [];
    }
    $catalog = array_map(
        fn(array $product) => stats_normalize(product_search_text($product)),
        $pdo->query('SELECT brand, name, variants, product_type FROM products')->fetchAll()
    );
    return array_map(function (array $row) use ($catalog): array {
        $words = explode(' ', $row['term']);
        $inCatalog = false;
        foreach ($catalog as $text) {
            if (array_filter($words, fn(string $word) => !str_contains($text, $word)) === []) {
                $inCatalog = true;
                break;
            }
        }
        return ['term' => $row['term'], 'times' => (int) $row['times'], 'last_day' => $row['last_day'], 'in_catalog' => $inCatalog];
    }, $rows);
}
