<?php
/**
 * Iscrizione alla newsletter su una pagina sola. Fa anche da risposta al
 * modulo quando il browser non esegue JavaScript (newsletter-subscribe.php).
 * Per disiscriversi si usa il link in fondo a ogni mail, gestito da Brevo.
 */
require_once __DIR__ . '/includes/newsletter.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

$result = $_SESSION['newsletter_result'] ?? null;
unset($_SESSION['newsletter_result']);
$state = is_array($result) ? (string) ($result['state'] ?? '') : '';

[$title, $text] = match ($state) {
    'received' => [(string) $result['title'], (string) $result['message']],
    'problem' => ['L\'iscrizione non è partita', (string) $result['message']],
    default => ['Offerte e novità via mail', 'Ti scriviamo solo quando c\'è qualcosa di nuovo.'],
};

$pageTitle = $title . ' · BeautyDrops';
$hideFooterNewsletter = true;
require __DIR__ . '/includes/header.php';
?>
<section class="container">
  <div class="mail-page" id="newsletter">
    <span class="mail-seal<?= $state === 'received' ? ' is-new' : '' ?>" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3.2c3.4 4.4 5.6 7.4 5.6 10.6a5.6 5.6 0 0 1-11.2 0C6.4 10.6 8.6 7.6 12 3.2Z"/></svg></span>
    <h1><?= h($title) ?></h1>
    <p class="mail-page-text"<?= $state === 'problem' ? ' role="alert"' : '' ?>><?= h($text) ?></p>
    <?php if ($state === 'received'): ?>
      <div class="mail-page-actions">
        <a class="btn btn-lilac" href="<?= h(url('category.php?slug=cosmetici')) ?>">Sfoglia il catalogo</a>
      </div>
    <?php else: ?>
      <?php $newsletterSource = 'home'; require __DIR__ . '/includes/newsletter-form.php'; ?>
    <?php endif; ?>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
