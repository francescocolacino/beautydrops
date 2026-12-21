<?php
require_once __DIR__ . '/includes/functions.php';

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$pdo = get_db();
$stmt = $pdo->prepare('SELECT * FROM products WHERE id = :id');
$stmt->execute(['id' => $id]);
$product = $stmt->fetch();

if (!$product || !array_key_exists($product['category'], CATEGORIES)) {
    http_response_code(404);
    $pageTitle = 'Prodotto non trovato · ' . SITE_NAME;
    require __DIR__ . '/includes/header.php';
    echo '<section class="container empty-state"><p>Prodotto non trovato. <a href="' . h(url('index.php')) . '">Torna alla home</a>.</p></section>';
    require __DIR__ . '/includes/footer.php';
    exit;
}

$activeOfferProductIds = get_active_offer_product_ids($pdo);
$variants = decode_variants($product['variants']);
$isGroupedVariants = is_variant_groups($variants);
$displayName = display_product_name($product['name'], $variants);
$selectableVariants = selectable_variants($variants);
$basePrice = $product['price'] !== null ? (float) $product['price'] : null;
$variantPrices = $isGroupedVariants ? [] : decode_variant_prices($product['variant_prices'] ?? null);
$size = extract_product_size($product['name']);
$productImages = product_gallery_images($pdo, $product['image_path'] ?? null, (int)$product['id']);
$isUnavailable = is_brand_unavailable($product['brand']);

$stmt = $pdo->prepare(
    'SELECT * FROM products WHERE brand = :brand AND id != :id ORDER BY RANDOM() LIMIT 4'
);
$stmt->execute(['brand' => $product['brand'], 'id' => $product['id']]);
$related = $stmt->fetchAll();

$pageTitle = $displayName . ' · ' . $product['brand'] . ' · ' . SITE_NAME;
$activeSlug = $product['category'];
// Anteprima del link: il prezzo sta nel titolo perché Instagram e alcune app
// mostrano solo quello.
$share = [
    'title' => product_title($product, $displayName) . ($basePrice !== null ? ' · ' . format_price($basePrice) : ''),
    'description' => first_paragraph($product['description'] ?? null, 160) ?: category_label($product['category']),
    'product' => $product,
    'path' => 'product.php?id=' . (int)$product['id'],
];
// La foto principale deve esistere già al primo disegno della pagina, perché
// la transizione dalla card possa "allargarsi" su di lei.
$renderBlockingId = !empty($productImages) ? 'productGalleryMain' : null;
// L'assistente virtuale (footer) sa così di quale prodotto si sta parlando.
$chatbotProductId = (int)$product['id'];
require __DIR__ . '/includes/header.php';
?>

<section class="product-detail-section">
  <div class="container">
    <nav class="breadcrumb-trail" aria-label="Percorso">
      <a href="<?= url('index.php') ?>">Home</a>
      <span>/</span>
      <a href="<?= url('category.php?slug=' . $product['category']) ?>"><?= h(category_label($product['category'])) ?></a>
      <span>/</span>
      <span class="breadcrumb-current"><?= h($displayName) ?></span>
    </nav>

    <a href="<?= url('category.php?slug=' . $product['category']) ?>" class="product-back-link">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 12H5M11 6l-6 6 6 6" stroke-linecap="round" stroke-linejoin="round"/></svg>
      Indietro
    </a>

    <div class="product-detail">
      <div class="product-gallery">
        <div class="product-gallery-main">
          <?php if (!empty($productImages)): ?>
            <img src="<?= h(url($productImages[0])) ?>" alt="<?= h($displayName) ?>" id="productGalleryMain" data-product-gallery-main fetchpriority="high">
          <?php else: ?>
            <div class="img-placeholder">BD</div>
          <?php endif; ?>
        </div>
        <?php if (count($productImages) > 1): ?>
          <div class="product-gallery-thumbnails" aria-label="Altre fotografie di <?= h($displayName) ?>">
            <?php foreach ($productImages as $index => $imagePath): ?>
              <button
                type="button"
                class="product-gallery-thumbnail<?= $index === 0 ? ' active' : '' ?>"
                data-product-gallery-thumbnail
                data-image="<?= h(url($imagePath)) ?>"
                aria-label="Visualizza foto <?= $index + 1 ?> di <?= count($productImages) ?>"
                aria-current="<?= $index === 0 ? 'true' : 'false' ?>"
              >
                <img src="<?= h(url($imagePath)) ?>" alt="" loading="lazy">
              </button>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>

      <div class="product-detail-info" data-aos="fade-up">
        <span class="product-brand"><?= h($product['brand']) ?></span>
        <h1><?= h($displayName) ?></h1>

        <?= render_product_badges($product, $activeOfferProductIds) ?>

        <?php if ($basePrice !== null): ?>
          <p class="product-detail-price" data-product-price><?= format_price($basePrice) ?></p>
        <?php else: ?>
          <p class="product-detail-price product-detail-price-muted">Prezzo su richiesta</p>
        <?php endif; ?>

        <?php if ($size !== null): ?>
          <p class="product-detail-meta"><span>Formato</span> <?= h($size) ?></p>
        <?php endif; ?>

        <?php if (!empty($product['description'])): ?>
          <div class="product-detail-description">
            <span class="product-detail-label">Descrizione</span>
            <p><?= nl2br(h($product['description'])) ?></p>
          </div>
        <?php endif; ?>

        <form id="addToCartForm" data-product-id="<?= (int)$product['id'] ?>" data-requires-variant="<?= (!empty($selectableVariants) || $isGroupedVariants) ? '1' : '0' ?>">
          <?php if ($isGroupedVariants): ?>
            <div class="product-variant-groups" data-variant-groups>
              <?php foreach ($variants as $groupLabel => $groupOptions): ?>
                <div class="product-detail-variants" data-group-name="<?= h($groupLabel) ?>">
                  <span class="product-detail-label"><?= h($groupLabel) ?></span>
                  <?php if (count($groupOptions) > 6): ?>
                    <select class="variant-select">
                      <option value="">Seleziona <?= h(mb_strtolower($groupLabel)) ?>&hellip;</option>
                      <?php foreach ($groupOptions as $option): ?>
                        <option value="<?= h($option) ?>"><?= h($option) ?></option>
                      <?php endforeach; ?>
                    </select>
                  <?php else: ?>
                    <div class="variant-selector">
                      <?php foreach ($groupOptions as $option): ?>
                        <button type="button" class="variant-option" data-variant="<?= h($option) ?>"><?= h($option) ?></button>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
              <p class="variant-required-hint">Seleziona tutte le opzioni prima di aggiungere al carrello.</p>
            </div>
          <?php elseif (!empty($selectableVariants)): ?>
            <div class="product-detail-variants">
              <span class="product-detail-label">Colori e varianti disponibili</span>
              <div class="variant-selector">
                <?php foreach ($selectableVariants as $variant): ?>
                  <?php $variantPrice = resolve_variant_price($basePrice, $variantPrices, $variant); ?>
                  <button type="button" class="variant-option" data-variant="<?= h($variant) ?>"<?= $variantPrice !== null ? ' data-price="' . h((string)$variantPrice) . '"' : '' ?>><?= h($variant) ?></button>
                <?php endforeach; ?>
              </div>
              <p class="variant-required-hint">Seleziona una variante prima di aggiungere al carrello.</p>
            </div>
          <?php endif; ?>

          <div class="add-to-cart-row">
            <div class="qty-stepper">
              <button type="button" class="qty-decrease" aria-label="Diminuisci quantità">&minus;</button>
              <input type="number" class="qty-input" min="1" value="1" inputmode="numeric">
              <button type="button" class="qty-increase" aria-label="Aumenta quantità">+</button>
            </div>
            <?php if ($isUnavailable): ?>
              <button type="submit" class="btn-add-cart" disabled>Temporaneamente non disponibile</button>
            <?php else: ?>
              <button type="submit" class="btn-add-cart">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="9" cy="21" r="1.4"/><circle cx="19" cy="21" r="1.4"/><path d="M2.5 3h2.4l2.4 12.2a2 2 0 0 0 2 1.6h8.6a2 2 0 0 0 2-1.6L21.5 7H6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                Aggiungi al carrello
              </button>
            <?php endif; ?>
          </div>
        </form>
      </div>
    </div>

    <?php if (!empty($related)): ?>
      <div class="related-products" data-aos="fade-up">
        <h2 class="section-title-small">Altri prodotti <?= h($product['brand']) ?></h2>
        <div class="product-grid">
          <?php foreach ($related as $i => $item): ?>
            <?php $itemVariants = decode_variants($item['variants']); ?>
            <a href="<?= url('product.php?id=' . (int)$item['id']) ?>" class="product-card" data-aos="fade-up" data-aos-delay="<?= $i * 60 ?>">
              <div class="product-image">
                <?php if (!empty($item['image_path'])): ?>
                  <img src="<?= h(url($item['image_path'])) ?>" alt="<?= h($item['name']) ?>" loading="lazy">
                <?php else: ?>
                  <div class="img-placeholder">BD</div>
                <?php endif; ?>
              </div>
              <div class="product-body">
                <span class="product-brand"><?= h($item['brand']) ?></span>
                <h3 class="product-name"><?= h(display_product_name($item['name'], $itemVariants)) ?></h3>
                <?php if ($item['price'] !== null): ?>
                  <p class="product-price"><?= format_price((float)$item['price']) ?></p>
                <?php endif; ?>
              </div>
            </a>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php if ($isUnavailable): ?>
  <div class="notice-popup-overlay" data-unavailable-popup hidden>
    <div class="notice-popup" role="dialog" aria-modal="true" aria-labelledby="unavailablePopupTitle">
      <button type="button" class="notice-popup-close" data-unavailable-popup-close aria-label="Chiudi">&times;</button>
      <span class="eyebrow">Avviso</span>
      <h2 id="unavailablePopupTitle">Temporaneamente non disponibili</h2>
      <p>I trucchi <?= h(implode(' e ', UNAVAILABLE_BRANDS)) ?> al momento non sono ordinabili. Puoi continuare a sfogliarli e torneranno disponibili a breve.</p>
      <div class="notice-popup-actions">
        <button type="button" class="btn btn-primary" data-unavailable-popup-close>Ho capito</button>
        <a href="<?= url('category.php?slug=' . $product['category']) ?>" class="notice-popup-link">Scopri gli altri brand</a>
      </div>
    </div>
  </div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
