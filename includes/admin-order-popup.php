<?php
/**
 * Popup "dettaglio ordine" dell'area admin: incasso, costo d'acquisto e
 * guadagno netto, per riga e in totale. Solo per l'admin: il cliente vede
 * il PDF, che non contiene mai i costi.
 *
 * @var array $order     riga della tabella orders
 * @var array $breakdown risultato di order_profit_breakdown()
 */

$orderId = (int)$order['id'];
$pieces = array_sum(array_map(static fn($line) => (int)$line['quantity'], $breakdown['lines']));
$hasProfit = $breakdown['revenue'] > 0 || $breakdown['cost'] > 0;
$margin = $breakdown['revenue'] > 0 ? (int)round($breakdown['net'] / $breakdown['revenue'] * 100) : null;
$excluded = [];
if ($breakdown['missing_cost'] > 0) {
    $excluded[] = $breakdown['missing_cost'] . ($breakdown['missing_cost'] === 1 ? ' articolo senza prezzo d\'acquisto' : ' articoli senza prezzo d\'acquisto');
}
if ($breakdown['on_request'] > 0) {
    $excluded[] = $breakdown['on_request'] . ($breakdown['on_request'] === 1 ? ' articolo su richiesta' : ' articoli su richiesta');
}
$amount = static fn(float $value): string => number_format($value, 2, ',', '.');
?>
<div class="notice-popup-overlay" data-order-popup="<?= $orderId ?>" hidden>
  <div class="notice-popup order-popup" role="dialog" aria-modal="true" aria-labelledby="orderPopupTitle<?= $orderId ?>" tabindex="-1">
    <button type="button" class="notice-popup-close" data-order-popup-close aria-label="Chiudi">&times;</button>

    <h2 id="orderPopupTitle<?= $orderId ?>">Ordine #<?= $orderId ?></h2>
    <p class="order-popup-meta">
      <?= h(date('d/m/Y H:i', strtotime($order['created_at']))) ?>
      · <?= h($order['customer_first_name'] . ' ' . $order['customer_last_name']) ?>
      · <a href="mailto:<?= h($order['customer_email']) ?>"><?= h($order['customer_email']) ?></a>
    </p>

    <div class="order-summary">
      <div class="order-summary-item">
        <span class="order-summary-label">Totale ordine</span>
        <strong class="order-summary-value"><?= format_price((float)$order['total']) ?></strong>
        <span class="order-summary-detail">
          <?= $pieces ?> <?= $pieces === 1 ? 'pezzo' : 'pezzi' ?>
          <?php if ((float)$order['discount_total'] > 0): ?> · sconto &minus;<?= $amount((float)$order['discount_total']) ?><?php endif; ?>
          <?php if ($breakdown['on_request'] > 0): ?> · + su richiesta<?php endif; ?>
        </span>
      </div>
      <div class="order-summary-item">
        <span class="order-summary-label">Costo</span>
        <strong class="order-summary-value"><?= $hasProfit ? format_price($breakdown['cost']) : '&mdash;' ?></strong>
        <span class="order-summary-detail">acquisto + <?= $amount(SHIPPING_COST) ?> sped. a pezzo</span>
      </div>
      <div class="order-summary-item order-summary-net">
        <span class="order-summary-label">Guadagno netto</span>
        <?php if ($hasProfit): ?>
          <strong class="order-summary-value <?= $breakdown['net'] >= 0 ? 'net-positive' : 'net-negative' ?>"><?= format_price($breakdown['net']) ?></strong>
          <span class="order-summary-detail"><?= $margin !== null ? 'margine ' . $margin . '%' : '' ?></span>
        <?php else: ?>
          <strong class="order-summary-value">&mdash;</strong>
          <span class="order-summary-detail">mancano i costi</span>
        <?php endif; ?>
      </div>
    </div>

    <?php if (!empty($excluded)): ?>
      <p class="order-popup-note">Esclusi da costo e guadagno: <?= h(implode(', ', $excluded)) ?>.</p>
    <?php endif; ?>

    <ul class="order-lines">
      <?php foreach ($breakdown['lines'] as $line): ?>
        <?php
          $quantity = (int)$line['quantity'];
          $purchasePrice = $line['purchase_price'] !== null ? (float)$line['purchase_price'] : null;
          $costDetail = $purchasePrice !== null ? $amount($purchasePrice) . ' + ' . $amount(SHIPPING_COST) . ' sped.' : '';
        ?>
        <li class="order-line">
          <?php if (!empty($line['image_path'])): ?>
            <img src="<?= h(url($line['image_path'])) ?>" alt="" class="table-thumb" loading="lazy">
          <?php else: ?>
            <span class="table-thumb img-placeholder">BD</span>
          <?php endif; ?>
          <div class="order-line-product">
            <span class="order-line-brand"><?= h($line['brand']) ?></span>
            <span class="order-line-name"><?= h($line['name']) ?></span>
            <?php if (!empty($line['variant'])): ?>
              <span class="order-line-variant"><?= h($line['variant']) ?></span>
            <?php endif; ?>
          </div>
          <dl class="order-line-figures">
            <div>
              <dt>Prezzo</dt>
              <?php if ($line['line_total'] === null): ?>
                <dd><span class="muted">su richiesta</span><small>qta <?= $quantity ?></small></dd>
              <?php else: ?>
                <dd>
                  <?= format_price((float)$line['line_total']) ?>
                  <small>
                    <?= $quantity ?> &times; <?= $amount((float)$line['unit_price']) ?>
                    <?php if ((int)$line['discount_percent'] > 0): ?> · &minus;<?= (int)$line['discount_percent'] ?>%<?php endif; ?>
                  </small>
                </dd>
              <?php endif; ?>
            </div>
            <div>
              <dt>Costo</dt>
              <?php if ($line['line_cost'] === null): ?>
                <dd><span class="table-empty">&mdash;</span><small>non impostato</small></dd>
              <?php else: ?>
                <dd>
                  <?= format_price($line['line_cost']) ?>
                  <small><?= $quantity > 1 ? $quantity . ' &times; (' . $costDetail . ')' : $costDetail ?></small>
                </dd>
              <?php endif; ?>
            </div>
            <div>
              <dt>Netto</dt>
              <?php if ($line['line_net'] === null): ?>
                <dd><span class="table-empty">&mdash;</span></dd>
              <?php else: ?>
                <dd class="<?= $line['line_net'] >= 0 ? 'net-positive' : 'net-negative' ?>">
                  <?= format_price($line['line_net']) ?>
                  <?php if ($line['line_total'] > 0): ?>
                    <small><?= (int)round($line['line_net'] / $line['line_total'] * 100) ?>%</small>
                  <?php endif; ?>
                </dd>
              <?php endif; ?>
            </div>
          </dl>
        </li>
      <?php endforeach; ?>
    </ul>

    <?php if (!empty($order['pdf_path'])): ?>
      <div class="order-popup-actions">
        <a href="<?= h(order_pdf_url($order)) ?>" class="btn btn-small" target="_blank" rel="noopener">Apri il PDF del preventivo</a>
      </div>
    <?php endif; ?>
  </div>
</div>
