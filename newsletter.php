<?php
/**
 * Pagina dei link nelle mail: conferma e disiscrizione. Fa anche da risposta
 * al modulo quando il browser non esegue JavaScript.
 *
 * Aprire il link non cambia nulla: i controlli automatici delle caselle di
 * posta aprono tutti i link delle mail. La modifica parte solo dal modulo in
 * pagina, che per la conferma si invia da sé (assets/js/newsletter.js).
 *
 * Il token sta nell'indirizzo: la regola "Referrer-Policy: same-origin" di
 * security.php evita che esca dal sito. Non usare "no-referrer": i browser
 * manderebbero "Origin: null" e request_is_same_origin() rifiuterebbe il modulo.
 */
require_once __DIR__ . '/includes/newsletter.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('Metodo non consentito.');
}

$state = 'signup';
$message = '';
$receivedTitle = '';
$token = '';
$failed = false; // l'azione non è riuscita: si ripropone il pulsante

if ($method === 'POST') {
    $action = $_POST['action'] ?? '';
    $token = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
    $csrf = $_POST['csrf_token'] ?? null;
    if (!in_array($action, ['confirm', 'unsubscribe'], true)) {
        http_response_code(400);
        $state = 'invalid';
    } elseif (!request_is_same_origin() || !is_string($csrf) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrf)) {
        http_response_code(403);
        $state = $action;
        $failed = true;
    } else {
        try {
            if ($action === 'confirm') {
                $done = newsletter_confirm(get_db(), $token) !== null ? 'confirmed' : 'invalid';
            } else {
                // Link già usato: l'indirizzo non è più in elenco, quindi il
                // risultato per chi legge è lo stesso.
                newsletter_unsubscribe(get_db(), $token);
                $done = 'unsubscribed';
            }
            $_SESSION['newsletter_result'] = ['state' => $done];
            header('Location: ' . url('newsletter.php'), true, 303);
            exit;
        } catch (Throwable $e) {
            error_log('Newsletter, ' . $action . ' non riuscita: ' . $e->getMessage());
            http_response_code(503);
            $state = $action;
            $failed = true;
        }
    }
} elseif (isset($_GET['confirm']) || isset($_GET['unsubscribe'])) {
    $state = isset($_GET['confirm']) ? 'confirm' : 'unsubscribe';
    $token = is_string($_GET[$state]) ? $_GET[$state] : '';
    try {
        if (newsletter_find_by_token(get_db(), $token) === null) {
            $state = $state === 'confirm' ? 'invalid' : 'unsubscribed';
        }
    } catch (Throwable $e) {
        http_response_code(503);
        $failed = true;
    }
} elseif (isset($_SESSION['newsletter_result']['state'])) {
    $state = (string) $_SESSION['newsletter_result']['state'];
    $message = (string) ($_SESSION['newsletter_result']['message'] ?? '');
    $receivedTitle = (string) ($_SESSION['newsletter_result']['title'] ?? '');
    unset($_SESSION['newsletter_result']);
}

[$title, $text] = match ($state) {
    'confirm' => $failed
        ? ['Riprova tra un momento', 'Non siamo riusciti a confermare l\'iscrizione. Il tuo link resta valido.']
        : ['Conferma l\'iscrizione', 'Premi il pulsante per ricevere le nostre mail su offerte e nuovi arrivi.'],
    'confirmed' => ['Iscrizione confermata', 'Ti scriveremo quando parte un\'offerta o arriva qualcosa di nuovo.'],
    'unsubscribe' => $failed
        ? ['Riprova tra un momento', 'Non siamo riusciti a completare la disiscrizione. Il tuo link resta valido.']
        : ['Vuoi disiscriverti?', 'Non riceverai più le nostre mail su offerte e nuovi arrivi.'],
    'unsubscribed' => ['Non riceverai più le nostre mail', 'Il tuo indirizzo non è più nel nostro elenco. Puoi tornare quando vuoi.'],
    'received' => [$receivedTitle, $message],
    'invalid' => ['Questo link non vale più', 'Scrivi di nuovo la tua email e ti mandiamo un link nuovo.'],
    'problem' => ['L\'iscrizione non è partita', $message],
    default => ['Offerte e nuovi arrivi, nella tua mail', 'Ti scriviamo solo quando parte un\'offerta o arriva qualcosa di nuovo.'],
};

$showSignup = in_array($state, ['signup', 'invalid', 'problem'], true);
$showAction = in_array($state, ['confirm', 'unsubscribe'], true);
$hasOffers = $state === 'confirmed'
    && (bool) get_db()->query('SELECT EXISTS (SELECT 1 FROM offers WHERE active = TRUE)')->fetchColumn();

$pageTitle = $title . ' · BeautyDrops';
$hideFooterNewsletter = true;
require __DIR__ . '/includes/header.php';
?>
<section class="container">
  <div class="mail-page" id="newsletter">
    <span class="mail-seal<?= $state === 'confirmed' ? ' is-new' : '' ?>" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3.2c3.4 4.4 5.6 7.4 5.6 10.6a5.6 5.6 0 0 1-11.2 0C6.4 10.6 8.6 7.6 12 3.2Z"/></svg></span>
    <h1><?= h($title) ?></h1>
    <p class="mail-page-text"<?= $failed || $state === 'problem' ? ' role="alert"' : '' ?>><?= h($text) ?></p>

    <?php if ($showSignup): ?>
      <?php $newsletterSource = 'home'; require __DIR__ . '/includes/newsletter-form.php'; ?>
    <?php elseif ($showAction): ?>
      <form method="post" action="<?= h(url('newsletter.php')) ?>"<?= $state === 'confirm' && !$failed ? ' data-newsletter-autosubmit' : '' ?>>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= h($state) ?>">
        <input type="hidden" name="token" value="<?= h($token) ?>">
        <button class="btn btn-lilac" type="submit"><?= $failed ? 'Riprova' : ($state === 'confirm' ? 'Conferma l\'iscrizione' : 'Disiscrivimi') ?></button>
      </form>
      <?php if ($state === 'unsubscribe'): ?>
        <a class="mail-page-link" href="<?= h(url('index.php')) ?>">No, continuate a scrivermi</a>
      <?php endif; ?>
    <?php else: ?>
      <div class="mail-page-actions">
        <?php if ($hasOffers): ?>
          <a class="btn btn-lilac" href="<?= h(url('index.php#offerte')) ?>">Vedi le offerte</a>
        <?php endif; ?>
        <a class="btn <?= $hasOffers ? 'btn-outline' : 'btn-lilac' ?>" href="<?= h(url('category.php?slug=cosmetici')) ?>">Sfoglia il catalogo</a>
      </div>
    <?php endif; ?>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
