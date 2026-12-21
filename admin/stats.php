<?php
/**
 * "Cosa piace ai clienti": prodotti più guardati e ricerche senza risultati,
 * per decidere cosa ordinare. Solo totali: vedi includes/stats.php.
 */
require_once __DIR__ . '/../includes/stats.php';
require_admin();

$pdo = get_db();
stats_forget_old($pdo);

$days = (int) ($_GET['giorni'] ?? 30);
if (!isset(STATS_PERIODS[$days])) {
    $days = 30;
}
$products = stats_top_products($pdo, $days);
$searches = stats_missed_searches($pdo, $days);
$mostViews = $products === [] ? 0 : (int) $products[0]['views'];

$pageTitle = 'Statistiche · Admin';
$activeNav = 'stats';
require __DIR__ . '/../includes/admin-header.php';
?>

<div class="admin-toolbar">
  <h1>Cosa piace ai clienti</h1>
  <nav class="stats-periods" aria-label="Periodo">
    <?php foreach (STATS_PERIODS as $periodDays => $label): ?>
      <a href="<?= url('admin/stats.php?giorni=' . $periodDays) ?>"<?= $periodDays === $days ? ' class="active" aria-current="page"' : '' ?>><?= h($label) ?></a>
    <?php endforeach; ?>
  </nav>
</div>

<div class="stats-columns">
  <section>
    <h2>Prodotti più guardati</h2>
    <?php if ($products === []): ?>
      <p class="stats-empty">Ancora nessuna visita in questo periodo. I numeri compaiono appena un cliente apre una scheda prodotto.</p>
    <?php else: ?>
      <div class="admin-table-wrap">
        <table class="admin-table stats-table">
          <thead>
            <tr>
              <th>Prodotto</th>
              <th>Visite</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($products as $product): ?>
              <tr>
                <td>
                  <a class="stats-product" href="<?= url('admin/product-form.php?id=' . (int) $product['id']) ?>">
                    <?php if (!empty($product['image_path'])): ?>
                      <img src="<?= h(url($product['image_path'])) ?>" alt="" class="table-thumb" loading="lazy">
                    <?php endif; ?>
                    <span><small><?= h($product['brand']) ?></small><?= h(display_product_name($product['name'], decode_variants($product['variants']))) ?></span>
                  </a>
                </td>
                <td class="stats-views">
                  <strong><?= number_format((int) $product['views'], 0, ',', '.') ?></strong>
                  <span class="stats-bar" aria-hidden="true"><span style="width: <?= max(2, (int) round((int) $product['views'] / $mostViews * 100)) ?>%"></span></span>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <section>
    <h2>Cercati e non trovati</h2>
    <?php if ($searches === []): ?>
      <p class="stats-empty">Nessuna ricerca a vuoto in questo periodo. Qui compaiono le parole scritte nella ricerca del catalogo che non danno risultati.</p>
    <?php else: ?>
      <div class="admin-table-wrap">
        <table class="admin-table stats-table">
          <thead>
            <tr>
              <th>Ricerca</th>
              <th>Volte</th>
              <th>Ultima</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($searches as $search): ?>
              <tr>
                <td><?= h($search['term']) ?><?php if ($search['in_catalog']): ?><small class="stats-found">C'è già in catalogo, forse in un'altra categoria</small><?php endif; ?></td>
                <td><strong><?= number_format($search['times'], 0, ',', '.') ?></strong></td>
                <td class="stats-day"><?= h(italian_date(new DateTimeImmutable($search['last_day']))) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</div>

<p class="field-hint">Contiamo solo i totali di ogni giorno: non salviamo chi guarda o chi cerca. Le tue visite, finché sei collegato al pannello, non vengono contate.</p>

<?php require __DIR__ . '/../includes/admin-footer.php'; ?>
