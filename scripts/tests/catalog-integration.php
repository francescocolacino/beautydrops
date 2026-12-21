<?php
/**
 * Integration tests for offer expiry, the product finder (trova.php), link
 * previews, the anonymous statistics and brand-wide price changes. Same local database as
 * newsletter-integration.php, see the example there:
 *
 * php scripts/tests/catalog-integration.php
 *
 * Each run uses a temporary schema and drops only that schema on completion.
 */
require __DIR__ . '/helpers.php';

$testUrl = testDatabaseUrl();
$root = dirname(__DIR__, 2);
$schema = 'catalog_test_' . bin2hex(random_bytes(6));
$temporary = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $schema;
mkdir($temporary, 0700);
$pdo = null;
$exitCode = 1;

try {
    // Override inherited configuration before requiring any application code.
    putenv('DATABASE_URL=' . $testUrl);
    putenv('DB_SSLMODE=disable');
    putenv('PGOPTIONS=-csearch_path=' . $schema);
    putenv('BREVO_API_KEY');
    putenv('RAILWAY_PUBLIC_DOMAIN');
    putenv('SITE_URL=http://127.0.0.1:18080');
    require_once $root . '/includes/newsletter.php';
    require_once $root . '/includes/finder.php';
    require_once $root . '/includes/stats.php';

    $pdo = get_db();
    $pdo->exec('CREATE SCHEMA ' . $schema);
    $pdo->exec('SET search_path TO ' . $schema);
    $sql = file_get_contents($root . '/schema.sql');
    $pdo->exec($sql);

    // --- Dates ---------------------------------------------------------
    check(offer_end_from_day('2026-12-24')?->format(DATE_ATOM) === '2026-12-25T00:00:00+01:00', 'An offer ends at the midnight that closes its last day, Italian time');
    check(offer_end_from_day('2027-03-28')?->format(DATE_ATOM) === '2027-03-29T00:00:00+02:00', 'The clock change does not move the end of an offer');
    check(offer_end_from_day('2026-02-30') === null && offer_end_from_day('24/12/2026') === null && offer_end_from_day('') === null, 'Impossible dates are rejected');
    check(offer_last_day('2026-12-24 23:00:00+00')?->format('Y-m-d') === '2026-12-24' && offer_last_day(null) === null, 'The last day is read back from the stored moment');
    $at = fn(string $time) => new DateTimeImmutable($time, new DateTimeZone('Europe/Rome'));
    $end = '2026-12-24 23:00:00+00';
    check(offer_time_left($end, $at('2026-12-21 10:00')) === 'Ancora 3 giorni, fino al 24 dicembre', 'Time left is told in whole days');
    check(offer_time_left($end, $at('2026-12-23 23:59')) === 'Finisce domani, 24 dicembre', 'The day before says tomorrow');
    check(offer_time_left($end, $at('2026-12-24 00:00')) === 'Ultimo giorno: finisce a mezzanotte'
        && offer_time_left($end, $at('2026-12-24 23:59')) === 'Ultimo giorno: finisce a mezzanotte', 'The last day says it ends at midnight');
    check(offer_time_left($end, $at('2026-12-25 00:00')) === null && offer_time_left(null) === null, 'Nothing is shown after the end or without a date');

    // --- Fixtures ------------------------------------------------------
    $addProduct = $pdo->prepare(
        "INSERT INTO products(category, brand, name, product_type, price, purchase_price, description, image_path)
         VALUES (:category, :brand, :name, :type, :price, 987654.32, :description, :image) RETURNING id"
    );
    $product = function (string $brand, string $name, ?string $type, ?float $price, string $description = '', string $category = 'cosmetici', ?string $image = null) use ($addProduct): int {
        $addProduct->execute(['category' => $category, 'brand' => $brand, 'name' => $name, 'type' => $type, 'price' => $price, 'description' => $description, 'image' => $image]);
        return (int) $addProduct->fetchColumn();
    };
    $gloss = $product('Rhode', 'Peptide <b>gloss</b>', 'gloss', 9.90, 'Gloss lucido', 'cosmetici', '/assets/images/beautydrops-logo.png');
    $matte = $product('Huda Beauty', 'Liquid Matte', 'rossetto', 12.00);
    $balm = $product('Laneige', 'Lip Sleeping Mask', 'maschera', 14.00);
    $liner = $product('Huda Beauty', 'Lip Contour', 'matita_labbra', 6.00);
    $lipstick = $product('Dior', 'Addict Lip Glow', 'rossetto', 22.00);
    $noPrice = $product('Fenty Beauty', 'Gloss Bomb Heat', 'gloss', null);
    foreach (range(1, 6) as $i) {
        $product('Brand ' . $i, $i % 2 ? 'Hydrating cream ' . $i : 'Glow serum ' . $i, $i % 2 ? 'crema' : 'siero', 8.0 + 3 * $i);
    }
    $mascara = $product('Benefit', 'BADgal Mascara', 'mascara', 15.00);
    $headphones = $product('Sony', 'Cuffie gloss', null, 50.00, '', 'elettronica');

    $offer = function (string $name, int $productId, string $endsAt, bool $active = true) use ($pdo): int {
        $id = (int) $pdo->query('INSERT INTO offers(name, offer_price, active, ends_at) VALUES (' . $pdo->quote($name) . ', 5.00, ' . ($active ? 'TRUE' : 'FALSE') . ", $endsAt) RETURNING id")->fetchColumn();
        $pdo->exec("INSERT INTO offer_products(offer_id, product_id) VALUES ($id, $productId)");
        return $id;
    };
    $inThreeDays = shop_now()->modify('+3 days');
    $forever = $offer('Senza scadenza', $gloss, 'NULL');
    $running = $offer('Con scadenza', $matte, $pdo->quote(offer_end_from_day($inThreeDays->format('Y-m-d'))->format(DATE_ATOM)));
    $expired = $offer('Gia finita', $balm, "NOW() - INTERVAL '1 second'");
    $off = $offer('Spenta a mano', $liner, 'NULL', false);
    $pdo->exec($sql);
    check((int) $pdo->query('SELECT COUNT(*) FROM offers WHERE ends_at IS NOT NULL')->fetchColumn() === 2, 'Applying the schema again keeps the end dates');

    // --- Expired offers disappear everywhere ----------------------------
    $onIds = get_active_offer_product_ids($pdo);
    sort($onIds);
    check(array_map('intval', $onIds) === [$gloss, $matte], 'Only products in a running offer get the badge');
    $mail = newsletter_campaign_data($pdo, [$forever, $running, $expired, $off], []);
    check(array_column($mail['offers'], 'name') === ['Senza scadenza', 'Con scadenza'], 'An expired offer never enters the newsletter, even if it was ticked');
    $mailHtml = newsletter_campaign_html($mail, 'Titolo', '', 'brevo');
    check(substr_count($mailHtml, 'Fino al ' . italian_date($inThreeDays)) === 1, 'The email tells the last day only of offers that have one');
    $chat = json_encode(chatbot_answer($pdo, 'quali offerte avete?'), JSON_UNESCAPED_UNICODE);
    check(str_contains($chat, 'Con scadenza') && str_contains($chat, 'fino al ' . italian_date($inThreeDays)) && !str_contains($chat, 'Gia finita'), 'The chat lists running offers with their last day');
    check(!str_contains(json_encode(chatbot_answer($pdo, 'è in offerta?', $balm), JSON_UNESCAPED_UNICODE), 'Gia finita'), 'The chat does not mention an expired offer about its product');

    $app = server($root . '/router.php', $root, $temporary . '/app.log');
    $home = request($app . '/index.php');
    check($home['status'] === 200 && str_contains($home['raw'], 'Senza scadenza') && str_contains($home['raw'], 'Con scadenza')
        && !str_contains($home['raw'], 'Gia finita') && !str_contains($home['raw'], 'Spenta a mano'), 'Homepage shows only running offers');
    check(substr_count($home['raw'], 'Ancora 3 giorni') === 1, 'Homepage tells how long is left only where there is a date');
    $pdo->exec("UPDATE offers SET ends_at = NOW() + INTERVAL '2 seconds' WHERE id = $running");
    check(str_contains(request($app . '/index.php')['raw'], 'Con scadenza'), 'An offer is visible until its very end');
    sleep(3);
    check(!str_contains(request($app . '/index.php')['raw'], 'Con scadenza'), 'An offer switches itself off without anyone touching it');

    // --- Finder --------------------------------------------------------
    $catalog = finder_catalog($pdo);
    check(!str_contains(json_encode($catalog), '987654') && !isset($catalog[0]['purchase_price']), 'The finder never reads the private purchase price');
    check(!in_array($headphones, array_column($catalog, 'id')), 'The finder proposes only beauty products');
    $offerIds = get_active_offer_product_ids($pdo);
    $problems = [];
    $results = 0;
    $walk = function (array $input) use (&$walk, &$problems, &$results, $catalog, $offerIds): void {
        $run = finder_run($catalog, $input);
        $path = implode(' > ', $input);
        if ($run['question'] === null) {
            $results++;
            if ($run['pool'] === [] || count(finder_rank($run['pool'], $offerIds)) !== count($run['pool'])) {
                $problems[] = $path;
            }
            return;
        }
        foreach ($run['options'] as $value => $option) {
            $next = $input + [$run['question'] => (string) $value];
            if (count(finder_run($catalog, $next)['pool']) !== $option['count']) {
                $problems[] = "$path > $value (count)";
            }
            $walk($next);
        }
        if ($run['question'] !== 'zona') {
            $walk($input + [$run['question'] => FINDER_ANY]);
        }
    };
    $walk([]);
    check($results > 5 && $problems === [], "Every road through the questions ends with products ($results roads)" . implode('; ', $problems));
    $cheap = finder_run($catalog, ['zona' => 'labbra', 'cosa' => FINDER_ANY, 'effetto' => FINDER_ANY, 'budget' => '10']);
    $cheapIds = array_map('intval', array_column($cheap['pool'], 'id'));
    sort($cheapIds);
    check($cheapIds === [$gloss, $liner], 'The budget keeps only products within the price, never those without one');
    check((int) finder_rank($catalog, [$mascara])[0]['id'] === $mascara, 'Products on offer come first');
    $near = finder_near(finder_run($catalog, ['zona' => 'labbra', 'cosa' => 'matita']), $offerIds, 6);
    check(!in_array($liner, array_column($near, 'id')), 'Suggestions close to the answer never repeat the answer');

    $step = request($app . '/trova.php');
    check($step['status'] === 200 && str_contains($step['raw'], 'trova.php?zona=labbra') && !str_contains($step['raw'], 'zona=corpo'), 'First question shows only areas that have products');
    foreach (['zona=<script>alert(1)</script>', 'zona[]=labbra', 'zona=labbra&cosa=zzz&effetto[]=1', 'budget=10', 'zona=tutti'] as $query) {
        $page = request($app . '/trova.php?' . strtr($query, ['<' => '%3C', '>' => '%3E']));
        check($page['status'] === 200 && str_contains($page['raw'], 'finder-options') && !str_contains($page['raw'], 'alert(1)'), "Strange address falls back to a question: $query");
    }
    $answer = request($app . '/trova.php?zona=labbra&cosa=tutti&effetto=tutti&budget=10');
    check(str_contains($answer['raw'], '2 prodotti per te') && str_contains($answer['raw'], 'product.php?id=' . $gloss) && !str_contains($answer['raw'], '987654'), 'Results page shows the products found, without private prices');

    // --- Link previews ---------------------------------------------------
    $page = request($app . '/product.php?id=' . $gloss, null, null, ['Host: evil.example.test']);
    $tag = function (string $property) use ($page): string {
        preg_match('/<meta (?:property|name)="' . preg_quote($property, '/') . '" content="([^"]*)">/', $page['raw'], $match);
        return html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
    };
    check(str_contains($tag('og:title'), 'Rhode') && str_contains($tag('og:title'), '9,90'), 'A shared product link carries name and price');
    check(str_starts_with($tag('og:image'), 'http://127.0.0.1:18080/email-image.php?share=1&id=' . $gloss) && $tag('og:url') === 'http://127.0.0.1:18080/product.php?id=' . $gloss, 'Preview addresses use the configured site, never the Host sent by the visitor');
    check(!str_contains($page['raw'], '<b>gloss</b>') && !str_contains($page['raw'], '987654'), 'Product names are escaped in the preview');
    foreach (['share=1&id=' . $gloss => 'product', 'share=1' => 'logo'] as $query => $kind) {
        $size = getimagesizefromstring(request($app . '/email-image.php?' . $query)['raw']);
        check($size !== false && $size[0] === 1200 && $size[1] === 630 && $size['mime'] === 'image/jpeg', "Preview image of the $kind is a 1200x630 JPEG");
    }
    $pdo->exec("UPDATE products SET image_path = '/../schema.sql' WHERE id = $balm");
    check(request($app . '/email-image.php?share=1&id=' . $balm)['status'] === 404 && request($app . '/email-image.php?share=1&id=999')['status'] === 404, 'Preview images never expose other files');

    // --- Statistics --------------------------------------------------------
    $views = fn(int $id): int => (int) $pdo->query("SELECT COALESCE(SUM(views), 0) FROM product_views WHERE product_id = $id")->fetchColumn();
    $searches = fn(): array => $pdo->query('SELECT term, times FROM missed_searches ORDER BY term')->fetchAll(PDO::FETCH_KEY_PAIR);
    $visitor = ['User-Agent: Mozilla/5.0 (iPhone) Safari', 'Origin: ' . $app];
    $count = fn(array $body, array $headers) => request($app . '/conta.php', $body, null, $headers)['status'];
    check($count(['type' => 'view', 'id' => $gloss], $visitor) === 204 && $count(['type' => 'view', 'id' => $gloss], $visitor) === 204 && $views($gloss) === 2, 'Product views add up in one total per day');
    check($count(['type' => 'view', 'id' => $gloss], ['User-Agent: Googlebot/2.1', 'Origin: ' . $app]) === 204 && $views($gloss) === 2, 'Automatic visitors are not counted');
    check($count(['type' => 'view', 'id' => $gloss], ['User-Agent: Mozilla/5.0 Safari', 'Origin: https://unrelated.example.test']) === 403 && $views($gloss) === 2, 'Other sites cannot change the numbers');
    check($count(['type' => 'view', 'id' => 999999], $visitor) === 204 && $count(['type' => 'view', 'id' => 'x'], $visitor) === 400 && $count(['type' => 'search', 'term' => ['x']], $visitor) === 400, 'Unknown products and malformed counts are ignored');
    check(request($app . '/conta.php')['status'] === 405, 'Counting accepts only POST');
    foreach (['Kérastase!', 'kerastase', 'anna@example.test', '333 123 4567', 'ab', str_repeat('lungo ', 10)] as $term) {
        $count(['type' => 'search', 'term' => $term], $visitor);
    }
    check($searches() === ['kerastase' => 2], 'Missed searches are cleaned and grouped; emails, phone numbers and fragments are never saved');
    $columns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = '$schema' AND table_name IN ('product_views', 'missed_searches') ORDER BY column_name")->fetchAll(PDO::FETCH_COLUMN);
    check($columns === ['day', 'day', 'product_id', 'term', 'times', 'views'], 'Statistics hold only totals: no person, address or hour');
    $pdo->exec("INSERT INTO missed_searches(term, day, times) SELECT 'parola ' || i, " . STATS_TODAY_SQL . ", 1 FROM generate_series(1, " . (STATS_MAX_TERMS_PER_DAY - 1) . ') AS i');
    stats_count_missed_search($pdo, 'una di troppo');
    stats_count_missed_search($pdo, 'kerastase');
    check(!isset($searches()['una di troppo']) && $searches()['kerastase'] === 3, 'Different words per day are limited, known ones keep counting');
    $pdo->exec("DELETE FROM missed_searches WHERE term LIKE 'parola %'");
    $pdo->exec("INSERT INTO product_views(product_id, day, views) VALUES ($gloss, " . STATS_TODAY_SQL . " - 500, 7), ($matte, " . STATS_TODAY_SQL . ' - 10, 5)');
    $pdo->exec("INSERT INTO missed_searches(term, day, times) VALUES ('mascara', " . STATS_TODAY_SQL . ', 1)');
    check(array_column(stats_top_products($pdo, 30), 'views', 'id') == [$matte => 5, $gloss => 2] && array_column(stats_top_products($pdo, 7), 'views', 'id') == [$gloss => 2], 'Most viewed products follow the chosen period');
    check(array_column(stats_missed_searches($pdo, 30), 'in_catalog', 'term') === ['kerastase' => false, 'mascara' => true], 'The panel tells a missing product from one that is in the catalog today');

    // --- Admin -------------------------------------------------------------
    check(request($app . '/admin/stats.php')['status'] === 302, 'Statistics require login');
    $cookieJar = $temporary . '/cookies.txt';
    $pdo->prepare('INSERT INTO admins(email, password_hash) VALUES (:email, :password)')->execute([
        'email' => 'admin@example.test', 'password' => password_hash('Local-test-password-only', PASSWORD_DEFAULT),
    ]);
    $loginPage = request($app . '/admin/login.php', null, $cookieJar);
    $csrf = inputValue($loginPage['raw'], 'csrf_token');
    $login = request($app . '/admin/login.php', ['csrf_token' => $csrf, 'email' => 'admin@example.test', 'password' => 'Local-test-password-only'], $cookieJar, ['Origin: ' . $app], false);
    check($login['status'] === 302, 'Dummy admin can sign in to isolated test database');
    $statsPage = request($app . '/admin/stats.php?giorni=30', null, $cookieJar);
    check($statsPage['status'] === 200 && str_contains($statsPage['raw'], 'kerastase') && !str_contains($statsPage['raw'], '<b>gloss</b>'), 'Admin sees views and missed searches, escaped');
    check((int) $pdo->query('SELECT COUNT(*) FROM product_views WHERE day < ' . STATS_TODAY_SQL . ' - ' . STATS_KEEP_DAYS)->fetchColumn() === 0, 'Totals older than a year are forgotten');
    check(request($app . '/admin/stats.php?giorni[]=x', null, $cookieJar)['status'] === 200, 'A malformed period falls back to the default');
    request($app . '/conta.php', ['type' => 'view', 'id' => $mascara], $cookieJar, $visitor);
    check($views($mascara) === 0, 'The owner browsing the site is not counted');

    $save = function (int $id, string $name, string $lastDay, int $productId) use ($app, $cookieJar): array {
        $form = $app . '/admin/offer-form.php' . ($id > 0 ? '?id=' . $id : '');
        $page = request($form, null, $cookieJar);
        return request($form, [
            'csrf_token' => inputValue($page['raw'], 'csrf_token'), 'id' => $id, 'name' => $name, 'offer_price' => '5,00',
            'active' => '1', 'last_day' => $lastDay, 'product_ids' => [(string) $productId],
        ], $cookieJar, ['Origin: ' . $app], false);
    };
    $stored = fn(string $name) => $pdo->query('SELECT ends_at FROM offers WHERE name = ' . $pdo->quote($name))->fetchColumn();
    $today = shop_now()->format('Y-m-d');
    check($save(0, 'Vale oggi', $today, $mascara)['status'] === 302 && offer_last_day($stored('Vale oggi'))->format('Y-m-d') === $today, 'Admin can choose today as the last day');
    check(str_contains($save(0, 'Data passata', '2020-01-01', $mascara)['raw'], 'già passata') && $stored('Data passata') === false, 'A past date is refused with an explanation');
    check(str_contains($save(0, 'Data finta', '2026-02-30', $mascara)['raw'], 'non è valida') && $stored('Data finta') === false, 'An impossible date is refused');
    $pdo->exec("UPDATE offers SET ends_at = '2020-01-02 00:00:00+01' WHERE id = $expired");
    check($save($expired, 'Finita e rinominata', '2020-01-01', $balm)['status'] === 302, 'An expired offer can be edited keeping its date');
    $list = request($app . '/admin/offers.php', null, $cookieJar)['raw'];
    check(substr_count($list, '>Scaduta<') === 2 && str_contains($list, 'Cambia la data'), 'Admin sees which offers have expired and how to renew them');
    check($save($expired, 'Di nuovo attiva', '', $balm)['status'] === 302 && $stored('Di nuovo attiva') === null
        && str_contains(request($app . '/index.php')['raw'], 'Di nuovo attiva'), 'Clearing the date puts the offer back on the site');

    // --- Price changes for a whole brand (data/price-changes) --------------
    $rhodeOnRequest = $product('RHODE', 'Su richiesta', 'gloss', null);
    $pdo->exec("UPDATE products SET variant_prices = '{\"10ml\": 9.9, \"30ml\": 19.99}' WHERE id = $gloss");
    $prices = fn(): array => $pdo->query('SELECT id, price, variant_prices, purchase_price FROM products ORDER BY id')->fetchAll(PDO::FETCH_UNIQUE);
    $before = $prices();
    $changePrices = function () use ($root): int {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/seed-price-changes.php') . ' 2>&1', $output, $code);
        return $code;
    };
    check($changePrices() === 0, 'Price changes are applied at startup');
    $after = $prices();
    check($after[$gloss]['price'] === '10.90' && json_decode($after[$gloss]['variant_prices'], true) == ['10ml' => 10.9, '30ml' => 20.99], 'Every price of the brand goes up, options included');
    check($after[$rhodeOnRequest]['price'] === null && array_column($after, 'purchase_price') === array_column($before, 'purchase_price'), 'Prices on request and private purchase prices stay as they were');
    unset($before[$gloss], $after[$gloss]);
    check($before === $after, 'Other brands keep their prices');
    check($changePrices() === 0 && $prices()[$gloss]['price'] === '10.90', 'Restarting the site never raises prices twice');

    $log = (string) file_get_contents($temporary . '/app.log');
    check(preg_match('/PHP (?:Warning|Notice|Deprecated|Fatal|Parse)/', $log) !== 1, 'No PHP warnings while serving these pages');

    echo "\nPASS: $checks integration checks.\n";
    $exitCode = 0;
} catch (Throwable $error) {
    fwrite(STDERR, "\nFAIL: " . $error->getMessage() . "\n");
    fwrite(STDERR, "Local diagnostic files: $temporary\n");
} finally {
    stopServers();
    if ($pdo !== null) {
        $pdo->exec('SET search_path TO public');
        $pdo->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
    }
    if ($exitCode === 0) {
        foreach (glob($temporary . '/*') as $file) {
            unlink($file);
        }
        rmdir($temporary);
    }
}
exit($exitCode);
