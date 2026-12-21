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
    check(newsletter_find_by_token($pdo, 'bad') === null, 'Malformed confirmation token is rejected');
    check(str_contains(brevo_error_text(401, ['message' => 'We have detected you are using an unrecognised IP address 192.0.2.1.']), 'Authorized IPs')
        && str_contains(brevo_error_text(401, ['message' => 'Key not found']), 'BREVO_API_KEY'), 'Panel tells a blocked IP address apart from a wrong API key');

    putenv('BREVO_API_KEY');
    check(newsletter_subscribe($pdo, 'offline@example.test') === 'queued', 'Subscription remains pending while Brevo is not configured');
    check(count(request($mock . '/__state')['data']['messages']) === 0, 'Missing Brevo configuration sends no email');
    check(!str_contains(implode(' ', newsletter_thanks()), 'spam'), 'Without Brevo the visitor is not told to look for an email that was never sent');
    putenv('BREVO_API_KEY=newsletter-local-test-key');
    $pending = newsletter_send_pending_confirmations($pdo);
    check($pending['sent'] === 1 && $pending['failed'] === 0, 'Pending confirmation can be sent after configuring Brevo');
    $pdo->exec("UPDATE newsletter_subscribers SET created_at = NOW() - INTERVAL '31 days' WHERE email = 'offline@example.test'");
    $expiredToken = $pdo->query("SELECT token FROM newsletter_subscribers WHERE email = 'offline@example.test'")->fetchColumn();
    check(newsletter_confirm($pdo, $expiredToken) === null, 'Expired pending confirmation cannot activate the address');
    request($mock . '/__state', ['messages' => []]);

    $result = newsletter_subscribe($pdo, 'alice@example.test');
    check($result === 'sent', 'Subscription sends confirmation through local mock');
    $alice = $pdo->query("SELECT * FROM newsletter_subscribers WHERE email = 'alice@example.test'")->fetch();
    check($alice['status'] === 'pending', 'An unconfirmed address stays pending');
    $state = request($mock . '/__state')['data'];
    check(count($state['messages']) === 1 && count($state['contacts']) === 0, 'Pending subscriber is never uploaded to marketing list');
    check(str_contains($state['messages'][0]['htmlContent'], $alice['token']), 'Confirmation email contains the personal link');
    newsletter_subscribe($pdo, 'alice@example.test');
    check(count(request($mock . '/__state')['data']['messages']) === 1, 'Duplicate subscription is throttled');

    $confirmed = newsletter_confirm($pdo, $alice['token']);
    check(($confirmed['status'] ?? '') === 'confirmed', 'Personal link confirms subscription');
    $state = request($mock . '/__state')['data'];
    check(isset($state['contacts']['alice@example.test']), 'Confirmed subscriber is synchronized to Brevo');
    $confirmed = newsletter_confirm($pdo, $alice['token']);
    check(($confirmed['status'] ?? '') === 'confirmed', 'Confirmation link works repeatedly without duplicating subscribers');
    check((int) $pdo->query('SELECT COUNT(*) FROM newsletter_subscribers')->fetchColumn() === 1, 'Database has only one subscriber for the same address');

    $data = newsletter_campaign_data($pdo, true, true);
    $html = newsletter_campaign_html($data, 'Novità <script>alert(1)</script>', 'Un saluto {{ contact.EMAIL }}', 'brevo');
    check(count($data['offers']) === 1 && count($data['products']) === 1, 'Newsletter contains active offers and new arrivals');
    check(!str_contains($html, '987654') && !str_contains(json_encode($data), 'purchase_price'), 'Private purchase price never enters the email');
    check(!str_contains($html, '<script>') && !str_contains($html, '{{ contact.EMAIL }}'), 'Email content escapes HTML and template instructions');
    check(str_contains($html, '{{ unsubscribe }}'), 'Marketing email includes Brevo unsubscribe placeholder');

    $sent = newsletter_send_campaign($pdo, 'Campagna locale', 'Offerte di prova', true, true);
    check($sent['ok'], 'Manual campaign is created and queued through local mock');
    check((int) $pdo->query('SELECT COUNT(*) FROM newsletter_campaigns WHERE sent = TRUE')->fetchColumn() === 1, 'Successful campaign is recorded in history');
    $state = request($mock . '/__state')['data'];
    $nextId = $state['nextCampaignId'];
    request($mock . '/__state', ['failure' => ['path' => '/v3/emailCampaigns/' . $nextId . '/sendNow', 'status' => 402, 'body' => ['code' => 'not_enough_credits', 'message' => 'Insufficient test credits.']]]);
    $failed = newsletter_send_campaign($pdo, 'Campagna senza crediti', '', true, true);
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
        $getToken = $pdo->prepare('SELECT token FROM newsletter_subscribers WHERE email = :email');
        $getToken->execute(['email' => $email]);
        newsletter_confirm($pdo, $getToken->fetchColumn());
    }
    $state = request($mock . '/__state')['data'];
    unset($state['contacts']['deleted-on-provider@example.test']);
    $state['contacts']['removed-from-list@example.test']['listIds'] = [];
    $state['contacts']['list-optout@example.test']['listUnsubscribed'] = [7];
    request($mock . '/__state', ['contacts' => $state['contacts']]);
    check(newsletter_pull_unsubscribes($pdo, 7) === null
        && (int) $pdo->query("SELECT COUNT(*) FROM newsletter_subscribers WHERE email IN ('deleted-on-provider@example.test', 'removed-from-list@example.test')")->fetchColumn() === 2, 'A contact just confirmed is kept even if the provider list does not show it yet');
    $pdo->exec("UPDATE newsletter_subscribers SET confirmed_at = NOW() - INTERVAL '1 hour'");
    check(newsletter_pull_unsubscribes($pdo, 7) === null, 'Complete provider list snapshot reconciles external removals');
    check((int) $pdo->query("SELECT COUNT(*) FROM newsletter_subscribers WHERE email IN ('deleted-on-provider@example.test', 'removed-from-list@example.test', 'list-optout@example.test')")->fetchColumn() === 0, 'Deleted contacts, removed list members and list-specific opt-outs disappear locally');
    check(newsletter_push_unsynced($pdo, 7) === 0, 'External removals are never automatically recreated');
    $state = request($mock . '/__state')['data'];
    check(!isset($state['contacts']['deleted-on-provider@example.test'])
        && !in_array(7, $state['contacts']['removed-from-list@example.test']['listIds'], true), 'Provider deletion and list removal remain effective after synchronization');

    $callsBeforeSwitch = count($state['requests']);
    putenv('BREVO_LIST_ID=8');
    $switched = newsletter_send_campaign($pdo, 'Non cambiare lista implicitamente', '', true, true);
    check(!$switched['ok'] && count(request($mock . '/__state')['data']['requests']) === $callsBeforeSwitch, 'Changing BREVO_LIST_ID blocks sending before any provider mutation');
    check(site_setting($pdo, 'brevo_bound_list_id') === '7'
        && (int) $pdo->query("SELECT COUNT(*) FROM newsletter_subscribers WHERE email = 'alice@example.test' AND brevo_synced = TRUE")->fetchColumn() === 1, 'Refused list switch preserves existing consent synchronization');
    putenv('BREVO_LIST_ID');
    request($mock . '/__state', ['list' => null]);
    $missingList = newsletter_send_campaign($pdo, 'Lista eliminata', '', true, true);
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
        $pdo->exec("INSERT INTO newsletter_subscribers(email, token, status, brevo_synced, confirmed_at) VALUES ('emptied-$i@example.test', '" . bin2hex(random_bytes(32)) . "', 'confirmed', TRUE, NOW() - INTERVAL '1 day')");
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

    newsletter_subscribe($pdo, 'bob@example.test');
    $bob = $pdo->query("SELECT * FROM newsletter_subscribers WHERE email = 'bob@example.test'")->fetch();
    newsletter_confirm($pdo, $bob['token']);
    request($mock . '/__state', ['failure' => ['path' => '/v3/contacts/lists/7/contacts/remove', 'status' => 400]]);
    check(newsletter_unsubscribe($pdo, $bob['token']), 'Local unsubscribe is accepted even if provider refuses removal');
    check((int) $pdo->query("SELECT COUNT(*) FROM newsletter_subscribers WHERE email = 'bob@example.test'")->fetchColumn() === 0, 'Unsubscribed address is deleted locally');
    check((int) $pdo->query("SELECT COUNT(*) FROM newsletter_removals WHERE email = 'bob@example.test'")->fetchColumn() === 1, 'A refused removal remains in the persistent retry queue');
    $campaignsBefore = count(request($mock . '/__state')['data']['campaigns']);
    request($mock . '/__state', ['failure' => ['path' => '/v3/contacts/lists/7/contacts/remove', 'status' => 400]]);
    $blocked = newsletter_send_campaign($pdo, 'Non inviare ai disiscritti', '', true, true);
    check(!$blocked['ok'] && count(request($mock . '/__state')['data']['campaigns']) === $campaignsBefore, 'A failed provider removal blocks campaign creation');
    check(newsletter_flush_removals($pdo, 7) === null, 'Queued provider removal can be retried successfully');
    $state = request($mock . '/__state')['data'];
    check(!in_array(7, $state['contacts']['bob@example.test']['listIds'], true), 'Unsubscribed address is removed from provider list after retry');

    newsletter_subscribe($pdo, 'returning@example.test');
    $returning = $pdo->query("SELECT * FROM newsletter_subscribers WHERE email = 'returning@example.test'")->fetch();
    newsletter_confirm($pdo, $returning['token']);
    request($mock . '/__state', ['failure' => ['path' => '/v3/contacts/lists/7/contacts/remove', 'status' => 500]]);
    newsletter_unsubscribe($pdo, $returning['token']);
    newsletter_subscribe($pdo, 'returning@example.test');
    $renewed = $pdo->query("SELECT * FROM newsletter_subscribers WHERE email = 'returning@example.test'")->fetch();
    check($returning['token'] !== $renewed['token'], 'Resubscription creates a fresh personal confirmation token');
    newsletter_confirm($pdo, $renewed['token']);
    check(newsletter_flush_removals($pdo, 7) === null, 'Old removal queue is reconciled after a fresh confirmation');
    $state = request($mock . '/__state')['data'];
    check(in_array(7, $state['contacts']['returning@example.test']['listIds'], true), 'Freshly confirmed returning subscriber stays on the provider list');
    newsletter_unsubscribe($pdo, $renewed['token']);

    newsletter_subscribe($pdo, 'pending@example.test');
    $empty = newsletter_send_campaign($pdo, 'Nessun confermato', '', true, true);
    check(!$empty['ok'], 'A pending subscriber never receives a campaign');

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
    check($subscribe['status'] === 200 && ($subscribe['data']['title'] ?? '') === 'Controlla la tua mail', 'Public endpoint accepts valid consent and CSRF');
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
    check($bot['status'] === 200 && (int) $pdo->query("SELECT COUNT(*) FROM newsletter_subscribers WHERE email = 'bot@example.test'")->fetchColumn() === 0, 'Honeypot submission sends no confirmation and creates no subscriber');
    check(request($app . '/newsletter-subscribe.php')['status'] === 405, 'Subscribe endpoint accepts only POST');
    $fallback = request($app . '/newsletter-subscribe.php', $post, $cookieJar, ['Accept: text/html', 'Origin: ' . $app], false);
    check($fallback['status'] === 303 && str_contains(request($app . '/newsletter.php', null, $cookieJar)['raw'], 'Controlla la tua mail'), 'Subscription works without JavaScript using redirect and result page');

    $carol = $pdo->query("SELECT * FROM newsletter_subscribers WHERE email = 'carol@example.test'")->fetch();
    $confirmPage = request($app . '/newsletter.php?confirm=' . $carol['token'], null, $cookieJar);
    check(str_contains($confirmPage['raw'], 'data-newsletter-autosubmit'), 'Confirmation page completes by itself in a real browser');
    // Con "no-referrer" i browser mandano "Origin: null" e il modulo della
    // pagina verrebbe rifiutato: succedeva davvero, curl non lo mostra.
    $policy = implode(' ', preg_grep('/^referrer-policy:/i', get_headers($app . '/newsletter.php?confirm=' . $carol['token']) ?: []));
    check(str_contains($policy, 'same-origin') && !str_contains($policy, 'no-referrer'), 'Confirmation page lets browsers declare where the form comes from');
    check($confirmPage['status'] === 200 && $pdo->query("SELECT status FROM newsletter_subscribers WHERE email = 'carol@example.test'")->fetchColumn() === 'pending', 'An email scanner GET does not confirm the subscriber');
    $confirm = request($app . '/newsletter.php', ['csrf_token' => inputValue($confirmPage['raw'], 'csrf_token'), 'action' => 'confirm', 'token' => $carol['token']], $cookieJar, ['Origin: ' . $app], false);
    check($confirm['status'] === 303 && $pdo->query("SELECT status FROM newsletter_subscribers WHERE email = 'carol@example.test'")->fetchColumn() === 'confirmed', 'Confirmation requires the explicit POST button');
    $unsubscribePage = request($app . '/newsletter.php?unsubscribe=' . $carol['token'], null, $cookieJar);
    check(!str_contains($unsubscribePage['raw'], 'data-newsletter-autosubmit'), 'Unsubscribing always needs a click');
    check($unsubscribePage['status'] === 200 && (int) $pdo->query("SELECT COUNT(*) FROM newsletter_subscribers WHERE email = 'carol@example.test'")->fetchColumn() === 1, 'An email scanner GET does not unsubscribe the customer');
    $unsubscribe = request($app . '/newsletter.php', ['csrf_token' => inputValue($unsubscribePage['raw'], 'csrf_token'), 'action' => 'unsubscribe', 'token' => $carol['token']], $cookieJar, ['Origin: ' . $app], false);
    check($unsubscribe['status'] === 303 && (int) $pdo->query("SELECT COUNT(*) FROM newsletter_subscribers WHERE email = 'carol@example.test'")->fetchColumn() === 0, 'Explicit unsubscribe button removes the subscriber');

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
    $recipientToken = $pdo->query("SELECT token FROM newsletter_subscribers WHERE email = 'admin-recipient@example.test'")->fetchColumn();
    newsletter_confirm($pdo, $recipientToken);
    $draft = [
        'csrf_token' => inputValue($adminPage['raw'], 'csrf_token'),
        'request_token' => inputValue($adminPage['raw'], 'request_token'),
        'subject' => 'Prova dal pannello admin', 'intro' => 'Invio locale di controllo',
        'with_offers' => '1', 'with_products' => '1', 'test_email' => 'owner@example.test',
    ];
    $live = request($app . '/admin/newsletter.php', ['action' => 'preview', 'subject' => 'Titolo dal vivo'] + $draft, $cookieJar, ['Origin: ' . $app, 'Accept: application/json'], false);
    check(str_contains((string) ($live['data']['html'] ?? ''), 'Titolo dal vivo') && ($live['data']['empty'] ?? null) === false, 'Preview follows what the admin writes');
    check(!str_contains($live['raw'], '987654') && !str_contains($adminPage['raw'], '987654'), 'Private purchase price never enters the preview');
    $export = request($app . '/admin/newsletter.php?export=1', null, $cookieJar);
    check(str_contains($export['raw'], 'admin-recipient@example.test;confermato;'), 'Admin can download the subscriber list');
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
