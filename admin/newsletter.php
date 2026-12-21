<?php
/**
 * Pannello newsletter: si scrive la mail, si scelgono prodotti e offerte
 * guardando l'anteprima, ci si manda una prova e la si invia agli iscritti. Non parte mai niente da solo.
 *
 * Protezioni sugli invii: request_token vale una volta sola (doppio clic e
 * ricarica non inviano due volte) e la firma dell'anteprima blocca l'invio
 * se nel frattempo offerte o prodotti sono cambiati.
 */
require_once __DIR__ . '/../includes/newsletter.php';
require_admin();

$pdo = get_db();

const NEWS_PAGE_SIZE = 25;
const NEWS_DEFAULT_DRAFT = [
    'subject' => 'Novità da BeautyDrops',
    'intro' => 'Una piccola selezione dal nostro catalogo.',
    'offer_ids' => [],
    'product_ids' => [],
];

/** Valore di testo di un modulo: mai un array, anche se qualcuno lo invia. */
function news_input(array $input, string $key): string
{
    return is_string($input[$key] ?? null) ? trim($input[$key]) : '';
}

/** Numeri spuntati nel modulo, senza doppioni e nell'ordine di scelta. */
function news_ids(array $input, string $key, int $max): array
{
    $ids = array_filter((array) ($input[$key] ?? []), fn($id) => is_string($id) && ctype_digit($id) && strlen($id) < 10);
    return array_slice(array_values(array_unique(array_map('intval', $ids))), 0, $max);
}

function news_date(?string $value): string
{
    return $value === null ? '' : (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('Europe/Rome'))->format('d/m/Y H:i');
}

function news_people(int $count): string
{
    return $count . ($count === 1 ? ' iscritto' : ' iscritti');
}

function news_signature(array $draft, array $data): string
{
    return hash('sha256', json_encode(
        [$draft, $data],
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    ));
}

/** @return string|null cosa correggere prima di mandare la mail */
function news_draft_error(array $draft): ?string
{
    return match (true) {
        $draft['subject'] === '' => 'Scrivi il titolo della mail.',
        $draft['offer_ids'] === [] && $draft['product_ids'] === [] => 'Scegli almeno un prodotto o un\'offerta da mettere nella mail.',
        default => null,
    };
}

/** Anteprima della bozza; la firma ricorda che cosa ha visto l'admin. */
function news_preview(PDO $pdo, array $draft): array
{
    $data = newsletter_campaign_data($pdo, $draft['offer_ids'], $draft['product_ids'], true);
    $_SESSION['newsletter_preview_signature'] = news_signature($draft, $data);
    return [
        'html' => newsletter_campaign_html($data, $draft['subject'], $draft['intro'], 'preview'),
        'empty' => $data['offers'] === [] && $data['products'] === [],
    ];
}

$draft = array_merge(NEWS_DEFAULT_DRAFT, array_intersect_key((array) ($_SESSION['newsletter_draft'] ?? []), NEWS_DEFAULT_DRAFT));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !request_is_same_origin()) {
        http_response_code(403);
        exit('Richiesta non valida. Ricarica la pagina e riprova.');
    }
    csrf_verify();
    $action = news_input($_POST, 'action');

    if (in_array($action, ['preview', 'test', 'send'], true)) {
        $draft = [
            // Il titolo è anche l'oggetto della mail: una riga sola.
            'subject' => mb_substr((string) preg_replace('/\s+/u', ' ', news_input($_POST, 'subject')), 0, NEWSLETTER_MAX_SUBJECT_CHARS),
            'intro' => mb_substr(news_input($_POST, 'intro'), 0, NEWSLETTER_MAX_INTRO_CHARS),
            'offer_ids' => news_ids($_POST, 'offer_ids', NEWSLETTER_MAX_OFFERS),
            'product_ids' => news_ids($_POST, 'product_ids', NEWSLETTER_MAX_PRODUCTS),
        ];
        $_SESSION['newsletter_draft'] = $draft;
    }

    if ($action === 'preview') {
        $preview = news_preview($pdo, $draft);
        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($preview, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            exit;
        }
        header('Location: ' . url('admin/newsletter.php'), true, 303);
        exit;
    }

    $error = null;
    $nonce = $_SESSION['newsletter_action_nonce'] ?? '';
    if (!in_array($action, ['test', 'send', 'remove', 'rebuild'], true)) {
        $error = 'Azione non riconosciuta: ricarica la pagina.';
    } elseif (!is_string($nonce) || $nonce === '' || !hash_equals($nonce, news_input($_POST, 'request_token'))) {
        $error = 'Questa richiesta è già stata eseguita. Controlla qui sotto prima di riprovare.';
    } elseif ($action === 'test' || $action === 'send') {
        $error = news_draft_error($draft);
    }
    if ($error === null && $action === 'send') {
        $data = newsletter_campaign_data($pdo, $draft['offer_ids'], $draft['product_ids'], true);
        if (news_input($_POST, 'confirm_send') !== '1') {
            $error = 'Conferma l\'invio agli iscritti.';
        } elseif (!hash_equals((string) ($_SESSION['newsletter_preview_signature'] ?? ''), news_signature($draft, $data))) {
            $error = 'Nel frattempo offerte o prodotti sono cambiati. L\'anteprima ora è aggiornata: ricontrollala e invia.';
        }
    }

    if ($error !== null) {
        $result = ['ok' => false, 'message' => $error];
    } else {
        // Il token si consuma prima di chiamare Brevo, e la sessione si
        // libera: le altre pagine del pannello non restano in attesa.
        unset($_SESSION['newsletter_action_nonce']);
        session_write_close();
        try {
            $result = match ($action) {
                'test' => newsletter_send_test($pdo, news_input($_POST, 'test_email'), $draft['subject'], $draft['intro'], $draft['offer_ids'], $draft['product_ids']),
                'send' => newsletter_send_campaign($pdo, $draft['subject'], $draft['intro'], $draft['offer_ids'], $draft['product_ids']),
                'rebuild' => newsletter_rebuild_list($pdo),
                'remove' => (function () use ($pdo): array {
                    $find = $pdo->prepare('SELECT id, email, status, brevo_synced FROM newsletter_subscribers WHERE id = :id');
                    $find->execute(['id' => (int) news_input($_POST, 'subscriber_id')]);
                    $subscriber = $find->fetch();
                    if ($subscriber) {
                        newsletter_delete_subscriber($pdo, $subscriber);
                    }
                    return ['ok' => true, 'message' => 'Indirizzo rimosso: non riceverà più le tue mail.'];
                })(),
            };
        } catch (Throwable $e) {
            error_log('Newsletter admin, ' . $action . ': ' . $e->getMessage());
            $result = ['ok' => false, 'message' => $e instanceof RuntimeException && !$e instanceof PDOException
                ? $e->getMessage()
                : 'Operazione interrotta. Prima di riprovare controlla "Mail inviate" qui sotto.'];
        }
        start_secure_session();
        if ($action === 'send' && $result['ok']) {
            unset($_SESSION['newsletter_draft']);
        }
    }
    $_SESSION['newsletter_flash'] = $result;
    header('Location: ' . url('admin/newsletter.php'), true, 303);
    exit;
}

// Elenco per Excel: punto e virgola e BOM, così si apre bene in italiano.
if (news_input($_GET, 'export') === '1') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="iscritti-newsletter-' . date('Y-m-d') . '.csv"');
    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, ['email', 'iscrizione'], ';', '"', '');
    foreach ($pdo->query('SELECT email, created_at FROM newsletter_subscribers ORDER BY created_at, id') as $row) {
        // Un indirizzo che inizia con = + - @ verrebbe letto come formula.
        $email = preg_match('/^[=+\-@]/', $row['email']) ? "'" . $row['email'] : $row['email'];
        fputcsv($output, [$email, news_date($row['created_at'])], ';', '"', '');
    }
    exit;
}

$flash = $_SESSION['newsletter_flash'] ?? null;
unset($_SESSION['newsletter_flash']);
$_SESSION['newsletter_action_nonce'] ??= bin2hex(random_bytes(24));
$requestToken = (string) $_SESSION['newsletter_action_nonce'];

newsletter_refresh_from_brevo($pdo);
$missing = newsletter_missing_config();
$configured = $missing === [];
$listProblem = newsletter_list_problem($pdo);
$total = (int) $pdo->query('SELECT COUNT(*) FROM newsletter_subscribers')->fetchColumn();

$offers = $pdo->query('SELECT id, name, offer_price FROM offers WHERE ' . OFFER_ON_SQL . ' ORDER BY created_at DESC')->fetchAll();
// Tutto il catalogo, con i nuovi arrivi in cima: si cerca e si spunta.
$catalog = $pdo->query(
    'SELECT id, brand, name, variants, price, image_path, is_new_arrival FROM products
     ORDER BY is_new_arrival DESC, brand ASC, name ASC'
)->fetchAll();
$preview = news_preview($pdo, $draft);
$adminQuery = $pdo->prepare('SELECT email FROM admins WHERE id = :id');
$adminQuery->execute(['id' => $_SESSION['admin_id']]);
$adminEmail = (string) $adminQuery->fetchColumn();

$sendBlocked = match (true) {
    !$configured => 'Prima collega Brevo, con i passi qui sopra.',
    $listProblem !== null => 'Prima ricrea la lista degli iscritti.',
    $total === 0 => 'Potrai inviare quando ci sarà almeno un iscritto.',
    default => null,
};

$search = mb_substr(news_input($_GET, 'q'), 0, NEWSLETTER_MAX_EMAIL_CHARS);
$filter = $search !== '' ? ' WHERE POSITION(:search IN LOWER(email)) > 0' : '';
$filterParams = $search !== '' ? ['search' => mb_strtolower($search)] : [];
$countQuery = $pdo->prepare('SELECT COUNT(*) FROM newsletter_subscribers' . $filter);
$countQuery->execute($filterParams);
$pageCount = max(1, (int) ceil((int) $countQuery->fetchColumn() / NEWS_PAGE_SIZE));
$page = min($pageCount, max(1, (int) news_input($_GET, 'page')));
$subscribersQuery = $pdo->prepare(
    'SELECT id, email, created_at FROM newsletter_subscribers' . $filter
    . ' ORDER BY created_at DESC, id DESC LIMIT ' . NEWS_PAGE_SIZE . ' OFFSET ' . (($page - 1) * NEWS_PAGE_SIZE)
);
$subscribersQuery->execute($filterParams);
$subscribers = $subscribersQuery->fetchAll();
$campaigns = $pdo->query(
    'SELECT subject, recipients, offers_count, products_count, sent, error, created_at
     FROM newsletter_campaigns ORDER BY created_at DESC, id DESC LIMIT 15'
)->fetchAll();
$pageUrl = fn(int $number): string => url('admin/newsletter.php?' . http_build_query(array_filter(['q' => $search, 'page' => $number]))) . '#iscritti';

$pageTitle = 'Newsletter · Admin';
$activeNav = 'newsletter';
require __DIR__ . '/../includes/admin-header.php';
?>

<div class="admin-toolbar">
  <div>
    <h1>Newsletter</h1>
    <p class="admin-toolbar-meta">
      <?= $total === 1 ? '1 persona riceve' : $total . ' persone ricevono' ?> le tue mail.
    </p>
  </div>
  <?php if ($total > 0): ?>
    <a href="<?= h(url('admin/newsletter.php?export=1')) ?>" class="btn btn-small">Scarica l'elenco</a>
  <?php endif; ?>
</div>

<?php if (is_array($flash)): ?>
  <div class="<?= $flash['ok'] ? 'form-success' : 'form-error' ?>" role="status"><?= h((string) $flash['message']) ?></div>
<?php endif; ?>

<?php if (!$configured): ?>
  <section class="news-panel news-setup" aria-labelledby="news-setup-title">
    <h2 id="news-setup-title">Collega Brevo per spedire le mail</h2>
    <p>Le iscrizioni si raccolgono già. Per spedire serve Brevo, un servizio con un piano gratuito.</p>
    <ol>
      <li>Crea un account su <a href="https://www.brevo.com/it/" target="_blank" rel="noopener">brevo.com</a>. Nella pagina dei mittenti aggiungi l'indirizzo da cui vuoi scrivere e confermalo.</li>
      <li>Sempre su Brevo, nella pagina "SMTP e API", crea una chiave API e copiala.</li>
      <li>Su Brevo apri "Security", poi "Authorized IPs", e spegni "Block unknown IP addresses": altrimenti rifiuta il sito.</li>
      <li>
        Su Railway apri il servizio del sito, poi "Variables", e aggiungi:
        <ul>
          <li><code>BREVO_API_KEY</code>, la chiave copiata: <?= in_array('BREVO_API_KEY', $missing, true) ? '<b>manca</b>' : '<i>fatto</i>' ?></li>
          <li><code>NEWSLETTER_SENDER_EMAIL</code>, l'indirizzo confermato su Brevo: <?= in_array('NEWSLETTER_SENDER_EMAIL', $missing, true) ? '<b>manca</b>' : '<i>fatto</i>' ?></li>
          <?php if (in_array('SITE_URL', $missing, true)): ?>
            <li><code>SITE_URL</code>, l'indirizzo del sito che inizia con https://: <b>manca</b></li>
          <?php endif; ?>
        </ul>
      </li>
    </ol>
  </section>
<?php endif; ?>

<?php if ($listProblem !== null): ?>
  <form method="post" class="news-panel news-notice">
    <?= csrf_field() ?>
    <input type="hidden" name="request_token" value="<?= h($requestToken) ?>">
    <p><?= h($listProblem) ?></p>
    <button class="btn btn-lilac" type="submit" name="action" value="rebuild">Ricrea la lista</button>
  </form>
<?php endif; ?>

<form method="post" class="news-compose" id="newsComposer">
  <?= csrf_field() ?>
  <input type="hidden" name="request_token" value="<?= h($requestToken) ?>">
  <div class="news-panel news-editor">
    <h2>Scrivi la mail</h2>
    <div class="form-row">
      <label for="news-subject">Titolo</label>
      <input id="news-subject" name="subject" type="text" maxlength="<?= NEWSLETTER_MAX_SUBJECT_CHARS ?>" value="<?= h($draft['subject']) ?>" required>
      <p class="field-hint">È anche l'oggetto che si legge nella posta in arrivo.</p>
    </div>
    <div class="form-row">
      <label for="news-intro">Messaggio</label>
      <textarea id="news-intro" name="intro" rows="3" maxlength="<?= NEWSLETTER_MAX_INTRO_CHARS ?>"><?= h($draft['intro']) ?></textarea>
    </div>

    <fieldset class="news-pick" id="newsPick" data-max="<?= NEWSLETTER_MAX_PRODUCTS ?>" data-picked="<?= h(json_encode($draft['product_ids'])) ?>">
      <legend>Prodotti nella mail <small id="newsCount"></small></legend>
      <ul class="news-picked" id="newsPicked"></ul>
      <div class="news-pick-search">
        <label class="visually-hidden" for="news-product-search">Cerca un prodotto da aggiungere</label>
        <input id="news-product-search" type="search" placeholder="Cerca per nome o brand" autocomplete="off">
        <button type="button" class="btn btn-small" id="newsClear" hidden>Togli tutti</button>
      </div>
      <div class="news-catalog" id="newsCatalog" tabindex="-1">
        <?php foreach ($catalog as $product): ?>
          <?php $productName = display_product_name((string) $product['name'], decode_variants($product['variants'] ?? null)); ?>
          <label class="news-product" data-search="<?= h(mb_strtolower($product['brand'] . ' ' . $product['name'])) ?>">
            <input type="checkbox" value="<?= (int) $product['id'] ?>">
            <?php if (!empty($product['image_path'])): ?>
              <img src="<?= h(url($product['image_path'])) ?>" alt="" width="44" height="44" loading="lazy">
            <?php else: ?>
              <span class="news-product-blank"></span>
            <?php endif; ?>
            <span class="news-product-name"><small><?= h($product['brand']) ?><?= $product['is_new_arrival'] ? ' <b>Nuovo</b>' : '' ?></small><?= h($productName) ?></span>
            <span class="news-product-price"><?= $product['price'] !== null ? h(format_price((float) $product['price'])) : '' ?></span>
          </label>
        <?php endforeach; ?>
        <p class="news-none" id="newsNone" hidden>Nessun prodotto con questo nome.</p>
      </div>
    </fieldset>

    <?php if ($offers !== []): ?>
      <fieldset class="news-choices">
        <legend>Offerte nella mail</legend>
        <?php foreach ($offers as $offer): ?>
          <label>
            <input type="checkbox" name="offer_ids[]" value="<?= (int) $offer['id'] ?>" <?= in_array((int) $offer['id'], $draft['offer_ids'], true) ? 'checked' : '' ?>>
            <span><?= h($offer['name']) ?> <small><?= h(format_price((float) $offer['offer_price'])) ?></small></span>
          </label>
        <?php endforeach; ?>
      </fieldset>
    <?php endif; ?>

    <p class="field-hint" id="newsEmpty" <?= $preview['empty'] ? '' : 'hidden' ?>>Scegli almeno un prodotto o un'offerta da mettere nella mail.</p>
    <button type="submit" name="action" value="preview" class="btn btn-small" id="newsRefresh">Aggiorna l'anteprima</button>

    <div class="news-test">
      <label for="news-test-email">Mandati una prova</label>
      <div>
        <input id="news-test-email" name="test_email" type="email" maxlength="<?= NEWSLETTER_MAX_EMAIL_CHARS ?>" value="<?= h($adminEmail) ?>">
        <button type="submit" name="action" value="test" class="btn btn-small" <?= $configured ? '' : 'disabled' ?>>Invia la prova</button>
      </div>
    </div>

    <button type="button" class="btn btn-lilac btn-block" id="newsSend" <?= $sendBlocked !== null ? 'disabled' : '' ?>><?= $total > 0 ? 'Invia a ' . news_people($total) : 'Invia agli iscritti' ?></button>
    <?php if ($sendBlocked !== null): ?>
      <p class="field-hint"><?= h($sendBlocked) ?></p>
    <?php endif; ?>

    <dialog class="news-dialog" id="newsDialog" aria-labelledby="news-dialog-title">
      <h2 id="news-dialog-title">Vuoi inviare la mail a <?= news_people($total) ?>?</h2>
      <p><span id="newsSummary"></span> Parte subito e non si può annullare.</p>
      <input type="hidden" name="confirm_send" value="1">
      <div>
        <button type="submit" name="action" value="send" class="btn btn-lilac">Invia adesso</button>
        <button type="button" class="btn btn-small" id="newsCancel" autofocus>Torna alla mail</button>
      </div>
    </dialog>
  </div>

  <div class="news-preview">
    <iframe id="newsPreview" title="Anteprima della mail" srcdoc="<?= h($preview['html']) ?>" sandbox="" referrerpolicy="no-referrer"></iframe>
  </div>
</form>

<section class="news-section" id="iscritti" aria-labelledby="news-subscribers-title">
  <div class="news-section-head">
    <h2 id="news-subscribers-title">Iscritti</h2>
    <?php if ($total > NEWS_PAGE_SIZE || $search !== ''): ?>
      <form method="get" action="<?= h(url('admin/newsletter.php')) ?>#iscritti" role="search">
        <label class="visually-hidden" for="news-search">Cerca un indirizzo</label>
        <input id="news-search" type="search" name="q" value="<?= h($search) ?>" maxlength="<?= NEWSLETTER_MAX_EMAIL_CHARS ?>" placeholder="Cerca un indirizzo">
        <button type="submit" class="btn btn-small">Cerca</button>
      </form>
    <?php endif; ?>
  </div>
  <?php if ($subscribers === []): ?>
    <p class="empty-state"><?= $search !== '' ? 'Nessun indirizzo contiene "' . h($search) . '".' : 'Nessuno si è ancora iscritto. Il modulo è in home, sotto le categorie, e nel footer di ogni pagina.' ?></p>
  <?php else: ?>
    <div class="admin-table-wrap">
      <table class="admin-table">
        <thead><tr><th>Email</th><th>Iscrizione</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($subscribers as $subscriber): ?>
            <tr>
              <td class="news-email"><?= h($subscriber['email']) ?></td>
              <td><?= h(news_date($subscriber['created_at'])) ?></td>
              <td class="col-actions">
                <form method="post" class="inline-form" onsubmit="return confirm('Togliere questo indirizzo dalla newsletter?');">
                  <?= csrf_field() ?>
                  <input type="hidden" name="request_token" value="<?= h($requestToken) ?>">
                  <input type="hidden" name="subscriber_id" value="<?= (int) $subscriber['id'] ?>">
                  <button type="submit" name="action" value="remove" class="btn btn-small btn-danger">Rimuovi</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($pageCount > 1): ?>
      <nav class="news-pages" aria-label="Pagine degli iscritti">
        <?php if ($page > 1): ?><a class="btn btn-small" href="<?= h($pageUrl($page - 1)) ?>">Precedente</a><?php endif; ?>
        <span>Pagina <?= $page ?> di <?= $pageCount ?></span>
        <?php if ($page < $pageCount): ?><a class="btn btn-small" href="<?= h($pageUrl($page + 1)) ?>">Successiva</a><?php endif; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
</section>

<?php if ($campaigns !== []): ?>
<section class="news-section" aria-labelledby="news-history-title">
  <h2 id="news-history-title">Mail inviate</h2>
  <div class="admin-table-wrap">
    <table class="admin-table">
      <thead><tr><th>Data</th><th>Titolo</th><th>Contenuto</th><th>Esito</th></tr></thead>
      <tbody>
        <?php foreach ($campaigns as $campaign): ?>
          <tr>
            <td><?= h(news_date($campaign['created_at'])) ?></td>
            <td><?= h($campaign['subject']) ?></td>
            <td>Prodotti: <?= (int) $campaign['products_count'] ?>, offerte: <?= (int) $campaign['offers_count'] ?></td>
            <td>
              <?php if ($campaign['sent']): ?>
                <span class="news-ok">Inviata a <?= news_people((int) $campaign['recipients']) ?></span>
              <?php else: ?>
                <span class="news-failed">Non inviata</span>
                <?php if ($campaign['error']): ?><small><?= h($campaign['error']) ?></small><?php endif; ?>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>

<script src="<?= h(url('assets/js/newsletter-admin.js')) ?>"></script>
<?php require __DIR__ . '/../includes/admin-footer.php'; ?>
