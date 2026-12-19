<?php
declare(strict_types=1);

/**
 * Esporta dal database dello shop i soli dati pubblici servono alle storie.
 *
 * - Usa la stessa connessione dell'applicazione (includes/db.php → DATABASE_URL
 *   oppure DB_HOST/DB_NAME/DB_USER/DB_PASS).
 * - Sola lettura: sessione e transazione READ ONLY, nessuna scrittura possibile.
 * - Colonne elencate una per una: purchase_price, admins e orders non vengono
 *   mai letti.
 * - Non stampa mai dettagli di connessione.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 3) . '/includes/db.php';

try {
    $pdo = get_db();
    $pdo->exec('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY');
    $pdo->beginTransaction();

    $products = $pdo->query(
        'SELECT id, category, brand, name, product_type, variants, variant_prices, image_path,
                stock_quantity, orderable_quantity, price, is_special_edition, is_new_arrival
         FROM products ORDER BY id'
    )->fetchAll();

    $gallery = $pdo->query(
        'SELECT product_id, image_path FROM product_gallery_images ORDER BY product_id, sort_order, id'
    )->fetchAll();

    $offers = $pdo->query(
        'SELECT id, name, offer_price, active, created_at FROM offers ORDER BY created_at DESC'
    )->fetchAll();

    $offerProducts = $pdo->query('SELECT offer_id, product_id FROM offer_products')->fetchAll();

    $pdo->rollBack();

    echo json_encode(
        compact('products', 'gallery', 'offers', 'offerProducts'),
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
} catch (Throwable $e) {
    fwrite(STDERR, "Lettura del database non riuscita.\n");
    exit(1);
}
