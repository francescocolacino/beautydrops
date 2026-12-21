<?php
/** Local-only Brevo stand-in used by newsletter-integration.php. Never sends mail. */
if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    exit;
}
$statePath = getenv('NEWSLETTER_MOCK_STATE');
if (!$statePath) {
    http_response_code(500);
    exit;
}
$state = is_file($statePath) ? json_decode(file_get_contents($statePath), true) : [];
$state = array_replace([
    'requests' => [], 'contacts' => [], 'campaigns' => [], 'messages' => [],
    'list' => null, 'nextCampaignId' => 100, 'failure' => null,
], is_array($state) ? $state : []);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$body = json_decode(file_get_contents('php://input'), true) ?? [];
$respond = static function (int $status, ?array $payload = null) use (&$state, $statePath): never {
    file_put_contents($statePath, json_encode($state), LOCK_EX);
    http_response_code($status);
    header('Content-Type: application/json');
    if ($payload !== null) {
        echo json_encode($payload);
    }
    exit;
};
if ($path === '/__state') {
    if ($method === 'POST') {
        $state = array_replace($state, $body);
    }
    $respond(200, $state);
}
if (($_SERVER['HTTP_API_KEY'] ?? '') !== 'newsletter-local-test-key') {
    $respond(401, ['code' => 'unauthorized', 'message' => 'Local test key required.']);
}
$state['requests'][] = ['method' => $method, 'path' => $path, 'body' => $body];
$failure = $state['failure'];
if (is_array($failure) && ($failure['path'] ?? '') === $path) {
    $state['failure'] = null;
    $respond((int) ($failure['status'] ?? 500), $failure['body'] ?? ['code' => 'test_error', 'message' => 'Simulated failure.']);
}
if ($method === 'POST' && $path === '/v3/smtp/email') {
    $state['messages'][] = $body;
    $respond(201, ['messageId' => '<local-only-' . count($state['messages']) . '@example.test>']);
}
if ($path === '/v3/contacts/folders' && $method === 'GET') {
    $respond(200, ['folders' => [['id' => 1, 'name' => 'Test']], 'count' => 1]);
}
if ($path === '/v3/contacts/folders' && $method === 'POST') {
    $respond(201, ['id' => 1]);
}
if ($path === '/v3/contacts/lists' && $method === 'GET') {
    $respond(200, ['lists' => $state['list'] ? [$state['list']] : [], 'count' => $state['list'] ? 1 : 0]);
}
if ($path === '/v3/contacts/lists' && $method === 'POST') {
    $state['list'] = ['id' => 7, 'name' => $body['name']];
    $respond(201, ['id' => 7]);
}
if ($path === '/v3/contacts/lists/7' && $method === 'GET') {
    $respond($state['list'] ? 200 : 404, $state['list'] ?? ['code' => 'document_not_found', 'message' => 'List missing.']);
}
if ($path === '/v3/contacts' && $method === 'POST') {
    $email = strtolower($body['email']);
    $state['contacts'][$email] = array_replace($state['contacts'][$email] ?? [
        'email' => $email, 'listIds' => [], 'listUnsubscribed' => [], 'emailBlacklisted' => false,
    ], $body);
    $respond(201, ['id' => count($state['contacts'])]);
}
if ($path === '/v3/contacts/lists/7/contacts' && $method === 'GET') {
    if (!$state['list']) {
        $respond(404, ['code' => 'document_not_found', 'message' => 'List missing.']);
    }
    $contacts = array_values(array_filter($state['contacts'], static fn ($contact) => in_array(7, $contact['listIds'] ?? [], true)));
    $respond(200, ['contacts' => array_slice($contacts, (int) ($_GET['offset'] ?? 0), (int) ($_GET['limit'] ?? 50)), 'count' => count($contacts)]);
}
if ($path === '/v3/contacts/lists/7/contacts/remove' && $method === 'POST') {
    $success = [];
    $failureEmails = [];
    foreach ($body['emails'] ?? [] as $email) {
        if (isset($state['contacts'][$email])) {
            $state['contacts'][$email]['listIds'] = array_values(array_diff($state['contacts'][$email]['listIds'], [7]));
            $success[] = $email;
        } else {
            $failureEmails[] = $email;
        }
    }
    $respond(201, ['contacts' => ['success' => $success, 'failure' => $failureEmails]]);
}
if ($method === 'GET' && preg_match('~^/v3/contacts/([^/]+)$~', $path, $match)) {
    $contact = $state['contacts'][strtolower(rawurldecode($match[1]))] ?? null;
    $respond($contact ? 200 : 404, $contact ?? ['code' => 'document_not_found', 'message' => 'Contact missing.']);
}
if ($method === 'POST' && $path === '/v3/emailCampaigns') {
    if (empty($body['recipients']['listIds']) || !str_contains($body['htmlContent'] ?? '', '{{ unsubscribe }}')) {
        $respond(400, ['code' => 'invalid_parameter', 'message' => 'Recipients and unsubscribe placeholder required.']);
    }
    $id = $state['nextCampaignId']++;
    $state['campaigns'][$id] = $body + ['id' => $id, 'status' => 'draft'];
    $respond(201, ['id' => $id]);
}
if ($method === 'POST' && preg_match('~^/v3/emailCampaigns/(\d+)/sendNow$~', $path, $match)) {
    $id = (int) $match[1];
    if (!isset($state['campaigns'][$id])) {
        $respond(404, ['code' => 'document_not_found', 'message' => 'Campaign missing.']);
    }
    $state['campaigns'][$id]['status'] = 'queued';
    $respond(204);
}
$respond(404, ['code' => 'mock_route_not_found', 'message' => $method . ' ' . $path]);
