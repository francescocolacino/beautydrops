<?php
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/finder.php';

$pdo = get_db();

$offers = $pdo->query(
    'SELECT * FROM offers WHERE ' . OFFER_ON_SQL . ' ORDER BY created_at DESC'
)->fetchAll();

foreach ($offers as &$offer) {
    $offer['products'] = get_offer_products($pdo, (int)$offer['id']);
    $offer['savings'] = calculate_offer_savings((float)$offer['offer_price'], $offer['products']);
}
unset($offer);

// Prodotti scelti dall'admin (checkbox nel form prodotto) per la sezione
// "Nuovi prodotti arrivati": i più recenti per primi.
$newArrivals = $pdo->query(
    'SELECT * FROM products WHERE is_new_arrival = TRUE ORDER BY created_at DESC, brand ASC, name ASC'
)->fetchAll();
$activeOfferProductIds = get_active_offer_product_ids($pdo);

// "Trova il tuo prodotto": in home c'è già la prima domanda, il resto è in trova.php.
$finderCatalog = finder_catalog($pdo);
$finderZones = finder_options($finderCatalog, 'zona', '');
$finderPhotos = finder_photos($finderCatalog, 'zona', '', $finderZones, $activeOfferProductIds);

// Fascia dei brand sotto l'apertura: tutti i brand in catalogo, nell'ordine
// delle pagine categoria, ognuno con il link alla sua sezione.
$brandLinks = [];
$brandRows = $pdo->query(
    'SELECT category, brand, COUNT(*) AS total FROM products GROUP BY category, brand'
)->fetchAll();
foreach (array_keys(CATEGORIES) as $categorySlug) {
    $countsByBrand = [];
    foreach ($brandRows as $row) {
        if ($row['category'] === $categorySlug) {
            // order_brands_by_priority() ordina anche per numero di prodotti.
            $countsByBrand[$row['brand']] = array_fill(0, (int)$row['total'], true);
        }
    }
    foreach (array_keys(order_brands_by_priority($countsByBrand)) as $brand) {
        if (!isset($brandLinks[$brand])) {
            $brandLinks[$brand] = url('category.php?slug=' . $categorySlug) . '#' . brand_anchor($brand);
        }
    }
}

$categoryIcons = [
    'cosmetici' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M9 3h6l1 3H8l1-3Z" stroke-linejoin="round"/><path d="M8 6h8l1 4a6 6 0 0 1-4 8.5V21h-2v-2.5A6 6 0 0 1 7 10l1-4Z" stroke-linejoin="round"/></svg>',
    'elettronica' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="7" y="2.5" width="10" height="19" rx="2"/><path d="M10 5h4M11 18.5h2" stroke-linecap="round"/></svg>',
    'abbigliamento' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M5 8h14l1 13H4L5 8Z" stroke-linejoin="round"/><path d="M9 9V6a3 3 0 0 1 6 0v3" stroke-linecap="round"/></svg>',
];

// Nella lettera che esce dalla busta ci sono prodotti veri: i nuovi arrivi,
// oppure quelli in offerta se non ci sono novità con la foto.
$letterProducts = array_slice(array_values(array_filter(
    array_merge($newArrivals, ...array_column($offers, 'products')),
    fn($p) => !empty($p['image_path'])
)), 0, 2);

$pageTitle = 'BeautyDrops · Catalogo prodotti beauty';
$bodyClass = 'page-home';
$share = ['path' => ''];
require __DIR__ . '/includes/header.php';
?>

<section class="hero">
  <div class="hero-drops" aria-hidden="true">
    <span class="hero-drop" style="--size: 22px; --dur: 9s; --delay: -1s; top: 18%; left: 6%;"></span>
    <span class="hero-drop hero-desktop-only" style="--size: 14px; --dur: 7.5s; --delay: -3s; --drop-color: #e9b8cf; top: 66%; left: 3%;"></span>
    <span class="hero-drop" style="--size: 16px; --dur: 8.5s; --delay: -2s; top: 12%; left: 88%;"></span>
    <span class="hero-drop hero-desktop-only" style="--size: 24px; --dur: 10s; --delay: -5s; --drop-color: #e9b8cf; top: 70%; left: 94%;"></span>
    <span class="hero-drop-fall hero-lane-left" style="--size: 12px; --dur: 7s; --delay: 0.5s;"></span>
    <span class="hero-ripple hero-lane-left" style="--dur: 7s; --delay: 0.5s;"></span>
    <span class="hero-sparkle" style="--size: 14px; --dur: 3.4s; --delay: 0s; top: 10%; left: 30%;"></span>
    <span class="hero-sparkle" style="--size: 10px; --dur: 2.8s; --delay: 1.1s; top: 36%; left: 4%;"></span>
    <span class="hero-sparkle" style="--size: 16px; --dur: 3.8s; --delay: 0.6s; top: 8%; left: 66%;"></span>
    <span class="hero-sparkle hero-desktop-only" style="--size: 12px; --dur: 3s; --delay: 1.8s; top: 82%; left: 58%;"></span>
    <span class="hero-sparkle hero-desktop-only" style="--size: 12px; --dur: 3.6s; --delay: 2.4s; top: 86%; left: 45%;"></span>
  </div>
  <div class="container hero-inner">
    <div class="hero-brand">
      <span class="hero-logo-wrap logo-shine">
        <img
          src="<?= url('assets/images/beautydrops-logo.png') ?>"
          class="hero-logo"
          width="1942"
          height="809"
          alt="Beauty Drops"
          fetchpriority="high"
        >
        <?= christmas('scarf') ?>
      </span>
      <h1 class="visually-hidden">BeautyDrops · Catalogo beauty</h1>
      <p class="tagline">Beauty, tech e accessori selezionati per te, organizzati per brand.</p>
      <div class="hero-actions">
        <a href="<?= url('category.php?slug=cosmetici') ?>" class="btn btn-lilac btn-shine">Sfoglia il catalogo beauty</a>
        <a href="<?= url('trova.php') ?>" class="btn btn-outline">Trova il tuo prodotto</a>
        <?php if (!empty($offers)): ?>
          <a href="#offerte" class="btn btn-outline">Vedi le offerte</a>
        <?php endif; ?>
      </div>
    </div>
    <nav class="hero-categories" aria-label="Categorie del catalogo">
      <?php foreach (CATEGORIES as $slug => $label): ?>
        <a href="<?= url('category.php?slug=' . $slug) ?>" class="hero-category cat-<?= h($slug) ?>">
          <span class="hero-category-icon"><?= $categoryIcons[$slug] ?></span>
          <span class="hero-category-label"><?= h($label) ?></span>
          <span class="hero-category-cta">Scopri <svg class="cta-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
        </a>
      <?php endforeach; ?>
    </nav>
  </div>
  <div class="container hero-newsletter">
    <div class="newsletter-card" id="newsletter">
      <div class="envelope" aria-hidden="true" data-envelope>
        <div class="envelope-back"></div>
        <div class="envelope-flap">
          <svg class="envelope-flap-inside" viewBox="0 0 380 150" preserveAspectRatio="none"><path class="paper" d="M0 0h380L206 143q-16 13-32 0Z"/><path class="liner" d="M27 0h326L203 124q-13 10-26 0Z"/></svg>
          <svg class="envelope-flap-outside" viewBox="0 0 380 150" preserveAspectRatio="none"><path d="M0 0h380L206 143q-16 13-32 0Z"/></svg>
        </div>
        <div class="envelope-slot">
          <div class="envelope-letter">
            <div class="envelope-letter-head">
              <img src="<?= url('assets/images/beautydrops-logo.png') ?>" width="1942" height="809" alt="" loading="lazy">
            </div>
            <?php if (count($letterProducts) === 2): ?>
              <div class="envelope-letter-products">
                <?php foreach ($letterProducts as $letterProduct): ?>
                  <span class="envelope-letter-photo"><img src="<?= h(url($letterProduct['image_path'])) ?>" alt="" loading="lazy"></span>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
        </div>
        <svg class="envelope-front" viewBox="0 0 380 230" preserveAspectRatio="none">
          <path class="side" d="M0 0 172 128 0 230Z"/>
          <path class="side" d="M380 0 208 128 380 230Z"/>
          <path class="bottom" d="M0 230 170 112q20-15 40 0l170 118Z"/>
        </svg>
        <span class="envelope-seal"><svg viewBox="0 0 24 24"><path d="M12 3.2c3.4 4.4 5.6 7.4 5.6 10.6a5.6 5.6 0 0 1-11.2 0C6.4 10.6 8.6 7.6 12 3.2Z"/></svg></span>
      </div>
      <div class="newsletter-copy">
        <h2 class="newsletter-title">Offerte e&nbsp;novità via&nbsp;mail</h2>
        <p class="newsletter-lead">Ti scriviamo solo quando c'è qualcosa di&nbsp;nuovo.</p>
      </div>
      <?php $newsletterSource = 'home'; $newsletterDark = true; require __DIR__ . '/includes/newsletter-form.php'; ?>
    </div>
  </div>
</section>

<?php if (!empty($brandLinks)): ?>
<section class="brand-marquee" aria-label="I brand del catalogo">
  <div class="brand-marquee-track" style="--marquee-duration: <?= max(30, count($brandLinks) * 3) ?>s">
    <?php for ($copy = 0; $copy < 2; $copy++): ?>
      <ul class="brand-marquee-list"<?= $copy === 1 ? ' aria-hidden="true"' : '' ?>>
        <?php foreach ($brandLinks as $brand => $href): ?>
          <li><a href="<?= h($href) ?>"<?= $copy === 1 ? ' tabindex="-1"' : '' ?>><?= h($brand) ?></a></li>
        <?php endforeach; ?>
      </ul>
    <?php endfor; ?>
  </div>
</section>
<?php endif; ?>

<div class="home-top">

<?php if ($finderZones !== []): ?>
<section class="finder-home" aria-labelledby="finderHomeTitle">
  <div class="container" data-aos="fade-up">
    <h2 id="finderHomeTitle">Trova il tuo prodotto</h2>
    <p>Dove lo vuoi usare?</p>
    <ul>
      <?php foreach ($finderZones as $zone => $option): ?>
        <li>
          <a href="<?= h(finder_url([], ['zona' => $zone])) ?>">
            <span class="finder-photo"><?php if (isset($finderPhotos[$zone])): ?><img src="<?= h(url($finderPhotos[$zone])) ?>" alt="" loading="lazy"><?php endif; ?></span>
            <?= h($option['label']) ?>
          </a>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
</section>
<?php endif; ?>

<?php if (!empty(UNAVAILABLE_BRANDS)): ?>
<?php $unavailableBrandsLabel = implode(' e ', UNAVAILABLE_BRANDS); ?>
<section class="brand-notice-section">
  <div class="container">
    <div class="brand-notice" role="status">
      <span class="brand-notice-icon" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="9"/><path d="M12 7.5v5.5M12 16.5v.01" stroke-linecap="round"/></svg>
      </span>
      <div>
        <strong><?= h($unavailableBrandsLabel) ?> temporaneamente non disponibili</strong>
        <p>Al momento non riceviamo forniture dei trucchi <?= h($unavailableBrandsLabel) ?>: torneranno ordinabili a breve.</p>
      </div>
    </div>
  </div>
</section>
<?php endif; ?>

<?php if (!empty($offers)): ?>
<section class="offers-section" id="offerte">
  <div class="container">
    <div class="section-heading" data-aos="fade-up">
      <h2 class="section-title">Super Offerte</h2>
      <p class="section-lead">Più prodotti insieme, a un prezzo unico.</p>
    </div>
    <div class="offer-cards">
      <?php foreach ($offers as $i => $offer): ?>
        <div class="offer-card" data-aos="fade-up" data-aos-delay="<?= $i * 80 ?>">
          <?php if ($offer['savings']['discount_percent'] !== null && $offer['savings']['discount_percent'] > 0): ?>
            <span class="offer-ribbon">-<?= $offer['savings']['discount_percent'] ?>%</span>
          <?php endif; ?>
          <div class="offer-thumbs offer-thumbs-<?= min(count($offer['products']), 4) ?>">
            <?php foreach (array_slice($offer['products'], 0, 4) as $p): ?>
              <div class="offer-thumb">
                <?php if (!empty($p['image_path'])): ?>
                  <img src="<?= h(url($p['image_path'])) ?>" alt="" loading="lazy">
                <?php else: ?>
                  <div class="img-placeholder">BD</div>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
          <div class="offer-body">
            <h3><?= h($offer['name']) ?></h3>
            <p class="offer-products-list">
              <?= h(implode(' · ', array_map(fn($p) => $p['name'], $offer['products']))) ?>
            </p>
            <div class="offer-price-row">
              <?php if ($offer['savings']['sum'] !== null): ?>
                <span class="offer-price-original"><?= format_price($offer['savings']['sum']) ?></span>
              <?php endif; ?>
              <span class="offer-price-final"><?= format_price((float)$offer['offer_price']) ?></span>
            </div>
            <?php if (($timeLeft = offer_time_left($offer['ends_at'])) !== null): ?>
              <p class="offer-time-left">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                <?= h($timeLeft) ?>
              </p>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>

</div>

<?php if (!empty($newArrivals)): ?>
<section class="new-arrivals-section">
  <div class="container">
    <div class="section-heading" data-aos="fade-up">
      <h2 class="section-title">Nuovi arrivi</h2>
      <p class="section-lead">Gli ultimi prodotti entrati in catalogo.</p>
    </div>
    <div class="product-grid new-arrivals-grid">
      <?php foreach ($newArrivals as $i => $product): ?>
        <?php require __DIR__ . '/includes/product-card.php'; ?>
      <?php endforeach; ?>
    </div>
    <div class="section-cta" data-aos="fade-up">
      <a href="<?= url('category.php?slug=cosmetici') ?>" class="btn btn-outline">
        Esplora tutto il catalogo beauty
        <svg class="cta-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6" stroke-linecap="round" stroke-linejoin="round"/></svg>
      </a>
    </div>
  </div>
</section>
<?php endif; ?>

<section class="quantity-promo">
  <div class="container">
    <div class="quantity-promo-card" data-aos="fade-up">
      <div class="quantity-promo-text">
        <h2 class="section-title">Acquista di più, risparmia di più</h2>
        <p>Scegli più pezzi della stessa referenza — anche in colori o varianti diversi — e lo sconto si applica da solo nel carrello, senza bisogno di codici.</p>
      </div>
      <div class="quantity-promo-tiers">
        <div class="quantity-promo-tier">
          <span class="tier-qty">2 pezzi</span>
          <span class="tier-percent">-5%</span>
        </div>
        <div class="quantity-promo-tier">
          <span class="tier-qty">3-4 pezzi</span>
          <span class="tier-percent">-10%</span>
        </div>
        <div class="quantity-promo-tier">
          <span class="tier-qty">5+ pezzi</span>
          <span class="tier-percent">-15%</span>
        </div>
      </div>
    </div>
  </div>
</section>


<?php require __DIR__ . '/includes/footer.php'; ?>
