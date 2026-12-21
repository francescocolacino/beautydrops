<?php
/**
 * Pannello newsletter: si scrive la mail guardando l'anteprima, ci si manda
 * una prova e la si invia agli iscritti. Non parte mai niente da solo.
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
    'subject' => 'Novità e offerte da BeautyDrops',
    'intro' => 'Ecco le offerte attive e gli ultimi arrivi in catalogo.',
    'with_offers' => true,
    'with_products' => true,
];

/** Valore di testo di un modulo: mai un array, anche se qualcuno lo invia. */
function news_input(array $input, string $key): string
{
    return is_string($input[$key] ?? null) ? trim($input[$key]) : '';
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
        [$draft['subject'], $draft['intro'], $draft['with_offers'], $draft['with_products'], $data],
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    ));
}

/** @return string|null cosa correggere prima di mandare la mail */
function news_draft_error(array $draft): ?string
{
    return match (true) {
        $draft['subject'] === '' => 'Scrivi il titolo della mail.',
        !$draft['with_offers'] && !$draft['with_products'] => 'Scegli almeno una cosa da mostrare: le offerte o i nuovi arrivi.',
        default => null,
    };
}

/** Anteprima della bozza; la firma ricorda che cosa ha visto l'admin. */
function news_preview(PDO $pdo, array $draft): array
{
    $data = newsletter_campaign_data($pdo, $draft['with_offers'], $draft['with_products'], true);
    $_SESSION['newsletter_preview_signature'] = news_signature($draft, $data);
    return [
        'html' => newsletter_campaign_html($data, $draft['subject'], $draft['intro'], 'preview'),
        'empty' => $data['offers'] === [] && $data['products'] === [],
    ];
}

$draft = array_merge(NEWS_DEFAULT_DRAFT, (array) ($_SESSION['newsletter_draft'] ?? []));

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
            'with_offers' => news_input($_POST, 'with_offers') === '1',
            'with_products' => news_input($_POST, 'with_products') === '1',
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
    if (!in_array($action, ['test', 'send', 'pending', 'remove', 'rebuild'], true)) {
        $error = 'Azione non riconosciuta: ricarica la pagina.';
    } elseif (!is_string($nonce) || $nonce === '' || !hash_equals($nonce, news_input($_POST, 'request_token'))) {
        $error = 'Questa richiesta è già stata eseguita. Controlla qui sotto prima di riprovare.';
    } elseif ($action === 'test' || $action === 'send') {
        $error = news_draft_error($draft);
    }
    if ($error === null && $action === 'send') {
        $data = newsletter_campaign_data($pdo, $draft['with_offers'], $draft['with_products'], true);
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
                'test' => newsletter_send_test($pdo, news_input($_POST, 'test_email'), $draft['subject'], $draft['intro'], $draft['with_offers'], $draft['with_products']),
                'send' => newsletter_send_campaign($pdo, $draft['subject'], $draft['intro'], $draft['with_offers'], $draft['with_products']),
                'pending' => (function () use ($pdo): array {
                    $sent = newsletter_send_pending_confirmations($pdo);
                    return $sent['failed'] === 0
                        ? ['ok' => true, 'message' => 'Mail di conferma inviate: ' . $sent['sent'] . '.']
                        : ['ok' => false, 'message' => 'Mail di conferma inviate: ' . $sent['sent'] . ', non partite: ' . $sent['failed'] . '. Riprova tra poco.'];
                })(),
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
    fputcsv($output, ['email', 'stato', 'iscrizione', 'conferma'], ';', '"', '');
    foreach ($pdo->query('SELECT email, status, created_at, confirmed_at FROM newsletter_subscribers ORDER BY created_at, id') as $row) {
        // Un indirizzo che inizia con = + - @ verrebbe letto come formula.
        $email = preg_match('/^[=+\-@]/', $row['email']) ? "'" . $row['email'] : $row['email'];
        fputcsv($output, [$email, $row['status'] === 'confirmed' ? 'confermato' : 'in attesa', news_date($row['created_at']), news_date($row['confirmed_at'])], ';', '"', '');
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
$counts = $pdo->query(
    "SELECT COUNT(*) FILTER (WHERE status = 'confirmed') AS confirmed,
            COUNT(*) FILTER (WHERE status = 'pending') AS pending,
            COUNT(*) FILTER (WHERE status = 'pending' AND confirmation_sent_at IS NULL) AS queued
     FROM newsletter_subscribers"
)->fetch();
$confirmed = (int) $counts['confirmed'];
$pending = (int) $counts['pending'];
$queued = (int) $counts['queued'];

$available = newsletter_campaign_data($pdo, true, true, true);
$preview = news_preview($pdo, $draft);
$adminQuery = $pdo->prepare('SELECT email FROM admins WHERE id = :id');
$adminQuery->execute(['id' => $_SESSION['admin_id']]);
$adminEmail = (string) $adminQuery->fetchColumn();

$sendBlocked = match (true) {
    !$configured => 'Prima collega Brevo, con i passi qui sopra.',
    $listProblem !== null => 'Prima ricrea la lista degli iscritti.',
    $confirmed === 0 => 'Potrai inviare quando ci sarà almeno un iscritto confermato.',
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
    'SELECT id, email, status, created_at FROM newsletter_subscribers' . $filter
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
      <?= $confirmed === 1 ? '1 persona riceve' : $confirmed . ' persone ricevono' ?> le tue mail<?= $pending > 0 ? ', ' . $pending . ($pending === 1 ? ' deve' : ' devono') . ' ancora confermare' : '' ?>.
    </p>
  </div>
  <?php if ($confirmed + $pending > 0): ?>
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

<?php if ($listProblem !== null || ($configured && $queued > 0)): ?>
  <form method="post" class="news-panel news-notice">
    <?= csrf_field() ?>
    <input type="hidden" name="request_token" value="<?= h($requestToken) ?>">
    <?php if ($listProblem !== null): ?>
      <p><?= h($listProblem) ?></p>
      <button class="btn btn-lilac" type="submit" name="action" value="rebuild">Ricrea la lista</button>
    <?php else: ?>
      <p><?= $queued === 1 ? 'Una persona si è iscritta ma non ha' : $queued . ' persone si sono iscritte ma non hanno' ?> ancora ricevuto la mail di conferma.</p>
      <button class="btn btn-lilac" type="submit" name="action" value="pending">Invia le conferme</button>
    <?php endif; ?>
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
      <textarea id="news-intro" name="intro" rows="4" maxlength="<?= NEWSLETTER_MAX_INTRO_CHARS ?>"><?= h($draft['intro']) ?></textarea>
    </div>
    <fieldset class="news-choices">
      <legend>Cosa mostrare</legend>
      <label>
        <input type="checkbox" name="with_offers" value="1" <?= $draft['with_offers'] ? 'checked' : '' ?>>
        <span>Offerte attive <small><?= count($available['offers']) ?: 'nessuna al momento' ?></small></span>
      </label>
      <label>
        <input type="checkbox" name="with_products" value="1" <?= $draft['with_products'] ? 'checked' : '' ?>>
        <span>Nuovi arrivi <small><?= count($available['products']) ?: 'nessuno al momento' ?></small></span>
      </label>
    </fieldset>
    <p class="form-error" id="newsEmpty" <?= $preview['empty'] ? '' : 'hidden' ?>>La mail è senza prodotti: attiva un'offerta o segna qualche prodotto come nuovo arrivo.</p>
    <button type="submit" name="action" value="preview" class="btn btn-small" id="newsRefresh">Aggiorna l'anteprima</button>

    <div class="news-test">
      <label for="news-test-email">Mandati una prova</label>
      <div>
        <input id="news-test-email" name="test_email" type="email" maxlength="<?= NEWSLETTER_MAX_EMAIL_CHARS ?>" value="<?= h($adminEmail) ?>">
        <button type="submit" name="action" value="test" class="btn btn-small" <?= $configured ? '' : 'disabled' ?>>Invia la prova</button>
      </div>
    </div>

    <button type="button" class="btn btn-lilac btn-block" id="newsSend" <?= $sendBlocked !== null ? 'disabled' : '' ?>><?= $confirmed > 0 ? 'Invia a ' . news_people($confirmed) : 'Invia agli iscritti' ?></button>
    <?php if ($sendBlocked !== null): ?>
      <p class="field-hint"><?= h($sendBlocked) ?></p>
    <?php endif; ?>

    <dialog class="news-dialog" id="newsDialog" aria-labelledby="news-dialog-title">
      <h2 id="news-dialog-title">Vuoi inviare la mail a <?= news_people($confirmed) ?>?</h2>
      <p>Parte subito e non si può annullare.</p>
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
    <?php if ($confirmed + $pending > NEWS_PAGE_SIZE || $search !== ''): ?>
      <form method="get" action="<?= h(url('admin/newsletter.php')) ?>#iscritti" role="search">
        <label class="visually-hidden" for="news-search">Cerca un indirizzo</label>
        <input id="news-search" type="search" name="q" value="<?= h($search) ?>" maxlength="<?= NEWSLETTER_MAX_EMAIL_CHARS ?>" placeholder="Cerca un indirizzo">
        <button type="submit" class="btn btn-small">Cerca</button>
      </form>
    <?php endif; ?>
  </div>
  <?php if ($subscribers === []): ?>
    <p class="empty-state"><?= $search !== '' ? 'Nessun indirizzo contiene "' . h($search) . '".' : 'Nessuno si è ancora iscritto. Il modulo è in fondo alla home e nel footer delle altre pagine.' ?></p>
  <?php else: ?>
    <div class="admin-table-wrap">
      <table class="admin-table">
        <thead><tr><th>Email</th><th>Stato</th><th>Iscrizione</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($subscribers as $subscriber): ?>
            <tr>
              <td class="news-email"><?= h($subscriber['email']) ?></td>
              <td><?= $subscriber['status'] === 'confirmed' ? '<span class="news-ok">Confermato</span>' : 'Deve confermare' ?></td>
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
            <td>Offerte: <?= (int) $campaign['offers_count'] ?>, nuovi arrivi: <?= (int) $campaign['products_count'] ?></td>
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
