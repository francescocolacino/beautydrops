<?php
require_once __DIR__ . '/../includes/functions.php';
require_admin();

$pdo = get_db();

$orders = $pdo->query('SELECT * FROM orders ORDER BY created_at DESC')->fetchAll();

// Il costo d'acquisto è quello salvato al momento dell'ordine; per gli ordini
// precedenti (o se allora mancava) si ripiega su quello attuale del prodotto.
$itemRows = $pdo->query(
    'SELECT oi.order_id, oi.brand, oi.name, oi.variant, oi.quantity, oi.unit_price,
            oi.discount_percent, oi.line_total,
            COALESCE(oi.purchase_price, p.purchase_price) AS purchase_price,
            p.image_path
     FROM order_items oi
     LEFT JOIN products p ON p.id = oi.product_id
     ORDER BY oi.order_id, oi.id'
)->fetchAll();

$itemsByOrder = [];
foreach ($itemRows as $row) {
    $itemsByOrder[(int)$row['order_id']][] = $row;
}

$pageTitle = 'Ordini · Admin';
$activeNav = 'orders';
require __DIR__ . '/../includes/admin-header.php';
?>

<div class="admin-toolbar">
  <h1>Ordini</h1>
</div>

<?php if (empty($orders)): ?>
  <p class="empty-state">Nessun preventivo ricevuto finora.</p>
<?php else: ?>
<div class="admin-table-wrap">
  <table class="admin-table">
    <thead>
      <tr>
        <th>Data</th>
        <th>Cliente</th>
        <th>Email</th>
        <th>Articoli</th>
        <th>Totale</th>
        <th>Netto</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($orders as $order): ?>
        <?php
          $items = $itemsByOrder[(int)$order['id']] ?? [];
          $breakdown = order_profit_breakdown($items);
          $isPartial = $breakdown['on_request'] + $breakdown['missing_cost'] > 0;
          $hasProfit = $breakdown['revenue'] > 0 || $breakdown['cost'] > 0;
        ?>
        <tr>
          <td><?= h(date('d/m/Y H:i', strtotime($order['created_at']))) ?></td>
          <td><?= h($order['customer_first_name'] . ' ' . $order['customer_last_name']) ?></td>
          <td><?= h($order['customer_email']) ?></td>
          <td><?= count($items) ?></td>
          <td>
            <?= format_price((float)$order['total']) ?>
            <?php if ($order['has_price_on_request']): ?>
              <span class="muted">(+ articoli su richiesta)</span>
            <?php endif; ?>
          </td>
          <td class="col-net">
            <?php if ($hasProfit): ?>
              <span class="<?= $breakdown['net'] >= 0 ? 'net-positive' : 'net-negative' ?>"><?= format_price($breakdown['net']) ?></span>
              <?php if ($isPartial): ?><span class="cost-detail">parziale</span><?php endif; ?>
            <?php else: ?>
              <span class="muted">&mdash;</span>
            <?php endif; ?>
          </td>
          <td class="col-actions">
            <button type="button" class="btn btn-small" data-order-popup-open="<?= (int)$order['id'] ?>">Dettagli</button>
            <?php if (!empty($order['pdf_path'])): ?>
              <a href="<?= h(order_pdf_url($order)) ?>" class="btn btn-small" target="_blank" rel="noopener">PDF</a>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php foreach ($orders as $order): ?>
  <?php
    $breakdown = order_profit_breakdown($itemsByOrder[(int)$order['id']] ?? []);
    require __DIR__ . '/../includes/admin-order-popup.php';
  ?>
<?php endforeach; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/admin-footer.php'; ?>
