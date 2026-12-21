<?php
/**
 * "Trova il tuo prodotto": una domanda per volta, poi i prodotti adatti. Ogni
 * risposta è un link a questa stessa pagina con un parametro in più (zona,
 * cosa, effetto, budget): funziona senza JavaScript, il tasto indietro torna
 * alla domanda prima e il risultato si può condividere. Le regole stanno in
 * includes/finder.php.
 */
require_once __DIR__ . '/includes/finder.php';

$pdo = get_db();
$activeOfferProductIds = get_active_offer_product_ids($pdo);
$run = finder_run(finder_catalog($pdo), $_GET);
$answers = $run['answers'];
$question = $run['question'];
$zone = $answers['zona']['value'] ?? '';
$isSkincare = in_array($answers['cosa']['value'] ?? '', ['cura', 'pulizia'], true);

$steps = ['zona', 'cosa', 'effetto', 'budget'];
$questionTitles = [
    'zona' => 'Dove lo vuoi usare?',
    'cosa' => 'Che cosa ti serve?',
    'effetto' => $isSkincare ? 'Di cosa ha bisogno la tua pelle?' : 'Che effetto vuoi?',
    'budget' => 'Quanto vuoi spendere?',
];
$anyLabels = [
    'cosa' => 'Non lo so ancora',
    'effetto' => 'Non ho preferenze',
    'budget' => 'Non importa',
];

if ($question !== null) {
    $options = $run['options'];
    $photos = in_array($question, ['zona', 'cosa'], true)
        ? finder_photos($run['pool'], $question, $zone, $options, $activeOfferProductIds)
        : [];
} else {
    $results = finder_rank($run['pool'], $activeOfferProductIds);
    $total = count($results);
    $showAll = ($_GET['tutti'] ?? '') === '1';
    $shown = $showAll ? $results : array_slice($results, 0, FINDER_MAX_RESULTS);
    $near = $total <= FINDER_ENOUGH ? finder_near($run, $activeOfferProductIds, FINDER_MAX_RESULTS - $total) : [];
}

$pageTitle = 'Trova il tuo prodotto · ' . SITE_NAME;
$bodyClass = 'page-finder';
$share = [
    'description' => 'Rispondi a poche domande su zona, effetto e budget: ti mostriamo i prodotti beauty adatti a te.',
    'path' => 'trova.php',
];
require __DIR__ . '/includes/header.php';
?>

<section class="category-hero cat-cosmetici finder-hero">
  <div class="container">
    <h1>Trova il tuo prodotto</h1>
    <?php if ($answers === []): ?>
      <p class="finder-intro">Poche domande, e ti mostriamo i prodotti adatti a te.</p>
    <?php else: ?>
      <nav class="finder-answers" aria-label="Le tue risposte">
        <?php $before = []; ?>
        <?php foreach ($answers as $step => $answer): ?>
          <?php $answerLabel = $answer['label'] ?? $anyLabels[$step]; ?>
          <a href="<?= h(finder_url($before)) ?>" aria-label="<?= h($answerLabel) ?>, cambia risposta"><?= h($answerLabel) ?></a>
          <?php $before[$step] = $answer; ?>
        <?php endforeach; ?>
        <a class="finder-restart" href="<?= h(finder_url([])) ?>">Ricomincia</a>
      </nav>
    <?php endif; ?>
  </div>
</section>

<?php if ($question !== null): ?>
  <?php $position = array_search($question, $steps, true) + 1; ?>
  <section class="container finder-question">
    <div class="finder-steps" role="img" aria-label="Domanda <?= $position ?> di <?= count($steps) ?>">
      <?php foreach ($steps as $index => $step): ?>
        <span<?= $index < $position ? ' class="is-done"' : '' ?>></span>
      <?php endforeach; ?>
    </div>
    <h2><?= h($questionTitles[$question]) ?></h2>
    <ul class="finder-options">
      <?php foreach ($options as $value => $option): ?>
        <li>
          <a href="<?= h(finder_url($answers, [$question => $value])) ?>">
            <?php if (isset($photos[$value])): ?>
              <span class="finder-photo"><img src="<?= h(url($photos[$value])) ?>" alt=""></span>
            <?php elseif ($question === 'effetto'): ?>
              <span class="finder-swatch swatch-<?= h($value) ?>"></span>
            <?php endif; ?>
            <span class="finder-label"><?= h($option['label']) ?></span>
            <span class="finder-count"><?= $option['count'] ?><span class="visually-hidden"> <?= $option['count'] === 1 ? 'prodotto' : 'prodotti' ?></span></span>
          </a>
        </li>
      <?php endforeach; ?>
      <?php if ($question !== 'zona'): ?>
        <li>
          <a class="finder-any" href="<?= h(finder_url($answers, [$question => FINDER_ANY])) ?>">
            <span class="finder-label"><?= h($anyLabels[$question]) ?></span>
          </a>
        </li>
      <?php endif; ?>
    </ul>
  </section>
<?php else: ?>
  <section class="container finder-results">
    <div class="section-heading">
      <h2 class="section-title"><?= $total === 1 ? 'Un prodotto per te' : $total . ' prodotti per te' ?></h2>
      <?php if (count($shown) < $total): ?>
        <p class="section-lead">Ecco i primi <?= count($shown) ?>.</p>
      <?php endif; ?>
    </div>
    <div class="product-grid">
      <?php foreach ($shown as $i => $product): ?>
        <?php require __DIR__ . '/includes/product-card.php'; ?>
      <?php endforeach; ?>
    </div>
    <?php if (count($shown) < $total): ?>
      <div class="section-cta">
        <a href="<?= h(finder_url($answers, ['tutti' => '1'])) ?>" class="btn btn-outline">Vedi tutti i <?= $total ?> prodotti</a>
      </div>
    <?php endif; ?>

    <?php if ($near !== []): ?>
      <div class="finder-near">
        <h2 class="section-title-small">Ci vanno vicino</h2>
        <p>Stesso genere, con un altro prezzo o un altro effetto.</p>
        <div class="product-grid">
          <?php foreach ($near as $i => $product): ?>
            <?php require __DIR__ . '/includes/product-card.php'; ?>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>

    <p class="finder-end">
      <a href="<?= h(finder_url([])) ?>">Ricomincia</a> oppure <a href="<?= url('category.php?slug=cosmetici') ?>">sfoglia tutto il catalogo beauty</a>.
    </p>
  </section>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
