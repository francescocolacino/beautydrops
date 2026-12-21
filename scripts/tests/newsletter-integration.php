<?php
/**
 * Integration tests against a dedicated local PostgreSQL database and a Brevo mock.
 *
 * PowerShell example (dummy credentials, no production services):
 * docker run --detach --rm --name beautydrops-newsletter-test-db --publish 127.0.0.1:55439:5432 --env POSTGRES_DB=newsletter_test --env POSTGRES_USER=newsletter_test --env POSTGRES_PASSWORD=local-test-only postgres:16-alpine
 * $env:TEST_DATABASE_URL='postgresql://newsletter_test:local-test-only@127.0.0.1:55439/newsletter_test?sslmode=disable'
 * php scripts/tests/newsletter-integration.php
 * docker stop beautydrops-newsletter-test-db
 *
 * Each run uses a temporary schema and drops only that schema on completion.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$testUrl = getenv('TEST_DATABASE_URL') ?: '';
$parts = parse_url($testUrl);
if (!is_array($parts)
    || !in_array($parts['host'] ?? '', ['localhost', '127.0.0.1', '[::1]'], true)
    || !preg_match('~^/newsletter_test(?:_[a-z0-9_]+)?$~', $parts['path'] ?? '')
) {
    fwrite(STDERR, "Set TEST_DATABASE_URL to a loopback PostgreSQL database named newsletter_test.\n");
    exit(2);
}
$root = dirname(__DIR__, 2);
$schema = 'newsletter_test_' . bin2hex(random_bytes(6));
$temporary = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $schema;
mkdir($temporary, 0700);
$processes = [];
$pdo = null;
$checks = 0;

function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
    echo "  OK $message\n";
}

function inputValue(string $html, string $name): string
{
    preg_match('/name="' . preg_quote($name, '/') . '"\s+(?:[^>]*?\s)?value="([^"]*)"/', $html, $match);
    return html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function request(string $url, ?array $body = null, ?string $cookieJar = null, array $headers = [], bool $json = true): array
{
    $handle = curl_init($url);
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => $headers]);
    if ($body !== null) {
        curl_setopt($handle, CURLOPT_POST, true);
        if ($json) {
            curl_setopt($handle, CURLOPT_HTTPHEADER, array_merge($headers, ['Content-Type: application/json']));
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body));
        } else {
            curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($body));
        }
    }
    if ($cookieJar !== null) {
        curl_setopt($handle, CURLOPT_COOKIEFILE, $cookieJar);
        curl_setopt($handle, CURLOPT_COOKIEJAR, $cookieJar);
    }
    $raw = curl_exec($handle);
    if ($raw === false) {
        throw new RuntimeException('Local HTTP request failed: ' . curl_error($handle));
    }
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    return ['status' => $status, 'raw' => $raw, 'data' => json_decode($raw, true)];
}

function server(string $router, string $cwd, string $log): string
{
    global $processes;
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if (!$socket) {
        throw new RuntimeException('Unable to allocate local test port.');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-S', $address, $router], [
        0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a'],
    ], $pipes, $cwd, null, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to launch local test server.');
    }
    fclose($pipes[0]);
    $processes[] = $process;
    for ($i = 0; $i < 40; $i++) {
        $connection = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
        if ($connection) {
            fclose($connection);
            return 'http://' . $address;
        }
        usleep(50000);
    }
    throw new RuntimeException('Local test server did not start.');
}

try {
    // Override inherited configuration before requiring any application code.
    putenv('DATABASE_URL=' . $testUrl);
    putenv('DB_SSLMODE=disable');
    putenv('PGOPTIONS=-csearch_path=' . $schema);
    putenv('BREVO_API_KEY=newsletter-local-test-key');
    putenv('NEWSLETTER_SENDER_EMAIL=sender@example.test');
    putenv('BREVO_LIST_ID');
    putenv('RAILWAY_PUBLIC_DOMAIN');
    putenv('SITE_URL=http://127.0.0.1:18080');
    putenv('NEWSLETTER_MOCK_STATE=' . $temporary . '/mock.json');
    $mock = server(__DIR__ . '/newsletter-brevo-mock.php', $root, $temporary . '/mock.log');
    putenv('BREVO_API_BASE=' . $mock . '/v3');
    require_once $root . '/includes/newsletter.php';

    $pdo = get_db();
    $pdo->exec('CREATE SCHEMA ' . $schema);
    $pdo->exec('SET search_path TO ' . $schema);
    $sql = file_get_contents($root . '/schema.sql');
    $pdo->exec($sql);
    $pdo->exec($sql);
    check(true, 'Schema applies twice without losing existing tables');

    $pdo->exec("INSERT INTO products(category, brand, name, price, purchase_price, is_new_arrival) VALUES ('cosmetici', 'Test Brand', 'Lip <b>glow</b> {{ contact.EMAIL }}', 31.25, 987654.32, TRUE)");
    $pdo->exec("INSERT INTO offers(name, offer_price) VALUES ('Offerta di prova', 25.00)");
    $pdo->exec('INSERT INTO offer_products(offer_id, product_id) VALUES (1, 1)');

    check(newsletter_normalize_email('  Alice@Example.Test  ') === 'alice@example.test', 'Email is trimmed and normalized');
    check(newsletter_normalize_email('bad@@example.test') === null, 'Invalid email is rejected');
    check(str_contains(brevo_error_text(401, ['message' => 'We have detected you are using an unrecognised IP address 192.0.2.1.']), 'Authorized IPs')
        && str_contains(brevo_error_text(401, ['message' => 'Key not found']), 'BREVO_API_KEY'), 'Panel tells a blocked IP address apart from a wrong API key');

    putenv('BREVO_API_KEY');
    newsletter_subscribe($pdo, 'offline@example.test');
    $offline = $pdo->query("SELECT * FROM newsletter_subscribers WHERE email = 'offline@example.test'")->fetch();
    check($offline['status'] === 'confirmed' && !$offline['brevo_synced'], 'Subscription is active at once even while Brevo is not configured');
    putenv('BREVO_API_KEY=newsletter-local-test-key');
    $pdo->exec("INSERT INTO newsletter_subscribers(email, status) VALUES ('waiting@example.test', 'pending')");
    $pdo->exec($sql);
    check($pdo->query("SELECT status FROM newsletter_subscribers WHERE email = 'waiting@example.test'")->fetchColumn() === 'confirmed', 'People left waiting for the old confirmation become subscribers');
    $pdo->exec('DELETE FROM newsletter_subscribers');

    newsletter_subscribe($pdo, 'alice@example.test');
    $alice = $pdo->query("SELECT * FROM newsletter_subscribers WHERE email = 'alice@example.test'")->fetch();
    $state = request($mock . '/__state')['data'];
    check($alice['status'] === 'confirmed' && $alice['brevo_synced'] && isset($state['contacts']['alice@example.test']), 'A new subscriber is active and uploaded to Brevo at once');
    check(count($state['messages']) === 0, 'Subscribing sends no confirmation email');
    check($alice['consent_version'] === NEWSLETTER_CONSENT_VERSION && $alice['consent_at'] !== null, 'Consent text version and date are stored');
    newsletter_subscribe($pdo, 'Alice@Example.test');
    check((int) $pdo->query('SELECT COUNT(*) FROM newsletter_subscribers')->fetchColumn() === 1, 'Database has only one subscriber for the same address');

    $pdo->exec("INSERT INTO products(category, brand, name, price) VALUES ('cosmetici', 'Altro Brand', 'Mai scelto', 10), ('cosmetici', 'Terzo Brand', 'Scelto per primo', 12)");
    $pdo->exec("INSERT INTO offers(name, offer_price, active) VALUES ('Offerta spenta', 5.00, FALSE)");
    $pdo->exec('INSERT INTO offer_products(offer_id, product_id) VALUES (2, 1)');
    $ordered = newsletter_campaign_data($pdo, [2, 1, 999], [3, 1, 999]);
    check(array_column($ordered['products'], 'brand') === ['Terzo Brand', 'Test Brand'], 'Email contains only the chosen products, in the chosen order');
    check(array_column($ordered['offers'], 'name') === ['Offerta di prova'], 'Disabled or missing offers never enter the email');
    check(str_contains(newsletter_campaign_html($ordered, 'Titolo', '', 'brevo'), 'Scelti per te'), 'Products that are not new arrivals are not presented as new');
    check(count(newsletter_campaign_data($pdo, [], array_fill(0, 40, 1))['products']) === NEWSLETTER_MAX_PRODUCTS, 'Products per email are limited');

    $data = newsletter_campaign_data($pdo, [1], [1]);
    $html = newsletter_campaign_html($data, 'Novità <script>alert(1)</script>', 'Un saluto {{ contact.EMAIL }}', 'brevo');
    check(count($data['offers']) === 1 && count($data['products']) === 1, 'Newsletter contains the chosen offer and product');
    check(!str_contains($html, '987654') && !str_contains(json_encode($data), 'purchase_price'), 'Private purchase price never enters the email');
    check(!str_contains($html, '<script>') && !str_contains($html, '{{ contact.EMAIL }}'), 'Email content escapes HTML and template instructions');
    check(str_contains($html, '{{ unsubscribe }}'), 'Marketing email includes Brevo unsubscribe placeholder');

    $sent = newsletter_send_campaign($pdo, 'Campagna locale', 'Offerte di prova', [1], [1]);
    check($sent['ok'], 'Manual campaign is created and queued through local mock');
    check((int) $pdo->query('SELECT COUNT(*) FROM newsletter_campaigns WHERE sent = TRUE')->fetchColumn() === 1, 'Successful campaign is recorded in history');
    $state = request($mock . '/__state')['data'];
    $nextId = $state['nextCampaignId'];
    request($mock . '/__state', ['failure' => ['path' => '/v3/emailCampaigns/' . $nextId . '/sendNow', 'status' => 402, 'body' => ['code' => 'not_enough_credits', 'message' => 'Insufficient test credits.']]]);
    $failed = newsletter_send_campaign($pdo, 'Campagna senza crediti', '', [1], [1]);
    check(!$failed['ok'], 'Brevo credit refusal is reported as failure');
    check((int) $pdo->query('SELECT COUNT(*) FROM newsletter_campaigns WHERE sent = FALSE')->fetchColumn() === 1, 'Rejected campaign is retained in history');

    $snapshotBefore = $pdo->query('SELECT id, email, status, brevo_synced FROM newsletter_subscribers ORDER BY id')->fetchAll();
    request($mock . '/__state', ['failure' => ['path' => '/v3/contacts/lists/7/contacts', 'status' => 200, 'body' => ['contacts' => 'malformed', 'count' => 1]]]);
    check(newsletter_pull_unsubscribes($pdo, 7) !== null, 'Malformed successful provider response is rejected');
    check($pdo->query('SELECT id, email, status, brevo_synced FROM newsletter_subscribers ORDER BY id')->fetchAll() === $snapshotBefore, 'Malformed snapshot preserves subscribers');
    request($mock . '/__state', ['failure' => ['path' => '/v3/contacts/lists/7/contacts', 'status' => 200, 'body' => ['contacts' => [['email' => ['invalid']]], 'count' => 1]]]);
    check(newsletter_pull_unsubscribes($pdo, 7) !== null
        && $pdo->query('SELECT id, email, status, brevo_synced FROM newsletter_subscribers ORDER BY id')->fetchAll() === $snapshotBefore, 'Malformed contact inside a successful snapshot cannot delete local subscribers');

    foreach (['deleted-on-provider@example.test', 'removed-from-list@example.test', 'list-optout@example.test'] as $email) {
        newsletter_subscribe($pdo, $email);
    }
    $state = request($mock . '/__state')['data'];
    unset($state['contacts']['deleted-on-provider@example.test']);
    $state['contacts']['removed-from-list@example.test']['listIds'] = [];
    $state['contacts']['list-optout@example.test']['listUnsubscribed'] = [7];
    request($mock . '/__state', ['contacts' => $state['contacts']]);
    check(newsletter_pull_unsubscribes($pdo, 7) === null
        && (int) $pdo->query("SELECT COUNT(*) FROM newsletter_subscribers WHERE email IN ('deleted-on-provider@example.test', 'removed-from-list@example.test')")->fetchColumn() === 2, 'A contact just subscribed is kept even if the provider list does not show it yet');
    $pdo->exec("UPDATE newsletter_subscribers SET confirmed_at = NOW() - INTERVAL '1 hour'");
    check(newsletter_pull_unsubscribes($pdo, 7) === null, 'Complete provider list snapshot reconciles external removals');
    check((int) $pdo->query("SELECT COUNT(*) FROM newsletter_subscribers WHERE email IN ('deleted-on-provider@example.test', 'removed-from-list@example.test', 'list-optout@example.test')")->fetchColumn() === 0, 'Deleted contacts, removed list members and list-specific opt-outs disappear locally');
    check(newsletter_push_unsynced($pdo, 7) === 0, 'External removals are never automatically recreated');
    $state = request($mock . '/__state')['data'];
    check(!isset($state['contacts']['deleted-on-provider@example.test'])
        && !in_array(7, $state['contacts']['removed-from-list@example.test']['listIds'], true), 'Provider deletion and list removal remain effective after synchronization');

    $callsBeforeSwitch = count($state['requests']);
    putenv('BREVO_LIST_ID=8');
    $switched = newsletter_send_campaign($pdo, 'Non cambiare lista implicitamente', '', [1], [1]);
    check(!$switched['ok'] && count(request($mock . '/__state')['data']['requests']) === $callsBeforeSwitch, 'Changing BREVO_LIST_ID blocks sending before any provider mutation');
    check(site_setting($pdo, 'brevo_bound_list_id') === '7'
        && (int) $pdo->query("SELECT COUNT(*) FROM newsletter_subscribers WHERE email = 'alice@example.test' AND brevo_synced = TRUE")->fetchColumn() === 1, 'Refused list switch preserves existing consent synchronization');
    putenv('BREVO_LIST_ID');
    request($mock . '/__state', ['list' => null]);
    $missingList = newsletter_send_campaign($pdo, 'Lista eliminata', '', [1], [1]);
    check(!$missingList['ok'], 'A deleted provider list blocks campaign sending');
    check(request($mock . '/__state')['data']['list'] === null, 'A deleted provider list is not silently recreated');
    check(newsletter_list_problem($pdo) !== null, 'Admin is told that the provider list must be recreated');
    $rebuilt = newsletter_rebuild_list($pdo);
    $state = request($mock . '/__state')['data'];
    check($rebuilt['ok'] && $state['list'] !== null && newsletter_list_problem($pdo) === null, 'Admin can recreate a deleted provider list');
    $lastContact = array_values(array_filter($state['requests'], fn($r) => $r['method'] === 'POST' && $r['path'] === '/v3/contacts'));
    check(!array_key_exists('emailBlacklisted', end($lastContact)['body']), 'Recreating the list never reactivates addresses blocked by the provider');
    $pdo->exec("DELETE FROM site_settings WHERE key = 'brevo_list_rebuilt_at'");

    for ($i = 1; $i <= 5; $i++) {
        $pdo->exec("INSERT INTO newsletter_subscribers(email, status, brevo_synced, confirmed_at) VALUES ('emptied-$i@example.test', 'confirmed', TRUE, NOW() - INTERVAL '1 day')");
    }
    $contactsBefore = $state['contacts'];
    $total = (int) $pdo->query('SELECT COUNT(*) FROM newsletter_subscribers')->fetchColumn();
    request($mock . '/__state', ['contacts' => []]);
    check(newsletter_pull_unsubscribes($pdo, 7) !== null
        && (int) $pdo->query('SELECT COUNT(*) FROM newsletter_subscribers')->fetchColumn() === $total, 'An emptied provider list never deletes every local subscriber');
    site_setting_set($pdo, 'brevo_list_problem', 'rebuilding');
    check(newsletter_pull_unsubscribes($pdo, 7) !== null
        && (int) $pdo->query('SELECT COUNT(*) FROM newsletter_subscribers')->fetchColumn() === $total, 'An interrupted list rebuild never deletes subscribers');
    check(newsletter_rebuild_list($pdo)['ok'] && count(request($mock . '/__state')['data']['contacts']) === $total, 'Recreating an emptied list restores every subscriber');
    $pdo->exec("DELETE FROM newsletter_subscribers WHERE email LIKE 'emptied-%'");
    $pdo->exec("DELETE FROM site_settings WHERE key = 'brevo_list_rebuilt_at'");
    request($mock . '/__state', ['contacts' => $contactsBefore]);

    newsletter_queue_removal($pdo, 'unknown-to-provider@example.test');
    check(newsletter_flush_removals($pdo, 7) === null
        && (int) $pdo->query('SELECT COUNT(*) FROM newsletter_removals')->fetchColumn() === 0, 'A removal for a contact already gone from the provider does not block sending');

    $state = request($mock . '/__state')['data'];
    $state['contacts']['alice@example.test']['emailBlacklisted'] = true;
    request($mock . '/__state', ['contacts' => $state['contacts']]);
    newsletter_pull_unsubscribes($pdo, 7);
    check((int) $pdo->query('SELECT COUNT(*) FROM newsletter_subscribers')->fetchColumn() === 0, 'A Brevo unsubscribe is removed from local subscribers');

    newsletter_subscribe($pdo, 'alice@example.test');
    $state = request($mock . '/__state')['data'];
    $state['contacts']['alice@example.test']['emailBlacklisted'] = true;
    request($mock . '/__state', ['contacts' => $state['contacts']]);
    newsletter_subscribe($pdo, 'alice@example.test');
    newsletter_pull_unsubscribes($pdo, 7);
    check((int) $pdo->query('SELECT COUNT(*) FROM newsletter_subscribers')->fetchColumn() === 1
        && empty(request($mock . '/__state')['data']['contacts']['alice@example.test']['emailBlacklisted']), 'Subscribing again after a Brevo unsubscribe reactivates the address');
    newsletter_delete_subscriber($pdo, $pdo->query("SELECT * FROM newsletter_subscribers WHERE email = 'alice@example.test'")->fetch());

    newsletter_subscribe($pdo, 'bob@example.test');
    $bob = $pdo->query("SELECT * FROM newsletter_subscribers WHERE email = 'bob@example.test'")->fetch();
    request($mock . '/__state', ['failure' => ['path' => '/v3/contacts/lists/7/contacts/remove', 'status' => 400]]);
    newsletter_delete_subscriber($pdo, $bob);
    check((int) $pdo->query("SELECT COUNT(*) FROM newsletter_subscribers WHERE email = 'bob@example.test'")->fetchColumn() === 0, 'An address removed by the admin is deleted locally even if the provider refuses');
    check((int) $pdo->query("SELECT COUNT(*) FROM newsletter_removals WHERE email = 'bob@example.test'")->fetchColumn() === 1, 'A refused removal remains in the persistent retry queue');
    $campaignsBefore = count(request($mock . '/__state')['data']['campaigns']);
    request($mock . '/__state', ['failure' => ['path' => '/v3/contacts/lists/7/contacts/remove', 'status' => 400]]);
    $blocked = newsletter_send_campaign($pdo, 'Non inviare ai disiscritti', '', [1], [1]);
    check(!$blocked['ok'] && count(request($mock . '/__state')['data']['campaigns']) === $campaignsBefore, 'A failed provider removal blocks campaign creation');
    check(newsletter_flush_removals($pdo, 7) === null, 'Queued provider removal can be retried successfully');
    $state = request($mock . '/__state')['data'];
    check(!in_array(7, $state['contacts']['bob@example.test']['listIds'], true), 'Removed address leaves the provider list after retry');

    newsletter_subscribe($pdo, 'returning@example.test');
    $returning = $pdo->query("SELECT * FROM newsletter_subscribers WHERE email = 'returning@example.test'")->fetch();
    request($mock . '/__state', ['failure' => ['path' => '/v3/contacts/lists/7/contacts/remove', 'status' => 500]]);
    newsletter_delete_subscriber($pdo, $returning);
    newsletter_subscribe($pdo, 'returning@example.test');
    $renewed = $pdo->query("SELECT * FROM newsletter_subscribers WHERE email = 'returning@example.test'")->fetch();
    check(newsletter_flush_removals($pdo, 7) === null, 'Old removal queue is reconciled after a fresh subscription');
    $state = request($mock . '/__state')['data'];
    check(in_array(7, $state['contacts']['returning@example.test']['listIds'], true), 'Returning subscriber stays on the provider list');
    newsletter_delete_subscriber($pdo, $renewed);

    $empty = newsletter_send_campaign($pdo, 'Nessun iscritto', '', [1], [1]);
    check(!$empty['ok'], 'Nothing is sent without subscribers');

    $app = server($root . '/router.php', $root, $temporary . '/app.log');
    $cookieJar = $temporary . '/cookies.txt';
    $home = request($app . '/index.php', null, $cookieJar);
    check($home['status'] === 200, 'Homepage renders with newsletter enabled');
    preg_match('/name="csrf_token"\s+value="([^"]+)"/', $home['raw'], $match);
    $csrf = $match[1] ?? '';
    check($csrf !== '', 'Homepage contains a CSRF token for newsletter form');
    $cardAt = strpos($home['raw'], 'id="newsletter-home-email"');
    check(strpos($home['raw'], 'hero-categories') < $cardAt && $cardAt < strpos($home['raw'], '</section>'), 'Homepage newsletter form sits right after the categories');
    check(substr_count($home['raw'], 'data-newsletter-form') === 2 && substr_count($home['raw'], 'id="newsletter-footer-email"') === 1, 'Homepage repeats the form only in the footer, with its own field');
    check(substr_count(request($app . '/cart.php')['raw'], 'data-newsletter-form') === 1, 'Other pages show the newsletter form in the footer');
    check(preg_match('/<input type="checkbox" name="consent" value="1" required>/', $home['raw']) === 1, 'Consent is a required checkbox, not ticked in advance');
    check(!str_contains($home['raw'], 'isiscriv'), 'The site does not mention unsubscribing: the link is in every email');
    $headers = ['Accept: application/json', 'Origin: ' . $app];
    $post = ['email' => 'carol@example.test', 'consent' => '1', 'source' => 'home'];
    $noCsrf = request($app . '/newsletter-subscribe.php', $post, $cookieJar, $headers, false);
    check($noCsrf['status'] === 403, 'Public endpoint rejects a request without CSRF token');
    $post['csrf_token'] = $csrf;
    unset($post['consent']);
    $noConsent = request($app . '/newsletter-subscribe.php', $post, $cookieJar, $headers, false);
    check($noConsent['status'] === 422, 'Public endpoint rejects a request without consent');
    $post['consent'] = '1';
    $subscribe = request($app . '/newsletter-subscribe.php', $post, $cookieJar, $headers, false);
    check($subscribe['status'] === 200 && ($subscribe['data']['title'] ?? '') === 'Iscrizione riuscita', 'Public endpoint accepts valid consent and CSRF');
    $crossSite = request($app . '/newsletter-subscribe.php', $post, $cookieJar, ['Accept: application/json', 'Origin: https://unrelated.example.test'], false);
    check($crossSite['status'] === 403, 'Public endpoint rejects cross-site submissions');
    check(request($app . '/includes/newsletter.php')['status'] === 404, 'Router keeps newsletter backend private');
    check(request($app . '/scripts/tests/newsletter-brevo-mock.php')['status'] === 404, 'Router never exposes local test tools');
    check(request($app . '/admin/newsletter.php')['status'] === 302, 'Newsletter administration requires login');

    $arrayEmail = request($app . '/newsletter-subscribe.php', array_replace($post, ['email' => ['invalid']]), $cookieJar, $headers, false);
    check($arrayEmail['status'] === 422, 'Malformed array email input is rejected without a PHP error');
    $arrayCsrf = request($app . '/newsletter-subscribe.php', array_replace($post, ['csrf_token' => ['invalid']]), $cookieJar, $headers, false);
    check($arrayCsrf['status'] === 403, 'Malformed array CSRF input is rejected without a PHP error');
    $bot = request($app . '/newsletter-subscribe.php', array_replace($post, ['email' => 'bot@example.test', 'website' => 'filled-by-bot']), $cookieJar, $headers, false);
    check($bot['status'] === 200 && (int) $pdo->query("SELECT COUNT(*) FROM newsletter_subscribers WHERE email = 'bot@example.test'")->fetchColumn() === 0, 'Honeypot submission creates no subscriber');
    check(request($app . '/newsletter-subscribe.php')['status'] === 405, 'Subscribe endpoint accepts only POST');
    $fallback = request($app . '/newsletter-subscribe.php', $post, $cookieJar, ['Accept: text/html', 'Origin: ' . $app], false);
    check($fallback['status'] === 303 && str_contains(request($app . '/newsletter.php', null, $cookieJar)['raw'], 'Iscrizione riuscita'), 'Subscription works without JavaScript using redirect and result page');

    check((int) $pdo->query("SELECT COUNT(*) FROM newsletter_subscribers WHERE email = 'carol@example.test' AND status = 'confirmed'")->fetchColumn() === 1, 'Public form subscribes the visitor at once');
    // Con "no-referrer" i browser mandano "Origin: null" e il modulo verrebbe
    // rifiutato: succedeva davvero, curl non lo mostra.
    $policy = implode(' ', preg_grep('/^referrer-policy:/i', get_headers($app . '/newsletter.php') ?: []));
    check(str_contains($policy, 'same-origin') && !str_contains($policy, 'no-referrer'), 'Newsletter page lets browsers declare where the form comes from');

    for ($i = 0; $i < 3; $i++) {
        request($app . '/newsletter-subscribe.php', array_replace($post, ['email' => 'rate-' . $i . '@example.test']), $cookieJar, $headers, false);
    }
    $limited = request($app . '/newsletter-subscribe.php', array_replace($post, ['email' => 'rate-blocked@example.test']), $cookieJar, $headers, false);
    check($limited['status'] === 429, 'Public subscription rate limit blocks repeated requests');

    $pdo->prepare('INSERT INTO admins(email, password_hash) VALUES (:email, :password)')->execute([
        'email' => 'admin@example.test', 'password' => password_hash('Local-test-password-only', PASSWORD_DEFAULT),
    ]);
    $loginPage = request($app . '/admin/login.php', null, $cookieJar);
    $login = request($app . '/admin/login.php', ['csrf_token' => inputValue($loginPage['raw'], 'csrf_token'), 'email' => 'admin@example.test', 'password' => 'Local-test-password-only'], $cookieJar, ['Origin: ' . $app], false);
    check($login['status'] === 302, 'Dummy admin can sign in to isolated test database');
    $adminPage = request($app . '/admin/newsletter.php', null, $cookieJar);
    check($adminPage['status'] === 200 && str_contains($adminPage['raw'], 'sandbox=""') && str_contains($adminPage['raw'], 'srcdoc='), 'Authenticated admin sees the sandboxed newsletter preview');
    check(!str_contains($adminPage['raw'], 'newsletter-local-test-key'), 'Admin page never exposes the Brevo API key');
    newsletter_subscribe($pdo, 'admin-recipient@example.test');
    $draft = [
        'csrf_token' => inputValue($adminPage['raw'], 'csrf_token'),
        'request_token' => inputValue($adminPage['raw'], 'request_token'),
        'subject' => 'Prova dal pannello admin', 'intro' => 'Invio locale di controllo',
        'offer_ids' => ['1'], 'product_ids' => ['3', '1'], 'test_email' => 'owner@example.test',
    ];
    $live = request($app . '/admin/newsletter.php', ['action' => 'preview', 'subject' => 'Titolo dal vivo'] + $draft, $cookieJar, ['Origin: ' . $app, 'Accept: application/json'], false);
    check(str_contains((string) ($live['data']['html'] ?? ''), 'Titolo dal vivo') && ($live['data']['empty'] ?? null) === false, 'Preview follows what the admin writes');
    check(strpos($live['data']['html'], 'Scelto per primo') < strpos($live['data']['html'], 'Test Brand</span>') && !str_contains($live['data']['html'], 'Mai scelto'), 'Preview shows only the products ticked by the admin');
    $nothing = request($app . '/admin/newsletter.php', ['action' => 'preview', 'offer_ids' => ['x', ['1']], 'product_ids' => 'tutti'] + $draft, $cookieJar, ['Origin: ' . $app, 'Accept: application/json'], false);
    check($nothing['status'] === 200 && $nothing['data']['empty'] === true, 'Malformed choices are ignored without a PHP error');
    check(!str_contains($live['raw'], '987654') && !str_contains($adminPage['raw'], '987654'), 'Private purchase price never enters the preview');
    $export = request($app . '/admin/newsletter.php?export=1', null, $cookieJar);
    check(str_contains($export['raw'], 'admin-recipient@example.test;'), 'Admin can download the subscriber list');
    check(request($app . '/admin/newsletter.php?export=1')['status'] === 302, 'Subscriber list is never public');
    $beforeAdminCampaigns = count(request($mock . '/__state')['data']['campaigns']);
    request($app . '/admin/newsletter.php', $draft + ['action' => 'send'], $cookieJar, ['Origin: ' . $app], false);
    check(count(request($mock . '/__state')['data']['campaigns']) === $beforeAdminCampaigns, 'Admin cannot send without explicitly confirming the send checkbox');
    request($app . '/admin/newsletter.php', $draft + ['action' => 'preview'], $cookieJar, ['Origin: ' . $app], false);
    $adminPage = request($app . '/admin/newsletter.php', null, $cookieJar);
    $draft['request_token'] = inputValue($adminPage['raw'], 'request_token');
    $pdo->exec('UPDATE products SET price = 32.25 WHERE id = 1');
    request($app . '/admin/newsletter.php', $draft + ['action' => 'send', 'confirm_send' => '1'], $cookieJar, ['Origin: ' . $app], false);
    check(count(request($mock . '/__state')['data']['campaigns']) === $beforeAdminCampaigns, 'Admin must refresh preview after catalog content changes');
    $adminPage = request($app . '/admin/newsletter.php', null, $cookieJar);
    $draft['request_token'] = inputValue($adminPage['raw'], 'request_token');
    $messagesBefore = count(request($mock . '/__state')['data']['messages']);
    $testPost = $draft + ['action' => 'test'];
    request($app . '/admin/newsletter.php', $testPost, $cookieJar, ['Origin: ' . $app], false);
    check(count(request($mock . '/__state')['data']['messages']) === $messagesBefore + 1, 'Admin test email goes only to the selected test recipient');
    request($app . '/admin/newsletter.php', $testPost, $cookieJar, ['Origin: ' . $app], false);
    check(count(request($mock . '/__state')['data']['messages']) === $messagesBefore + 1, 'Repeating a test-email POST does not send a duplicate');
    $adminPage = request($app . '/admin/newsletter.php', null, $cookieJar);
    $draft['request_token'] = inputValue($adminPage['raw'], 'request_token');
    $sendPost = $draft + ['action' => 'send', 'confirm_send' => '1'];
    $adminSend = request($app . '/admin/newsletter.php', $sendPost, $cookieJar, ['Origin: ' . $app], false);
    check($adminSend['status'] === 303 && count(request($mock . '/__state')['data']['campaigns']) === $beforeAdminCampaigns + 1, 'Reviewed and confirmed admin send queues one campaign');
    request($app . '/admin/newsletter.php', $sendPost, $cookieJar, ['Origin: ' . $app], false);
    check(count(request($mock . '/__state')['data']['campaigns']) === $beforeAdminCampaigns + 1, 'Repeating an admin POST does not send a duplicate campaign');

    $pdo->exec("UPDATE products SET image_path = '/assets/images/beautydrops-logo.png' WHERE id = 1");
    $size = getimagesizefromstring(request($app . '/email-image.php?id=1')['raw']);
    check($size !== false && $size[0] === $size[1] && $size['mime'] === 'image/jpeg', 'Email product photos are square JPEG files');
    $logo = getimagesizefromstring(request($app . '/email-image.php?logo=1')['raw']);
    check($logo !== false && $logo['mime'] === 'image/png', 'Email logo keeps its transparent background');
    $pdo->exec("UPDATE products SET image_path = '/../schema.sql' WHERE id = 1");
    check(request($app . '/email-image.php?id=1')['status'] === 404, 'Email images never expose files outside the image folder');

    echo "\nPASS: $checks integration checks; no real emails sent.\n";
    $exitCode = 0;
} catch (Throwable $error) {
    fwrite(STDERR, "\nFAIL: " . $error->getMessage() . "\n");
    fwrite(STDERR, "Local diagnostic files: $temporary\n");
    $exitCode = 1;
} finally {
    foreach (array_reverse($processes) as $process) {
        proc_terminate($process);
        proc_close($process);
    }
    $keepSchema = ($exitCode ?? 1) === 0 && getenv('NEWSLETTER_TEST_KEEP_SCHEMA') === '1';
    if ($pdo !== null && !$keepSchema) {
        $pdo->exec('SET search_path TO public');
        $pdo->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
    }
    if ($keepSchema) {
        echo "Retained local fixture schema: $schema\n";
        echo "Use PGOPTIONS=-csearch_path=$schema for local browser verification.\n";
    }
    if (($exitCode ?? 1) === 0 && !$keepSchema) {
        foreach (glob($temporary . '/*') as $file) {
            unlink($file);
        }
        rmdir($temporary);
    }
}
exit($exitCode);
