<?php
declare(strict_types=1);
// Script di manutenzione: si esegue solo da riga di comando, mai dal browser.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/functions.php';

/**
 * Aumenta (o abbassa, con un numero negativo) i prezzi di vendita di un brand
 * secondo i file data/price-changes/*.json: {"brand": "Rhode", "increase": 1.00}.
 *
 * Parte dai prezzi che ci sono in quel momento nel database, quindi rispetta
 * quelli cambiati dall'admin. Chi ha il prezzo su richiesta resta com'è, e il
 * prezzo d'acquisto non si tocca. Gira all'avvio del container, ma ogni file
 * vale una volta sola (registrato in data_migrations).
 */

try {
    $pdo = get_db();

    $changeFiles = glob(__DIR__ . '/../data/price-changes/*.json') ?: [];
    sort($changeFiles);

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS data_migrations (
            name VARCHAR(191) PRIMARY KEY,
            applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        )'
    );
    $markMigration = $pdo->prepare('INSERT INTO data_migrations (name) VALUES (:name) ON CONFLICT (name) DO NOTHING');
    $changePrices = $pdo->prepare(
        "UPDATE products
         SET price = price + CAST(:increase AS NUMERIC),
             variant_prices = CASE WHEN jsonb_typeof(variant_prices) = 'object' AND variant_prices <> '{}'::jsonb
                 THEN (SELECT jsonb_object_agg(key, value::numeric + CAST(:variant_increase AS NUMERIC)) FROM jsonb_each_text(variant_prices))
                 ELSE variant_prices END
         WHERE LOWER(TRIM(brand)) = LOWER(:brand) AND (price IS NOT NULL OR variant_prices IS NOT NULL)"
    );

    foreach ($changeFiles as $changeFile) {
        $change = json_decode((string) file_get_contents($changeFile), true, 512, JSON_THROW_ON_ERROR);
        $brand = trim((string) ($change['brand'] ?? ''));
        $increase = $change['increase'] ?? null;
        if ($brand === '' || !is_numeric($increase) || (float) $increase === 0.0) {
            throw new RuntimeException(basename($changeFile) . ' non indica brand e aumento.');
        }
        $increase = number_format((float) $increase, 2, '.', '');

        $pdo->beginTransaction();
        try {
            // Prima si segna il file: se due container partono insieme, il
            // secondo aspetta qui e poi salta, senza aumentare due volte.
            $markMigration->execute(['name' => 'price-changes/' . basename($changeFile)]);
            if ($markMigration->rowCount() === 0) {
                $pdo->rollBack();
                continue;
            }
            $changePrices->execute(['increase' => $increase, 'variant_increase' => $increase, 'brand' => $brand]);
            $changed = $changePrices->rowCount();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        echo basename($changeFile) . ": prezzo cambiato di {$increase} per {$changed} prodotti {$brand}\n";
    }
} catch (Throwable $e) {
    error_log('Cambio prezzi fallito: ' . $e->getMessage());
    fwrite(STDERR, "Errore durante il cambio dei prezzi.\n");
    exit(1);
}
