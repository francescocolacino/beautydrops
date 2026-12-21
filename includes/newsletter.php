<?php
/**
 * Newsletter BeautyDrops: iscrizione con doppia conferma, disiscrizione e
 * invio degli aggiornamenti (offerte attive e nuovi arrivi) tramite Brevo.
 *
 * - La mail di conferma è una mail transazionale: parte perché la persona
 *   l'ha appena chiesta (POST /v3/smtp/email).
 * - Gli aggiornamenti sono campagne Brevo, il canale per le mail
 *   promozionali, inviate alla lista NEWSLETTER_LIST_NAME: Brevo aggiunge il
 *   link per disiscriversi e applica il limite di invii del piano.
 * - Chi si disiscrive dal link di Brevo viene tolto anche dal sito al
 *   controllo successivo (newsletter_pull_unsubscribes()).
 *
 * Configurazione, solo con variabili d'ambiente (su Railway, mai nel codice):
 *   BREVO_API_KEY            chiave API di Brevo
 *   NEWSLETTER_SENDER_EMAIL  mittente verificato su Brevo
 *   NEWSLETTER_SENDER_NAME   facoltativa, predefinito "BeautyDrops"
 *   BREVO_LIST_ID            facoltativa: lista Brevo da usare; senza, il sito
 *                            la crea al primo invio e ne ricorda l'id
 *   SITE_URL                 facoltativa: indirizzo pubblico per i link nelle
 *                            mail; su Railway basta RAILWAY_PUBLIC_DOMAIN,
 *                            che Railway imposta da sé
 *   BREVO_API_BASE           solo per i test: indirizzo di un finto Brevo
 * Senza chiave le iscrizioni si raccolgono comunque e restano in attesa: la
 * mail di conferma si manda dal pannello quando Brevo è collegato.
 *
 * Nelle mail finiscono solo dati pubblici del catalogo: mai i prezzi
 * d'acquisto.
 */

require_once __DIR__ . '/functions.php';

const NEWSLETTER_MAX_EMAIL_CHARS = 254;
const NEWSLETTER_LIST_NAME = 'Iscritti sito BeautyDrops';
/** Le iscrizioni mai confermate si cancellano dopo questi giorni. */
const NEWSLETTER_PENDING_DAYS = 30;
/** Alla stessa mail non si rimanda la conferma prima di questi secondi. */
const NEWSLETTER_RESEND_SECONDS = 300;
/** Controllo delle disiscrizioni quando si apre il pannello: al massimo ogni 10 minuti. */
const NEWSLETTER_REFRESH_SECONDS = 600;
/**
 * Chi ha confermato da meno di questi minuti non si cancella se manca nella
 * lista di Brevo: un contatto appena aggiunto può non comparire subito.
 */
const NEWSLETTER_MISSING_GRACE_MINUTES = 15;
/** Pausa fra due contatti, in microsecondi: Brevo ne accetta al massimo 10 al secondo. */
const NEWSLETTER_CONTACT_PAUSE = 120000;
const NEWSLETTER_LIST_PROBLEM = 'La lista degli iscritti su Brevo è stata cancellata o svuotata. Gli iscritti sono al sicuro sul sito: premi "Ricrea la lista" prima di inviare.';
const NEWSLETTER_LIST_CHANGED = 'Il numero della lista Brevo (BREVO_LIST_ID) è cambiato: premi "Ricrea la lista" per portare gli iscritti in quella nuova, oppure rimetti il numero di prima.';
const NEWSLETTER_MAX_OFFERS = 6;
const NEWSLETTER_MAX_PRODUCTS = 8;
const NEWSLETTER_MAX_SUBJECT_CHARS = 150;
const NEWSLETTER_MAX_INTRO_CHARS = 1000;

// ---------------------------------------------------------------------------
// Configurazione
// ---------------------------------------------------------------------------

function newsletter_env(string $name): string
{
    $value = getenv($name);
    return is_string($value) ? trim($value) : '';
}

function newsletter_sender_email(): string
{
    $email = newsletter_env('NEWSLETTER_SENDER_EMAIL');
    return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
}

function newsletter_sender_name(): string
{
    $name = newsletter_env('NEWSLETTER_SENDER_NAME');
    return $name !== '' ? mb_substr($name, 0, 70) : SITE_NAME;
}

/**
 * Variabili che mancano per inviare le mail: vuoto quando Brevo è collegato.
 *
 * @return string[]
 */
function newsletter_missing_config(): array
{
    $missing = [];
    if (newsletter_env('BREVO_API_KEY') === '') {
        $missing[] = 'BREVO_API_KEY';
    }
    if (newsletter_sender_email() === '') {
        $missing[] = 'NEWSLETTER_SENDER_EMAIL';
    }
    if (newsletter_site_base() === null) {
        $missing[] = 'SITE_URL';
    }
    return $missing;
}

function newsletter_is_configured(): bool
{
    return newsletter_missing_config() === [];
}

/**
 * Indirizzo di una pagina del sito per le mail. Con $relative resta relativo
 * al sito (anteprima nel pannello); altrimenti usa soltanto SITE_URL o il
 * dominio pubblico di Railway, mai l'Host inviato dal visitatore.
 */
function newsletter_site_base(): ?string
{
    $base = rtrim(newsletter_env('SITE_URL'), '/');
    if ($base === '' && newsletter_env('RAILWAY_PUBLIC_DOMAIN') !== '') {
        $base = 'https://' . newsletter_env('RAILWAY_PUBLIC_DOMAIN');
    }
    $parts = parse_url($base);
    if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])) {
        return null;
    }
    $local = in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true);
    if (($parts['scheme'] ?? '') !== 'https' && !(($parts['scheme'] ?? '') === 'http' && $local)) {
        return null;
    }
    return $base;
}

function newsletter_url(string $path, bool $relative = false): string
{
    if ($relative) {
        return url($path);
    }
    $base = newsletter_site_base();
    if ($base === null) {
        throw new RuntimeException('Imposta SITE_URL con l\'indirizzo HTTPS pubblico del sito.');
    }
    return $base . '/' . ltrim($path, '/');
}

// ---------------------------------------------------------------------------
// Impostazioni salvate (tabella site_settings)
// ---------------------------------------------------------------------------

function site_setting(PDO $pdo, string $key): ?string
{
    $stmt = $pdo->prepare('SELECT value FROM site_settings WHERE key = :key');
    $stmt->execute(['key' => $key]);
    $value = $stmt->fetchColumn();
    return $value === false ? null : (string) $value;
}

function site_setting_set(PDO $pdo, string $key, string $value): void
{
    $pdo->prepare(
        'INSERT INTO site_settings (key, value) VALUES (:key, :value)
         ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = NOW()'
    )->execute(['key' => $key, 'value' => $value]);
}

function site_setting_delete(PDO $pdo, string $key): void
{
    $pdo->prepare('DELETE FROM site_settings WHERE key = :key')->execute(['key' => $key]);
}

/** Lock condiviso fra invii, sincronizzazioni e disiscrizioni; reentrante per connessione. */
function newsletter_action_lock(PDO $pdo): bool
{
    return (bool) $pdo->query('SELECT pg_try_advisory_lock(76390, 1)')->fetchColumn();
}

function newsletter_action_unlock(PDO $pdo): void
{
    $pdo->query('SELECT pg_advisory_unlock(76390, 1)');
}

// ---------------------------------------------------------------------------
// Brevo
// ---------------------------------------------------------------------------

/**
 * Chiamata all'API di Brevo.
 *
 * @return array{status:int, data:?array, error:?string} error è null se la
 *         risposta è 2xx, altrimenti un testo in italiano per il pannello
 */
function brevo_request(string $method, string $path, ?array $body = null): array
{
    $base = rtrim(newsletter_env('BREVO_API_BASE') ?: 'https://api.brevo.com/v3', '/');
    $headers = ['accept: application/json', 'api-key: ' . newsletter_env('BREVO_API_KEY')];
    $handle = curl_init($base . $path);
    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
    ];
    if ($body !== null) {
        $headers[] = 'content-type: application/json';
        $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    $options[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($handle, $options);

    $raw = curl_exec($handle);
    if ($raw === false) {
        error_log('Brevo: collegamento non riuscito (cURL ' . curl_errno($handle) . ').');
        return ['status' => 0, 'data' => null, 'error' => 'Brevo non risponde in questo momento: riprova tra poco.'];
    }
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    $data = is_array($decoded) ? $decoded : null;
    if ($status >= 200 && $status < 300) {
        return ['status' => $status, 'data' => $data, 'error' => null];
    }
    error_log('Brevo: richiesta rifiutata, HTTP ' . $status . '.');
    return ['status' => $status, 'data' => $data, 'error' => brevo_error_text($status, $data)];
}

function brevo_error_text(int $status, ?array $data): string
{
    $detail = trim((string) ($data['message'] ?? ''));
    $text = match (true) {
        // Stesso codice 401 della chiave sbagliata, ma la chiave è giusta.
        $status === 401 && str_contains($detail, 'IP address') => 'Brevo blocca il sito perché non ne riconosce l\'indirizzo IP: su Brevo apri Security, poi "Authorized IPs", e spegni "Block unknown IP addresses".',
        $status === 401 => 'Brevo non accetta la chiave API: controlla BREVO_API_KEY.',
        $status === 402 => 'Brevo segnala crediti esauriti: hai raggiunto il limite di invii del tuo piano.',
        $status === 429 => 'Troppe richieste a Brevo in poco tempo: riprova tra qualche minuto.',
        $status >= 500 => 'Brevo non risponde in questo momento: riprova più tardi.',
        default => 'Brevo ha rifiutato la richiesta (errore ' . $status . ').',
    };
    if ($detail !== '' && $status !== 401) {
        $text .= ' Dettaglio: ' . mb_substr($detail, 0, 160);
    }
    return $text;
}

/** @param string[] $tags */
function brevo_send_transactional(string $to, string $subject, string $html, ?string $text = null, array $tags = []): array
{
    $body = [
        'sender' => ['name' => newsletter_sender_name(), 'email' => newsletter_sender_email()],
        'to' => [['email' => $to]],
        'subject' => $subject,
        'htmlContent' => $html,
    ];
    if ($text !== null) {
        $body['textContent'] = $text;
    }
    if ($tags !== []) {
        $body['tags'] = $tags;
    }
    return brevo_request('POST', '/smtp/email', $body);
}

/**
 * Id della lista Brevo degli iscritti: BREVO_LIST_ID se impostata, poi quella
 * salvata, poi una lista con il nome NEWSLETTER_LIST_NAME; se non c'è la crea.
 * Con $create = false non chiama Brevo per cercarla o crearla.
 */
function newsletter_brevo_list_id(PDO $pdo, ?string &$error = null, bool $create = true): ?int
{
    $error = null;
    $fromEnv = newsletter_env('BREVO_LIST_ID');
    if ($fromEnv !== '') {
        if (ctype_digit($fromEnv) && (int) $fromEnv > 0) {
            $bound = site_setting($pdo, 'brevo_bound_list_id');
            if ($bound !== null && (int) $bound !== (int) $fromEnv) {
                $error = NEWSLETTER_LIST_CHANGED;
                return null;
            }
            site_setting_set($pdo, 'brevo_bound_list_id', (string) (int) $fromEnv);
            return (int) $fromEnv;
        }
        $error = 'BREVO_LIST_ID deve essere il numero della lista su Brevo.';
        return null;
    }
    $saved = site_setting($pdo, 'brevo_list_id');
    if ($saved !== null && ctype_digit($saved) && (int) $saved > 0) {
        $bound = site_setting($pdo, 'brevo_bound_list_id');
        if ($bound !== null && (int) $bound !== (int) $saved) {
            $error = NEWSLETTER_LIST_CHANGED;
            return null;
        }
        site_setting_set($pdo, 'brevo_bound_list_id', $saved);
        return (int) $saved;
    }
    if (site_setting($pdo, 'brevo_bound_list_id') !== null) {
        $error = NEWSLETTER_LIST_CHANGED;
        return null;
    }
    if (!$create) {
        return null;
    }

    for ($offset = 0; $offset < 1000; $offset += 50) {
        $found = brevo_request('GET', '/contacts/lists?limit=50&offset=' . $offset . '&sort=asc');
        if ($found['status'] === 404) {
            break;
        }
        if ($found['error'] !== null) {
            $error = $found['error'];
            return null;
        }
        $lists = is_array($found['data']['lists'] ?? null) ? $found['data']['lists'] : [];
        foreach ($lists as $list) {
            if (($list['name'] ?? '') === NEWSLETTER_LIST_NAME && (int) ($list['id'] ?? 0) > 0) {
                site_setting_set($pdo, 'brevo_list_id', (string) (int) $list['id']);
                site_setting_set($pdo, 'brevo_bound_list_id', (string) (int) $list['id']);
                return (int) $list['id'];
            }
        }
        if (count($lists) < 50) {
            break;
        }
    }

    // Una lista su Brevo sta sempre in una cartella: si usa la prima che c'è.
    $folders = brevo_request('GET', '/contacts/folders?limit=10&offset=0&sort=asc');
    if ($folders['error'] !== null && $folders['status'] !== 404) {
        $error = $folders['error'];
        return null;
    }
    $folderId = (int) ($folders['data']['folders'][0]['id'] ?? 0);
    if ($folderId <= 0) {
        $folder = brevo_request('POST', '/contacts/folders', ['name' => SITE_NAME]);
        if ($folder['error'] !== null) {
            $error = $folder['error'];
            return null;
        }
        $folderId = (int) ($folder['data']['id'] ?? 0);
    }
    $list = brevo_request('POST', '/contacts/lists', ['name' => NEWSLETTER_LIST_NAME, 'folderId' => $folderId]);
    if ($list['error'] !== null) {
        $error = $list['error'];
        return null;
    }
    $listId = (int) ($list['data']['id'] ?? 0);
    if ($listId <= 0) {
        $error = 'Brevo non ha restituito il numero della nuova lista.';
        return null;
    }
    site_setting_set($pdo, 'brevo_list_id', (string) $listId);
    site_setting_set($pdo, 'brevo_bound_list_id', (string) $listId);
    return $listId;
}

/**
 * Mette un iscritto confermato nella lista Brevo. Di norma toglie anche il
 * blocco messo da Brevo a chi si era disiscritto: ha appena riconfermato.
 * Con $keepBlocked = true il blocco resta (vedi newsletter_rebuild_list()).
 */
function newsletter_push_contact(PDO $pdo, array $subscriber, int $listId, bool $keepBlocked = false): ?string
{
    $contact = ['email' => $subscriber['email'], 'listIds' => [$listId], 'updateEnabled' => true];
    if (!$keepBlocked) {
        $contact['emailBlacklisted'] = false;
    }
    $result = brevo_request('POST', '/contacts', $contact);
    if ($result['error'] !== null) {
        return $result['error'];
    }
    $pdo->prepare('UPDATE newsletter_subscribers SET brevo_synced = TRUE WHERE id = :id')
        ->execute(['id' => $subscriber['id']]);
    return null;
}

/** Carica su Brevo i confermati non ancora nella lista; restituisce quanti non ci sono riusciti. */
function newsletter_push_unsynced(PDO $pdo, int $listId): int
{
    $rows = $pdo->query(
        "SELECT id, email FROM newsletter_subscribers WHERE status = 'confirmed' AND brevo_synced = FALSE ORDER BY id"
    )->fetchAll();
    $failed = 0;
    foreach ($rows as $i => $row) {
        if ($i > 0) {
            usleep(NEWSLETTER_CONTACT_PAUSE);
        }
        if (newsletter_push_contact($pdo, $row, $listId) !== null) {
            $failed++;
        }
    }
    return $failed;
}

/**
 * Toglie dalla lista Brevo le mail di chi si è disiscritto dal sito. Se Brevo
 * non risponde restano in coda (newsletter_removals) e si riprova prima del
 * prossimo invio: nessuno riceve mail dopo essersi disiscritto.
 */
function newsletter_flush_removals(PDO $pdo, int $listId): ?string
{
    $rows = $pdo->query('SELECT email, created_at FROM newsletter_removals ORDER BY created_at')->fetchAll();
    $delete = $pdo->prepare('DELETE FROM newsletter_removals WHERE email = :email AND created_at = :created');
    foreach (array_chunk($rows, 150) as $batch) {
        $result = brevo_request('POST', '/contacts/lists/' . $listId . '/contacts/remove', ['emails' => array_column($batch, 'email')]);
        // 400 e 404 arrivano anche quando il contatto non è già più nella
        // lista o su Brevo: in quel caso si controlla indirizzo per indirizzo.
        if ($result['error'] !== null && !in_array($result['status'], [400, 404], true)) {
            return $result['error'];
        }
        $removed = $result['error'] === null ? array_map('strtolower', (array) ($result['data']['contacts']['success'] ?? [])) : [];
        foreach ($batch as $row) {
            if (!in_array(strtolower($row['email']), $removed, true)) {
                $error = newsletter_check_removed($row['email'], $listId);
                if ($error !== null) {
                    return $error;
                }
            }
            $delete->execute(['email' => $row['email'], 'created' => $row['created_at']]);
        }
    }
    return null;
}

/** null se l'indirizzo non è nella lista Brevo, altrimenti perché l'invio resta fermo. */
function newsletter_check_removed(string $email, int $listId): ?string
{
    $contact = brevo_request('GET', '/contacts/' . rawurlencode($email));
    if ($contact['status'] === 404) {
        return null;
    }
    if ($contact['error'] !== null) {
        return $contact['error'];
    }
    return in_array($listId, array_map('intval', (array) ($contact['data']['listIds'] ?? [])), true)
        ? 'Brevo non ha ancora tolto dalla lista chi si è disiscritto. Riprova tra qualche minuto.'
        : null;
}

function newsletter_queue_removal(PDO $pdo, string $email): void
{
    $pdo->prepare('INSERT INTO newsletter_removals (email) VALUES (:email)
        ON CONFLICT (email) DO UPDATE SET created_at = NOW()')->execute(['email' => $email]);
}

/**
 * Cancella dal sito chi si è disiscritto dal link nelle mail di Brevo (Brevo
 * lo blocca o lo segna come disiscritto) e chi è stato tolto a mano dalla
 * lista. Riguarda solo chi era già su Brevo: chi ha appena riconfermato dal
 * sito resta, e al caricamento torna attivo anche là.
 *
 * @return string|null errore da mostrare nel pannello, o null
 */
function newsletter_pull_unsubscribes(PDO $pdo, int $listId): ?string
{
    if (!newsletter_action_lock($pdo)) {
        return 'È già in corso un\'operazione della newsletter. Riprova tra poco.';
    }
    try {
        return newsletter_pull_unsubscribes_locked($pdo, $listId);
    } finally {
        newsletter_action_unlock($pdo);
    }
}

function newsletter_pull_unsubscribes_locked(PDO $pdo, int $listId): ?string
{
    if (site_setting($pdo, 'brevo_list_problem') === 'rebuilding') {
        return NEWSLETTER_LIST_PROBLEM;
    }

    $listed = [];
    $optedOut = [];
    $complete = false;
    for ($offset = 0; $offset < 50000; $offset += 500) {
        $result = brevo_request('GET', '/contacts/lists/' . $listId . '/contacts?limit=500&offset=' . $offset . '&sort=asc');
        if ($result['status'] === 404) {
            site_setting_set($pdo, 'brevo_list_problem', 'missing');
            return NEWSLETTER_LIST_PROBLEM;
        }
        if ($result['error'] !== null) {
            return $result['error'];
        }
        $contacts = $result['data']['contacts'] ?? null;
        if (!is_array($contacts)) {
            return 'Brevo ha restituito una lista non valida. Nessun iscritto è stato modificato.';
        }
        foreach ($contacts as $contact) {
            if (!is_array($contact) || !is_string($contact['email'] ?? null)) {
                return 'Brevo ha restituito un contatto non valido. Nessun iscritto è stato modificato.';
            }
            $email = strtolower($contact['email']);
            $leftList = in_array($listId, array_map('intval', (array) ($contact['listUnsubscribed'] ?? [])), true);
            if (!empty($contact['emailBlacklisted']) || $leftList) {
                $optedOut[$email] = true;
            } else {
                $listed[$email] = true;
            }
        }
        if (count($contacts) < 500) {
            $complete = true;
            break;
        }
    }
    if (!$complete) {
        return 'La lista Brevo supera i 50.000 contatti. Nessun iscritto è stato modificato.';
    }

    $rows = $pdo->query(
        "SELECT id, LOWER(email) AS email, confirmed_at > NOW() - INTERVAL '" . NEWSLETTER_MISSING_GRACE_MINUTES . " minutes' AS just_confirmed
         FROM newsletter_subscribers WHERE brevo_synced = TRUE"
    )->fetchAll();
    // Subito dopo aver ricreato la lista vale la stessa attesa per tutti.
    $justRebuilt = (int) (site_setting($pdo, 'brevo_list_rebuilt_at') ?? 0) > time() - NEWSLETTER_MISSING_GRACE_MINUTES * 60;
    $remove = [];
    $missing = [];
    $stillListed = 0;
    foreach ($rows as $row) {
        if (isset($optedOut[$row['email']])) {
            $remove[] = $row['id'];
        } elseif (isset($listed[$row['email']])) {
            $stillListed++;
        } elseif (!$justRebuilt && !$row['just_confirmed']) {
            $missing[] = $row['id'];
        }
    }
    // Se mancano tutti insieme la lista è stata svuotata o sostituita per
    // errore: non è una disiscrizione, e cancellarli sarebbe definitivo.
    $listEmptied = $stillListed === 0 && count($missing) >= 5;
    if (!$listEmptied) {
        $remove = array_merge($remove, $missing);
    }
    foreach (array_chunk($remove, 200) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $pdo->prepare("DELETE FROM newsletter_subscribers WHERE brevo_synced = TRUE AND id IN ($placeholders)")->execute($chunk);
    }
    if ($listEmptied) {
        site_setting_set($pdo, 'brevo_list_problem', 'missing');
        return NEWSLETTER_LIST_PROBLEM;
    }
    site_setting_delete($pdo, 'brevo_list_problem');
    return null;
}

/**
 * Crea di nuovo la lista su Brevo e ci rimette gli iscritti confermati, dopo
 * che è stata cancellata o svuotata. Chi si era disiscritto resta bloccato su
 * Brevo e al controllo successivo sparisce anche dal sito.
 *
 * @return array{ok:bool, message:string}
 */
function newsletter_rebuild_list(PDO $pdo): array
{
    if (!newsletter_action_lock($pdo)) {
        return ['ok' => false, 'message' => 'È già in corso un\'operazione della newsletter. Riprova tra poco.'];
    }
    try {
        // Finché non sono tornati tutti, nessun controllo può cancellare chi manca.
        site_setting_set($pdo, 'brevo_list_problem', 'rebuilding');
        site_setting_delete($pdo, 'brevo_list_id');
        site_setting_delete($pdo, 'brevo_bound_list_id');
        $listId = newsletter_brevo_list_id($pdo, $error);
        if ($listId === null) {
            return ['ok' => false, 'message' => (string) $error];
        }
        $check = brevo_request('GET', '/contacts/lists/' . $listId);
        if ($check['error'] !== null) {
            return ['ok' => false, 'message' => $check['status'] === 404
                ? 'Su Brevo non c\'è una lista numero ' . $listId . '. Togli BREVO_LIST_ID da Railway: il sito ne crea una da solo.'
                : $check['error']];
        }
        $rows = $pdo->query('SELECT id, email FROM newsletter_subscribers WHERE brevo_synced = TRUE ORDER BY id')->fetchAll();
        foreach ($rows as $i => $row) {
            if ($i > 0) {
                usleep(NEWSLETTER_CONTACT_PAUSE);
            }
            $error = newsletter_push_contact($pdo, $row, $listId, true);
            if ($error !== null) {
                return ['ok' => false, 'message' => 'Rimessi in lista ' . $i . ' iscritti su ' . count($rows) . '. ' . $error];
            }
        }
        site_setting_set($pdo, 'brevo_list_rebuilt_at', (string) time());
        site_setting_delete($pdo, 'brevo_list_problem');
        return ['ok' => true, 'message' => 'La lista su Brevo è pronta, con ' . count($rows) . (count($rows) === 1 ? ' iscritto.' : ' iscritti.')];
    } finally {
        newsletter_action_unlock($pdo);
    }
}

/**
 * Prepara la lista Brevo prima di un invio: toglie chi si è disiscritto dal
 * sito, riprende le disiscrizioni fatte su Brevo e carica i nuovi confermati.
 *
 * @return array{list_id:?int, error:?string, failed:int}
 */
function newsletter_prepare_list(PDO $pdo): array
{
    $listId = newsletter_brevo_list_id($pdo, $error);
    if ($listId !== null) {
        $error = newsletter_pull_unsubscribes($pdo, $listId) ?? newsletter_flush_removals($pdo, $listId);
    }
    if ($error !== null) {
        return ['list_id' => null, 'error' => $error, 'failed' => 0];
    }
    return ['list_id' => $listId, 'error' => null, 'failed' => newsletter_push_unsynced($pdo, $listId)];
}

/** Perché la lista Brevo va ricreata, o null se è a posto. Non chiama Brevo. */
function newsletter_list_problem(PDO $pdo): ?string
{
    if (!newsletter_is_configured()) {
        return null;
    }
    if (site_setting($pdo, 'brevo_list_problem') !== null) {
        return NEWSLETTER_LIST_PROBLEM;
    }
    newsletter_brevo_list_id($pdo, $error, false);
    return $error;
}

/**
 * Allinea il sito alle disiscrizioni fatte su Brevo quando si apre il
 * pannello. Il tentativo si segna prima della chiamata: se Brevo è lento o
 * fermo, il pannello non resta in attesa a ogni apertura.
 */
function newsletter_refresh_from_brevo(PDO $pdo): void
{
    if (!newsletter_is_configured()) {
        return;
    }
    $last = (int) (site_setting($pdo, 'brevo_refreshed_at') ?? 0);
    $listId = $last > time() - NEWSLETTER_REFRESH_SECONDS ? null : newsletter_brevo_list_id($pdo, $error, false);
    if ($listId !== null) {
        site_setting_set($pdo, 'brevo_refreshed_at', (string) time());
        newsletter_pull_unsubscribes($pdo, $listId);
    }
}

// ---------------------------------------------------------------------------
// Iscrizioni
// ---------------------------------------------------------------------------

function newsletter_normalize_email(string $input): ?string
{
    $email = strtolower(trim($input));
    if ($email === '' || strlen($email) > NEWSLETTER_MAX_EMAIL_CHARS || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    return $email;
}

/**
 * Registra un'iscrizione e manda la mail di conferma.
 *
 * @return 'sent'|'already'|'waiting'|'queued' queued: salvata, ma la conferma
 *         non è partita (Brevo non collegato o non raggiungibile)
 */
function newsletter_subscribe(PDO $pdo, string $email, string $source = 'home'): string
{
    $email = newsletter_normalize_email($email) ?? throw new InvalidArgumentException('Indirizzo email non valido.');
    $source = in_array($source, ['home', 'footer'], true) ? $source : 'home';
    $pdo->exec("DELETE FROM newsletter_subscribers WHERE status = 'pending' AND created_at < NOW() - INTERVAL '" . NEWSLETTER_PENDING_DAYS . " days'");

    $stmt = $pdo->prepare(
        "SELECT id, email, token, status,
                (confirmation_sent_at IS NOT NULL AND confirmation_sent_at > NOW() - INTERVAL '" . NEWSLETTER_RESEND_SECONDS . " seconds') AS recently_sent
         FROM newsletter_subscribers WHERE LOWER(email) = :email"
    );
    $stmt->execute(['email' => $email]);
    $subscriber = $stmt->fetch();

    if ($subscriber && $subscriber['status'] === 'confirmed') {
        return 'already';
    }
    if ($subscriber && $subscriber['recently_sent']) {
        return 'waiting';
    }
    if (!$subscriber) {
        $insert = $pdo->prepare(
            'INSERT INTO newsletter_subscribers (email, token, source) VALUES (:email, :token, :source)
             ON CONFLICT DO NOTHING RETURNING id, email, token, status'
        );
        $insert->execute(['email' => $email, 'token' => bin2hex(random_bytes(32)), 'source' => $source]);
        $subscriber = $insert->fetch();
        if (!$subscriber) {
            return 'waiting'; // iscrizione arrivata in contemporanea
        }
    }
    if (!newsletter_is_configured()) {
        return 'queued';
    }
    return newsletter_send_confirmation($pdo, $subscriber) ? 'sent' : 'queued';
}

function newsletter_send_confirmation(PDO $pdo, array $subscriber): bool
{
    if (!newsletter_is_configured()) {
        return false;
    }
    // Prenota l'invio con un unico UPDATE: due richieste contemporanee non
    // possono spedire due conferme allo stesso indirizzo.
    $claim = $pdo->prepare("UPDATE newsletter_subscribers SET confirmation_sent_at = NOW()
        WHERE id = :id AND status = 'pending'
          AND created_at >= NOW() - INTERVAL '" . NEWSLETTER_PENDING_DAYS . " days'
          AND (confirmation_sent_at IS NULL OR confirmation_sent_at < NOW() - INTERVAL '" . NEWSLETTER_RESEND_SECONDS . " seconds')
        RETURNING id");
    $claim->execute(['id' => $subscriber['id']]);
    if ($claim->fetchColumn() === false) {
        return false;
    }
    $confirmUrl = newsletter_url('newsletter.php?confirm=' . $subscriber['token']);
    $result = brevo_send_transactional(
        $subscriber['email'],
        'Conferma la tua iscrizione a ' . SITE_NAME,
        newsletter_confirmation_html($confirmUrl),
        newsletter_confirmation_text($confirmUrl),
        ['newsletter-conferma']
    );
    if ($result['error'] !== null) {
        $pdo->prepare("UPDATE newsletter_subscribers SET confirmation_sent_at = NULL WHERE id = :id AND status = 'pending'")
            ->execute(['id' => $subscriber['id']]);
        return false;
    }
    return true;
}

/**
 * Manda la conferma a chi è in attesa e non l'ha mai ricevuta (iscritti
 * prima che Brevo fosse collegato, o quando Brevo non rispondeva).
 *
 * @return array{sent:int, failed:int}
 */
function newsletter_send_pending_confirmations(PDO $pdo): array
{
    $pdo->exec("DELETE FROM newsletter_subscribers WHERE status = 'pending' AND created_at < NOW() - INTERVAL '" . NEWSLETTER_PENDING_DAYS . " days'");
    $rows = $pdo->query(
        "SELECT id, email, token FROM newsletter_subscribers
         WHERE status = 'pending' AND confirmation_sent_at IS NULL ORDER BY id LIMIT 50"
    )->fetchAll();
    $sent = 0;
    foreach ($rows as $row) {
        if (newsletter_send_confirmation($pdo, $row)) {
            $sent++;
        }
    }
    return ['sent' => $sent, 'failed' => count($rows) - $sent];
}

function newsletter_find_by_token(PDO $pdo, string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT id, email, token, status, brevo_synced FROM newsletter_subscribers WHERE token = :token
        AND (status = 'confirmed' OR created_at >= NOW() - INTERVAL '" . NEWSLETTER_PENDING_DAYS . " days')");
    $stmt->execute(['token' => $token]);
    $subscriber = $stmt->fetch();
    return $subscriber ?: null;
}

/** Conferma dal link della mail; null se il link non vale più. */
function newsletter_confirm(PDO $pdo, string $token): ?array
{
    if (!newsletter_action_lock($pdo)) {
        throw new RuntimeException('È in corso un invio. Riprova tra poco.');
    }
    try {
        return newsletter_confirm_locked($pdo, $token);
    } finally {
        newsletter_action_unlock($pdo);
    }
}

function newsletter_confirm_locked(PDO $pdo, string $token): ?array
{
    $subscriber = newsletter_find_by_token($pdo, $token);
    if ($subscriber === null) {
        return null;
    }
    if ($subscriber['status'] !== 'confirmed') {
        $pdo->prepare("UPDATE newsletter_subscribers SET status = 'confirmed', confirmed_at = NOW() WHERE id = :id")
            ->execute(['id' => $subscriber['id']]);
        $subscriber['status'] = 'confirmed';
        // Il nuovo consenso esplicito supera una rimozione della precedente
        // iscrizione rimasta in coda durante un guasto di Brevo.
        $pdo->prepare('DELETE FROM newsletter_removals WHERE email = :email')
            ->execute(['email' => $subscriber['email']]);
    }
    // Se Brevo non risponde ora, l'iscritto viene caricato prima del prossimo invio.
    if (!$subscriber['brevo_synced'] && newsletter_is_configured()) {
        $listId = newsletter_brevo_list_id($pdo, $error);
        if ($listId !== null) {
            newsletter_push_contact($pdo, $subscriber, $listId);
        }
    }
    return $subscriber;
}

/** Cancella l'iscritto dal sito e lo toglie dalla lista Brevo. */
function newsletter_delete_subscriber(PDO $pdo, array $subscriber): void
{
    if (!newsletter_action_lock($pdo)) {
        throw new RuntimeException('È in corso un invio. Riprova tra poco.');
    }
    try {
        newsletter_delete_subscriber_locked($pdo, $subscriber);
    } finally {
        newsletter_action_unlock($pdo);
    }
}

function newsletter_delete_subscriber_locked(PDO $pdo, array $subscriber): void
{
    $pdo->beginTransaction();
    try {
        if ($subscriber['status'] === 'confirmed' || $subscriber['brevo_synced']) {
            newsletter_queue_removal($pdo, $subscriber['email']);
        }
        $pdo->prepare('DELETE FROM newsletter_subscribers WHERE id = :id')->execute(['id' => $subscriber['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    if (newsletter_is_configured()) {
        $listId = newsletter_brevo_list_id($pdo, $error, false);
        if ($listId !== null) {
            newsletter_flush_removals($pdo, $listId);
        }
    }
}

function newsletter_unsubscribe(PDO $pdo, string $token): bool
{
    $subscriber = newsletter_find_by_token($pdo, $token);
    if ($subscriber === null) {
        return false;
    }
    newsletter_delete_subscriber($pdo, $subscriber);
    return true;
}

/**
 * Risposta a chi si è appena iscritto, uguale per ogni indirizzo: così non
 * si rivela chi è già in elenco. Finché Brevo non è collegato non parte
 * nessuna mail, quindi non si promette che arrivi subito.
 *
 * @return array{title:string, message:string}
 */
function newsletter_thanks(): array
{
    if (!newsletter_is_configured()) {
        return [
            'title' => 'Richiesta ricevuta',
            'message' => 'Appena partono le nostre mail ti scriviamo. Nella prima trovi il link per confermare l\'iscrizione.',
        ];
    }
    return [
        'title' => 'Controlla la tua mail',
        'message' => 'Ti mandiamo una mail con il link per confermare l\'iscrizione. Se non la vedi, guarda nello spam. '
            . 'Se ricevi già le nostre mail, non devi fare nulla.',
    ];
}

/**
 * Iscrizione dal modulo pubblico: stessi controlli per la versione con
 * JavaScript (risposta JSON) e senza (pagina newsletter.php).
 *
 * @return array{0:int, 1:string} stato HTTP e messaggio per il visitatore
 */
function newsletter_handle_subscribe(PDO $pdo, array $post): array
{
    if (!request_is_same_origin()) {
        return [403, 'Richiesta non valida: ricarica la pagina e riprova.'];
    }
    $csrf = $post['csrf_token'] ?? null;
    if (!is_string($csrf) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrf)) {
        return [403, 'La sessione è scaduta: ricarica la pagina e riprova.'];
    }
    if (($post['consent'] ?? null) !== '1') {
        return [422, 'Per iscriverti, acconsenti a ricevere offerte e novità via email.'];
    }
    // Campo nascosto che solo i programmi automatici compilano: finto successo.
    if (!is_string($post['website'] ?? '') || trim($post['website'] ?? '') !== '') {
        return [200, newsletter_thanks()['message']];
    }
    $email = is_string($post['email'] ?? null) ? newsletter_normalize_email($post['email']) : null;
    if ($email === null) {
        return [422, 'Controlla l\'indirizzo email: sembra incompleto o scritto male.'];
    }
    if (!rate_limit_allow($pdo, 'newsletter', client_ip(), 5, 600)
        || !rate_limit_allow($pdo, 'newsletter-email', $email, 3, 3600)
        || !rate_limit_allow($pdo, 'newsletter-all', 'tutti', 150, 3600)) {
        return [429, 'Troppi tentativi in poco tempo: riprova tra qualche minuto.'];
    }
    try {
        newsletter_subscribe($pdo, $email, is_string($post['source'] ?? null) ? $post['source'] : 'home');
    } catch (Throwable $e) {
        error_log('Newsletter, iscrizione non salvata: ' . $e->getMessage());
        return [500, 'Non siamo riusciti a registrare l\'iscrizione: riprova tra poco.'];
    }
    return [200, newsletter_thanks()['message']];
}

// ---------------------------------------------------------------------------
// Contenuto degli aggiornamenti
// ---------------------------------------------------------------------------

/** Dati pubblici di un prodotto per la mail (mai il prezzo d'acquisto). */
function newsletter_product_view(array $product, bool $relative): array
{
    return [
        'brand' => (string) $product['brand'],
        'name' => display_product_name((string) $product['name'], decode_variants($product['variants'] ?? null)),
        'price' => $product['price'] !== null ? (float) $product['price'] : null,
        'url' => newsletter_url('product.php?id=' . (int) $product['id'], $relative),
        // v cambia insieme alla foto: Gmail e altri tengono una copia delle immagini.
        'image' => !empty($product['image_path'])
            ? newsletter_url('email-image.php?id=' . (int) $product['id'] . '&v=' . substr(md5((string) $product['image_path']), 0, 8), $relative)
            : null,
    ];
}

/**
 * Offerte attive e nuovi arrivi da mettere nella mail.
 *
 * @return array{offers: array, products: array}
 */
function newsletter_campaign_data(PDO $pdo, bool $withOffers, bool $withProducts, bool $relative = false): array
{
    $offers = [];
    if ($withOffers) {
        $rows = $pdo->query(
            'SELECT id, name, offer_price FROM offers WHERE active = TRUE ORDER BY created_at DESC LIMIT ' . NEWSLETTER_MAX_OFFERS
        )->fetchAll();
        foreach ($rows as $offer) {
            $stmt = $pdo->prepare('SELECT p.id, p.brand, p.name, p.variants, p.price, p.image_path
                FROM offer_products op INNER JOIN products p ON p.id = op.product_id
                WHERE op.offer_id = :id ORDER BY p.name ASC');
            $stmt->execute(['id' => $offer['id']]);
            $products = $stmt->fetchAll();
            if ($products === []) {
                continue;
            }
            $savings = calculate_offer_savings((float) $offer['offer_price'], $products);
            $offers[] = [
                'name' => (string) $offer['name'],
                'price' => (float) $offer['offer_price'],
                'original' => $savings['sum'],
                'discount' => $savings['discount_percent'],
                'products' => array_map(fn(array $p) => newsletter_product_view($p, $relative), $products),
            ];
        }
    }
    $products = [];
    if ($withProducts) {
        $rows = $pdo->query(
            'SELECT id, brand, name, variants, price, image_path FROM products
             WHERE is_new_arrival = TRUE ORDER BY created_at DESC, brand ASC, name ASC LIMIT ' . NEWSLETTER_MAX_PRODUCTS
        )->fetchAll();
        $products = array_map(fn(array $p) => newsletter_product_view($p, $relative), $rows);
    }
    return ['offers' => $offers, 'products' => $products];
}

/**
 * Testo sicuro per la mail: HTML con escape e niente "{{" / "{%", che Brevo
 * leggerebbe come istruzioni del suo linguaggio dei modelli.
 */
function newsletter_e(string $text): string
{
    return str_replace(['{{', '}}', '{%', '%}'], ['{ {', '} }', '{ %', '% }'], h($text));
}

const NEWSLETTER_SERIF = 'Georgia,\'Times New Roman\',serif';

/** Pulsante che funziona anche in Outlook (cella di tabella con sfondo). */
function newsletter_button(string $href, string $label): string
{
    return '<table role="presentation" cellpadding="0" cellspacing="0" align="center" style="margin:0 auto;">'
        . '<tr><td align="center" bgcolor="#6f5d91" style="border-radius:999px;background:#6f5d91;">'
        . '<a href="' . h($href) . '" style="display:inline-block;padding:15px 34px;font-family:Arial,Helvetica,sans-serif;'
        . 'font-size:16px;font-weight:bold;color:#fbf4ea;text-decoration:none;border-radius:999px;">' . newsletter_e($label) . '</a>'
        . '</td></tr></table>';
}

/** Riga della mail: una cella con il suo margine, dentro la cornice. */
function newsletter_row(string $content, string $padding = '0 28px', string $style = ''): string
{
    return '<tr><td style="padding:' . $padding . ';' . $style . '">' . $content . '</td></tr>';
}

function newsletter_heading(string $text): string
{
    return '<h2 style="margin:0;font-family:' . NEWSLETTER_SERIF . ';font-size:24px;line-height:1.25;font-weight:bold;color:#3b2d4c;">'
        . newsletter_e($text) . '</h2>';
}

/** Fascia rosa sotto la testata: il titolo della mail e due righe di testo. */
function newsletter_hero(string $title, string $text): string
{
    $content = '<h1 style="margin:0;font-family:' . NEWSLETTER_SERIF . ';font-size:32px;line-height:1.2;font-weight:bold;color:#3b2d4c;">'
        . newsletter_e($title) . '</h1>';
    if (trim($text) !== '') {
        $content .= '<p style="margin:14px 0 0;font-size:16px;line-height:1.6;color:#3b2d4c;">'
            . nl2br(newsletter_e(trim($text)), false) . '</p>';
    }
    return '<tr><td bgcolor="#f6d3de" align="center" style="padding:38px 32px 40px;background-color:#f6d3de;'
        . 'background-image:linear-gradient(155deg,#f1c1d1,#f9e2e8 78%);">' . $content . '</td></tr>';
}

/**
 * Cornice comune alle mail: testata lilla con il logo, righe di contenuto e
 * piede lilla scuro. $rows sono righe <tr>, vedi newsletter_row().
 */
function newsletter_layout(string $title, string $preheader, string $rows, string $footer, bool $relative = false): string
{
    $logo = newsletter_url('email-image.php?logo=1', $relative);
    $home = newsletter_url('index.php', $relative);
    return '<!DOCTYPE html><html lang="it"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light">'
        . '<title>' . newsletter_e($title) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f3e8f1;">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#f3e8f1;">' . newsletter_e($preheader) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3e8f1;table-layout:fixed;">'
        . '<tr><td align="center" style="padding:20px 10px;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#fdf9fc;'
        . 'border-radius:24px;overflow:hidden;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.6;color:#3b2d4c;">'
        . '<tr><td align="center" bgcolor="#6f5d91" style="background:#6f5d91;padding:18px 24px;">'
        . '<a href="' . h($home) . '" style="text-decoration:none;"><img src="' . h($logo) . '" width="180" height="75" alt="BeautyDrops" '
        . 'style="display:block;width:180px;height:auto;border:0;color:#fbf4ea;font-family:' . NEWSLETTER_SERIF . ';font-size:26px;"></a>'
        . '</td></tr>'
        . $rows
        . '<tr><td bgcolor="#45375c" align="center" style="background:#45375c;padding:24px 32px 26px;font-size:13px;line-height:1.6;color:#e6dcea;">'
        . $footer . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

/**
 * Foto quadrata del prodotto, larga quanto la sua cella. $width è la misura
 * per i programmi di posta che ignorano le percentuali (Outlook).
 */
function newsletter_image(array $product, int $width): string
{
    if ($product['image'] === null) {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" height="' . $width . '" '
            . 'bgcolor="#f4ebf4" style="border-radius:16px;font-family:' . NEWSLETTER_SERIF . ';font-size:18px;color:#6f5d91;">'
            . newsletter_e($product['brand']) . '</td></tr></table>';
    }
    return '<img src="' . h($product['image']) . '" width="' . $width . '" alt="' . newsletter_e($product['brand'] . ' ' . $product['name']) . '" '
        . 'style="display:block;width:100%;height:auto;border:0;border-radius:16px;background:#f4ebf4;font-size:13px;color:#66597a;">';
}

function newsletter_offer_html(array $offer): string
{
    $photos = array_slice($offer['products'], 0, 3);
    $cells = '';
    foreach ($photos as $i => $product) {
        $cells .= ($i > 0 ? '<td width="8" style="width:8px;font-size:0;">&nbsp;</td>' : '')
            . '<td valign="top"><a href="' . h($product['url']) . '" style="text-decoration:none;">'
            . newsletter_image($product, intdiv(544 - 8 * (count($photos) - 1), count($photos))) . '</a></td>';
    }

    $price = '<span style="font-size:24px;font-weight:bold;color:#574672;white-space:nowrap;">' . newsletter_e(format_price($offer['price'])) . '</span>';
    if ($offer['original'] !== null && $offer['original'] > $offer['price']) {
        $price = '<span style="font-size:14px;color:#66597a;text-decoration:line-through;white-space:nowrap;">'
            . newsletter_e(format_price($offer['original'])) . '</span><br>' . $price;
    }
    if ($offer['discount'] !== null && $offer['discount'] > 0) {
        $price .= '<br><span style="font-size:14px;font-weight:bold;color:#7d5f1f;white-space:nowrap;">Risparmi il ' . (int) $offer['discount'] . '%</span>';
    }

    // Una sola foto occuperebbe mezza mail: resta grande come nelle altre offerte.
    $photosWidth = count($photos) === 1 ? '50%' : '100%';
    return newsletter_row(
        '<table role="presentation" width="' . $photosWidth . '" cellpadding="0" cellspacing="0" style="table-layout:fixed;"><tr>' . $cells . '</tr></table>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:14px;"><tr>'
        . '<td valign="top" style="padding-right:16px;">'
        . '<p style="margin:0 0 4px;font-family:' . NEWSLETTER_SERIF . ';font-size:20px;line-height:1.3;font-weight:bold;color:#3b2d4c;">' . newsletter_e($offer['name']) . '</p>'
        . '<p style="margin:0;font-size:14px;line-height:1.5;color:#66597a;">'
        . newsletter_e(implode(', ', array_map(fn($p) => $p['brand'] . ' ' . $p['name'], $offer['products']))) . '</p></td>'
        . '<td valign="top" align="right" style="line-height:1.35;">' . $price . '</td>'
        . '</tr></table>',
        '18px 28px 14px'
    );
}

function newsletter_product_html(array $product): string
{
    return '<a href="' . h($product['url']) . '" style="display:block;text-decoration:none;color:#3b2d4c;">'
        . newsletter_image($product, 264)
        . '<span style="display:block;margin-top:10px;font-size:13px;font-weight:bold;color:#7d5f1f;">' . newsletter_e($product['brand']) . '</span>'
        . '<span style="display:block;font-size:15px;line-height:1.4;color:#3b2d4c;">' . newsletter_e($product['name']) . '</span>'
        . ($product['price'] !== null
            ? '<span style="display:block;margin-top:3px;font-size:16px;font-weight:bold;color:#574672;">' . newsletter_e(format_price($product['price'])) . '</span>'
            : '')
        . '</a>';
}

/**
 * HTML dell'aggiornamento.
 *
 * @param 'brevo'|'test'|'preview' $mode brevo: il link per disiscriversi è il
 *        segnaposto {{ unsubscribe }} che Brevo sostituisce per ogni iscritto
 */
function newsletter_campaign_html(array $data, string $subject, string $intro, string $mode): string
{
    $relative = $mode === 'preview';
    $rows = newsletter_hero($subject, $intro);

    if ($data['offers'] !== []) {
        $rows .= newsletter_row(newsletter_heading('Super Offerte'), '34px 28px 0');
        foreach ($data['offers'] as $offer) {
            $rows .= newsletter_offer_html($offer);
        }
        $rows .= newsletter_row(newsletter_button(newsletter_url('index.php#offerte', $relative), 'Vedi le offerte'), '16px 28px 6px');
    }

    if ($data['products'] !== []) {
        $rows .= newsletter_row(newsletter_heading('Nuovi arrivi'), '34px 28px 18px');
        $grid = '';
        foreach (array_chunk($data['products'], 2) as $pair) {
            $grid .= '<tr><td valign="top" style="padding-bottom:24px;">' . newsletter_product_html($pair[0]) . '</td>'
                . '<td width="16" style="width:16px;font-size:0;">&nbsp;</td>'
                . '<td valign="top" style="padding-bottom:24px;">' . (isset($pair[1]) ? newsletter_product_html($pair[1]) : '&nbsp;') . '</td></tr>';
        }
        $rows .= newsletter_row('<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="table-layout:fixed;">' . $grid . '</table>')
            . newsletter_row(newsletter_button(newsletter_url('category.php?slug=cosmetici', $relative), 'Sfoglia il catalogo'), '4px 28px 6px');
    }

    // Lo stesso sconto automatico spiegato in home e nel carrello.
    $tiers = '';
    foreach (['2 pezzi' => '-5%', '3 o 4 pezzi' => '-10%', '5 o più' => '-15%'] as $quantity => $discount) {
        $tiers .= '<td align="center" style="font-size:14px;line-height:1.5;color:#3b2d4c;">'
            . '<span style="font-family:' . NEWSLETTER_SERIF . ';font-size:22px;font-weight:bold;color:#574672;">' . $discount . '</span><br>' . $quantity . '</td>';
    }
    $rows .= newsletter_row(
        '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#f7ecd2" style="table-layout:fixed;background:#f7ecd2;border-radius:16px;">'
        . '<tr><td colspan="3" align="center" style="padding:18px 16px 10px;font-size:15px;color:#3b2d4c;">Più pezzi dello stesso prodotto, sconto automatico nel carrello</td></tr>'
        . '<tr>' . $tiers . '</tr><tr><td colspan="3" style="height:16px;font-size:0;line-height:16px;">&nbsp;</td></tr></table>',
        '30px 28px 34px'
    );

    $unsubscribe = match ($mode) {
        'brevo' => '<a href="{{ unsubscribe }}" style="color:#e8d29d;">Disiscriviti</a>',
        'test' => 'È una prova: agli iscritti qui arriva il link per disiscriversi.',
        default => '<a href="#" style="color:#e8d29d;">Disiscriviti</a>',
    };
    $footer = '<p style="margin:0 0 6px;">Ricevi questa mail perché l\'hai chiesta sul sito ' . newsletter_e(SITE_NAME) . '.</p>'
        . '<p style="margin:0;">' . $unsubscribe . '</p>';

    $preheader = $data['offers'] !== []
        ? 'In offerta: ' . implode(', ', array_map(fn($o) => $o['name'], $data['offers']))
        : 'Appena arrivati: ' . implode(', ', array_unique(array_map(fn($p) => $p['brand'], array_slice($data['products'], 0, 4))));
    return newsletter_layout($subject, mb_substr($preheader, 0, 140), $rows, $footer, $relative);
}

function newsletter_confirmation_html(string $confirmUrl): string
{
    $rows = newsletter_hero('Confermi l\'iscrizione?', 'Ti scriveremo quando parte un\'offerta o arriva qualcosa di nuovo.')
        . newsletter_row(newsletter_button($confirmUrl, 'Conferma l\'iscrizione'), '34px 28px 26px')
        . newsletter_row(
            '<p style="margin:0;font-size:13px;line-height:1.6;color:#66597a;text-align:center;">Se il pulsante non funziona, apri questo indirizzo:<br>'
            . '<a href="' . h($confirmUrl) . '" style="color:#574672;word-break:break-all;">' . h($confirmUrl) . '</a></p>',
            '0 28px 34px'
        );
    $footer = '<p style="margin:0;">Non hai chiesto tu l\'iscrizione? Ignora questa mail: senza conferma non ti scriveremo.</p>';
    return newsletter_layout('Conferma la tua iscrizione', 'Un clic e ricevi offerte e nuovi arrivi di ' . SITE_NAME . '.', $rows, $footer);
}

function newsletter_confirmation_text(string $confirmUrl): string
{
    return "Confermi l'iscrizione?\n\n"
        . "Ti scriveremo quando parte un'offerta o arriva qualcosa di nuovo su " . SITE_NAME . ".\n"
        . "Per confermare apri questo link:\n" . $confirmUrl . "\n\n"
        . "Non hai chiesto tu l'iscrizione? Ignora questa mail: senza conferma non ti scriveremo.\n";
}

// ---------------------------------------------------------------------------
// Invio degli aggiornamenti
// ---------------------------------------------------------------------------

/** @return array{ok:bool, message:string} */
function newsletter_send_test(PDO $pdo, string $to, string $subject, string $intro, bool $withOffers, bool $withProducts): array
{
    if (trim($subject) === '' || mb_strlen($subject) > NEWSLETTER_MAX_SUBJECT_CHARS
        || mb_strlen($intro) > NEWSLETTER_MAX_INTRO_CHARS || preg_match('/[\r\n]/', $subject)) {
        return ['ok' => false, 'message' => 'Controlla il titolo e il messaggio della mail.'];
    }
    if (!newsletter_is_configured()) {
        return ['ok' => false, 'message' => 'Collega prima Brevo: mancano ' . implode(' e ', newsletter_missing_config()) . '.'];
    }
    $email = newsletter_normalize_email($to);
    if ($email === null) {
        return ['ok' => false, 'message' => 'Scrivi un indirizzo valido a cui mandare la prova.'];
    }
    $data = newsletter_campaign_data($pdo, $withOffers, $withProducts);
    if ($data['offers'] === [] && $data['products'] === []) {
        return ['ok' => false, 'message' => 'Non c\'è niente da mostrare: nessuna offerta attiva o nessun nuovo arrivo tra quelli scelti.'];
    }
    $result = brevo_send_transactional($email, '[Prova] ' . $subject, newsletter_campaign_html($data, $subject, $intro, 'test'), null, ['newsletter-prova']);
    return $result['error'] !== null
        ? ['ok' => false, 'message' => $result['error']]
        : ['ok' => true, 'message' => 'Prova inviata a ' . $email . ': controlla anche la cartella spam.'];
}

/**
 * Crea la campagna su Brevo per la lista degli iscritti e la invia subito.
 *
 * @return array{ok:bool, message:string}
 */
function newsletter_send_campaign(PDO $pdo, string $subject, string $intro, bool $withOffers, bool $withProducts): array
{
    if (!newsletter_action_lock($pdo)) {
        return ['ok' => false, 'message' => 'È già in corso un invio o una sincronizzazione. Riprova tra poco.'];
    }
    try {
        return newsletter_send_campaign_locked($pdo, $subject, $intro, $withOffers, $withProducts);
    } finally {
        newsletter_action_unlock($pdo);
    }
}

function newsletter_send_campaign_locked(PDO $pdo, string $subject, string $intro, bool $withOffers, bool $withProducts): array
{
    if (trim($subject) === '' || mb_strlen($subject) > NEWSLETTER_MAX_SUBJECT_CHARS
        || mb_strlen($intro) > NEWSLETTER_MAX_INTRO_CHARS || preg_match('/[\r\n]/', $subject)) {
        return ['ok' => false, 'message' => 'Controlla il titolo e il messaggio della mail.'];
    }
    if (!newsletter_is_configured()) {
        return ['ok' => false, 'message' => 'Collega prima Brevo: mancano ' . implode(' e ', newsletter_missing_config()) . '.'];
    }
    $data = newsletter_campaign_data($pdo, $withOffers, $withProducts);
    if ($data['offers'] === [] && $data['products'] === []) {
        return ['ok' => false, 'message' => 'Non c\'è niente da inviare: nessuna offerta attiva o nessun nuovo arrivo tra quelli scelti.'];
    }

    $list = newsletter_prepare_list($pdo);
    if ($list['list_id'] === null) {
        return ['ok' => false, 'message' => (string) $list['error']];
    }
    $recipients = (int) $pdo->query(
        "SELECT COUNT(*) FROM newsletter_subscribers WHERE status = 'confirmed' AND brevo_synced = TRUE"
    )->fetchColumn();
    if ($recipients === 0) {
        return ['ok' => false, 'message' => 'Non ci sono ancora iscritti confermati a cui inviare.'];
    }

    $record = function (?int $campaignId, bool $sent, ?string $error) use ($pdo, $subject, $recipients, $data): void {
        $pdo->prepare(
            'INSERT INTO newsletter_campaigns (subject, brevo_campaign_id, recipients, offers_count, products_count, sent, error)
             VALUES (:subject, :campaign, :recipients, :offers, :products, :sent, :error)'
        )->execute([
            'subject' => $subject,
            'campaign' => $campaignId,
            'recipients' => $recipients,
            'offers' => count($data['offers']),
            'products' => count($data['products']),
            'sent' => $sent ? 'true' : 'false',
            'error' => $error !== null ? mb_substr($error, 0, 250) : null,
        ]);
    };

    $created = brevo_request('POST', '/emailCampaigns', [
        'name' => mb_substr(SITE_NAME . ' ' . date('d/m/Y H:i') . ' - ' . $subject, 0, 200),
        'subject' => $subject,
        'sender' => ['name' => newsletter_sender_name(), 'email' => newsletter_sender_email()],
        'htmlContent' => newsletter_campaign_html($data, $subject, $intro, 'brevo'),
        'recipients' => ['listIds' => [$list['list_id']]],
    ]);
    $campaignId = (int) ($created['data']['id'] ?? 0);
    if ($created['error'] !== null || $campaignId <= 0) {
        $error = $created['error'] ?? 'Brevo non ha restituito il numero della campagna.';
        $record(null, false, $error);
        return ['ok' => false, 'message' => $error];
    }

    $sent = brevo_request('POST', '/emailCampaigns/' . $campaignId . '/sendNow');
    if ($sent['error'] !== null) {
        $record($campaignId, false, $sent['error']);
        return ['ok' => false, 'message' => $sent['error'] . ' Controlla lo stato della campagna ' . $campaignId . ' su Brevo prima di ritentare: l\'invio potrebbe essere già stato accettato.'];
    }
    $record($campaignId, true, null);

    $message = 'Mail inviata a ' . $recipients . ($recipients === 1 ? ' iscritto' : ' iscritti')
        . ': arriva nei prossimi minuti.';
    if ($list['failed'] > 0) {
        $message .= ' ' . $list['failed'] . ' nuovi confermati non sono stati caricati su Brevo: li riprovo al prossimo invio.';
    }
    return ['ok' => true, 'message' => $message];
}
