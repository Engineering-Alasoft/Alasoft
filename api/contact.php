<?php
// Alasoft enquiry endpoint for plain PHP hosting (cPanel, Apache, Nginx + PHP-FPM).
// Receives the contact form, validates it, blocks spam and duplicates, and emails
// support@alasoft.co. Settings come from environment variables or api/config.php.
//
// Delivery: Resend (RESEND_API_KEY) when set, otherwise PHP mail().
// Test modes: EMAIL_TRANSPORT=file (writes to EMAIL_OUTBOX_FILE), EMAIL_TRANSPORT=fail.

declare(strict_types=1);

const MIN_FILL_MS = 2500;
const RATE_WINDOW = 600;      // seconds
const RATE_MAX = 5;           // enquiries per address per window
const KEY_TTL = 900;          // seconds an idempotency key is remembered
const FAIL_MESSAGE = "We couldn't send your enquiry just now. Please try again in a minute, or email support@alasoft.co.";
const SERVICES = [
    'general-enquiry' => 'General enquiry',
    'web-development' => 'Web development',
    'app-development' => 'App development',
    'digital-marketing' => 'Digital marketing',
    'customer-support' => 'Customer support',
];
const OFFICES = [
    'dubai' => 'Dubai, UAE',
    'pakistan' => 'Pakistan',
    'indonesia' => 'Indonesia',
    'azerbaijan' => 'Azerbaijan',
    'ae' => 'United Arab Emirates',
];
const MESSAGES = [
    'name' => 'Enter your name',
    'nameLong' => 'Use 100 characters or fewer',
    'email' => 'Enter a work email, like name@company.com',
    'service' => "Choose a service, or General enquiry if you're unsure",
    'details' => 'Tell us a little about your project (at least 10 characters)',
    'detailsLong' => 'Keep your message under 5000 characters',
    'detailsLinks' => 'Please remove some of the links and send again',
];

$fileConfig = is_file(__DIR__ . '/config.php') ? (array) (include __DIR__ . '/config.php') : [];
function setting(string $key, string $default = ''): string {
    global $fileConfig;
    $env = getenv($key);
    if ($env !== false && $env !== '') return $env;
    return isset($fileConfig[$key]) && $fileConfig[$key] !== '' ? (string) $fileConfig[$key] : $default;
}

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

function reply_json(int $status, array $body, array $headers = []): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    foreach ($headers as $k => $v) header("$k: $v");
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function reply_html(int $status, string $title, string $body): void {
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . h($title) . ' | Alasoft</title>'
        . '<link rel="icon" href="../favicon.svg" type="image/svg+xml">'
        . '<link rel="stylesheet" href="../css/styles.css">'
        . '<style>body{background:#F8F7F4;color:#0A1628} .php-reply{max-width:640px;margin:10vh auto;padding:0 20px 48px;line-height:1.6} .php-reply h1{font-size:clamp(28px,4vw,40px);line-height:1.2;margin:0 0 16px} .php-reply a{color:#08797A} .php-reply ul{padding-left:20px}</style></head>'
        . '<body><main class="php-reply"><h1>' . h($title) . '</h1>' . $body . '</main></body></html>';
    exit;
}

function reply_result(int $status, array $json, string $title, string $html, array $headers = []): void {
    global $isForm;
    if (!empty($isForm)) reply_html($status, $title, $html);
    reply_json($status, $json, $headers);
}

function store_dir(): string {
    $dir = setting('CONTACT_STORE_DIR', sys_get_temp_dir() . '/alasoft-contact');
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    return $dir;
}

/** Read-modify-write a small JSON file under an exclusive lock. */
function with_store(string $name, callable $fn) {
    $fp = fopen(store_dir() . '/' . $name . '.json', 'c+');
    if (!$fp) return $fn([])[1];
    flock($fp, LOCK_EX);
    $data = json_decode(stream_get_contents($fp) ?: '[]', true) ?: [];
    [$data, $result] = $fn($data);
    ftruncate($fp, 0); rewind($fp);
    fwrite($fp, json_encode($data));
    flock($fp, LOCK_UN); fclose($fp);
    return $result;
}

// ---------- request ----------
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') { http_response_code(204); header('Allow: POST, OPTIONS'); exit; }
if ($method !== 'POST') {
    header('Allow: POST, OPTIONS');
    reply_html(405, 'Send the form from the contact page', '<p>This address only receives the enquiry form.</p><p><a href="../contact.html">Go to the contact page</a></p>');
}

$type = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
$isForm = false;
if (str_contains($type, 'application/json')) {
    $data = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($data)) reply_json(400, ['ok' => false, 'message' => 'Send the form as JSON or form data.']);
} elseif ($type === '' || str_contains($type, 'application/x-www-form-urlencoded') || str_contains($type, 'multipart/form-data')) {
    $data = $_POST; $isForm = true;
} else {
    reply_json(400, ['ok' => false, 'message' => 'Send the form as JSON or form data.']);
}
$str = fn($k) => is_scalar($data[$k] ?? null) ? (string) $data[$k] : '';

// Honeypot: pretend success so bots learn nothing.
if (trim($str('company_website')) !== '') {
    reply_result(200, ['ok' => true, 'enquiry' => null, 'dropped' => true], 'Thanks, your enquiry is in', '<p><a href="../index.html">Back to alasoft.co</a></p>');
}

// Normalise and validate (same rules and messages as the browser).
$enq = [
    'name' => trim(preg_replace('/\s+/u', ' ', $str('name'))),
    'email' => strtolower(trim($str('email'))),
    'service' => trim($str('service')),
    'details' => trim(str_replace("\r\n", "\n", $str('details'))),
    // Optional: the office page the visitor came from (location pages add it).
    'office' => isset(OFFICES[trim($str('office'))]) ? trim($str('office')) : '',
];
$errors = [];
$len = fn($s) => function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
if ($len($enq['name']) < 2) $errors['name'] = MESSAGES['name'];
elseif ($len($enq['name']) > 100) $errors['name'] = MESSAGES['nameLong'];
if ($enq['email'] === '' || $len($enq['email']) > 254 || !preg_match('/^[^\s@<>()\[\]\\\\,;:"]+@[^\s@<>()\[\]\\\\,;:"]+\.[^\s@<>()\[\]\\\\,;:"]{2,}$/u', $enq['email'])) $errors['email'] = MESSAGES['email'];
if (!isset(SERVICES[$enq['service']])) $errors['service'] = MESSAGES['service'];
if ($len($enq['details']) < 10) $errors['details'] = MESSAGES['details'];
elseif ($len($enq['details']) > 5000) $errors['details'] = MESSAGES['detailsLong'];
elseif (preg_match_all('#https?://#i', $enq['details']) > 5) $errors['details'] = MESSAGES['detailsLinks'];

if ($errors) {
    $items = '';
    foreach (['name', 'email', 'service', 'details'] as $f) if (isset($errors[$f])) $items .= '<li>' . h($errors[$f]) . '</li>';
    reply_result(
        400,
        ['ok' => false, 'errors' => $errors],
        'Please check your enquiry',
        "<ul>$items</ul><p>Go back to the form, fix these fields and send again. Your details are still there.</p><p><a href=\"../contact.html#enquiry\">Back to the form</a></p>"
    );
}

$nowMs = (int) floor(microtime(true) * 1000);
$started = (float) $str('started_at');
if ($started > 0 && $nowMs - $started < MIN_FILL_MS) {
    reply_result(
        400,
        ['ok' => false, 'message' => 'That was very quick. Please check your details and send again.'],
        'Please check your enquiry',
        '<p>That was very quick. Please check your details and send again.</p><p><a href="../contact.html#enquiry">Back to the form</a></p>'
    );
}

// Rate limit per visitor address.
$ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$limited = with_store('rate', function ($d) use ($ip) {
    $now = time();
    foreach ($d as $k => $list) { $d[$k] = array_values(array_filter($list, fn($t) => $now - $t < RATE_WINDOW)); if (!$d[$k]) unset($d[$k]); }
    $d[$ip][] = $now;
    return [$d, count($d[$ip]) > RATE_MAX];
});
if ($limited) {
    if (!empty($isForm)) header('Retry-After: 600');
    reply_result(
        429,
        ['ok' => false, 'message' => 'Too many enquiries from this connection. Please wait a few minutes, or email support@alasoft.co.'],
        'Please wait a few minutes',
        '<p>Too many enquiries from this connection. Please wait a few minutes, or email <a href="mailto:support@alasoft.co">support@alasoft.co</a>.</p><p><a href="../contact.html#enquiry">Back to the form</a></p>',
        ['Retry-After' => '600']
    );
}

// Duplicate protection: one send per idempotency key.
$key = substr($str('idempotency_key'), 0, 80);
if ($key !== '') {
    $prior = with_store('keys', function ($d) use ($key) {
        $now = time();
        foreach ($d as $k => $v) if ($now - $v['at'] > KEY_TTL) unset($d[$k]);
        if (isset($d[$key])) return [$d, $d[$key]];
        $d[$key] = ['status' => 'sending', 'at' => $now];
        return [$d, null];
    });
    if ($prior) {
        if ($prior['status'] === 'sent') {
            $priorBody = is_array($prior['body'] ?? null) ? $prior['body'] : [];
            $priorEnq = is_array($priorBody['enquiry'] ?? null) ? $priorBody['enquiry'] : [];
            reply_result(
                200,
                $priorBody,
                'Thanks, your enquiry is in',
                '<p>We already received this enquiry.</p><p><strong>Service:</strong> ' . h((string) ($priorEnq['serviceLabel'] ?? '')) . '<br><strong>Work email:</strong> ' . h((string) ($priorEnq['email'] ?? '')) . '</p><p><a href="../contact.html">Back to the contact page</a></p>'
            );
        }
        reply_result(
            409,
            ['ok' => false, 'message' => 'This enquiry is already being sent. Please wait a moment.'],
            'This enquiry is already being sent',
            '<p>Please wait a moment, then check your inbox or send again if needed.</p><p><a href="../contact.html#enquiry">Back to the form</a></p>'
        );
    }
}

// ---------- message ----------
$label = SERVICES[$enq['service']];
$id = 'ALS-' . strtoupper(base_convert((string) $nowMs, 10, 36)) . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
$at = gmdate('Y-m-d\TH:i:s\Z');
$page = $str('page') ?: 'alasoft.co/contact';
$to = setting('CONTACT_TO', 'support@alasoft.co');
$from = setting('CONTACT_FROM', 'Alasoft website <website@alasoft.co>');
$office = $enq['office'] !== '' ? OFFICES[$enq['office']] : '';
$subject = "New enquiry: $label from {$enq['name']}" . ($office !== '' ? " ($office)" : '');
$text = "Name: {$enq['name']}\nWork email: {$enq['email']}\nService: $label\n" . ($office !== '' ? "Office: $office\n" : '') . "\nProject details:\n{$enq['details']}\n\nSent from $page at $at\nReference: $id";
$html = '<!doctype html><html><body style="font-family:Arial,sans-serif;color:#0A1628">'
    . '<h2 style="margin:0 0 12px">New enquiry: ' . h($label) . '</h2><table cellpadding="6" style="border-collapse:collapse">'
    . '<tr><td><strong>Name</strong></td><td>' . h($enq['name']) . '</td></tr>'
    . '<tr><td><strong>Work email</strong></td><td><a href="mailto:' . h($enq['email']) . '">' . h($enq['email']) . '</a></td></tr>'
    . '<tr><td><strong>Service</strong></td><td>' . h($label) . '</td></tr>'
    . ($office !== '' ? '<tr><td><strong>Office</strong></td><td>' . h($office) . '</td></tr>' : '') . '</table>'
    . '<h3 style="margin:16px 0 6px">Project details</h3><p style="white-space:pre-wrap;margin:0">' . h($enq['details']) . '</p>'
    . '<p style="color:#5B6170;font-size:12px;margin-top:20px">Sent from ' . h($page) . ' at ' . h($at) . ' · Reference ' . h($id) . '</p></body></html>';
$message = ['id' => $id, 'to' => $to, 'from' => $from, 'replyTo' => $enq['email'], 'subject' => $subject, 'text' => $text, 'html' => $html];

function send_message(array $m): void {
    $mode = strtolower(setting('EMAIL_TRANSPORT', ''));
    if ($mode === 'fail') throw new RuntimeException('Simulated provider outage');
    if ($mode === 'file') {
        $file = setting('EMAIL_OUTBOX_FILE', store_dir() . '/outbox.jsonl');
        if (file_put_contents($file, json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX) === false) throw new RuntimeException('Could not write outbox');
        return;
    }
    $apiKey = setting('RESEND_API_KEY');
    if ($mode === 'resend' || ($mode === '' && $apiKey !== '')) {
        if ($apiKey === '') throw new RuntimeException('RESEND_API_KEY is not set');
        $ch = curl_init(setting('RESEND_API_URL', 'https://api.resend.com/emails'));
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode([
                'from' => $m['from'], 'to' => [$m['to']], 'reply_to' => $m['replyTo'], 'subject' => $m['subject'],
                'text' => $m['text'], 'html' => $m['html'], 'headers' => ['X-Entity-Ref-ID' => $m['id']],
            ]),
        ]);
        $res = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($res === false || $code < 200 || $code >= 300) throw new RuntimeException("Resend returned $code");
        return;
    }
    // Fallback: the host's own mail server (cPanel mail()).
    $boundary = 'b' . bin2hex(random_bytes(8));
    $headers = "From: {$m['from']}\r\nReply-To: {$m['replyTo']}\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"$boundary\"\r\nX-Entity-Ref-ID: {$m['id']}";
    $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n{$m['text']}\r\n--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n{$m['html']}\r\n--$boundary--";
    $subject = '=?UTF-8?B?' . base64_encode($m['subject']) . '?=';
    $envelope = 'website@alasoft.co';
    if (preg_match('/<([^>]+)>/', $m['from'], $fromMatch)) $envelope = $fromMatch[1];
    elseif (filter_var($m['from'], FILTER_VALIDATE_EMAIL)) $envelope = $m['from'];
    if (!mail($m['to'], $subject, $body, $headers, '-f' . $envelope)) throw new RuntimeException('mail() failed');
}

try {
    send_message($message);
} catch (Throwable $e) {
    error_log('[alasoft contact] send failed: ' . $e->getMessage());
    if ($key !== '') with_store('keys', function ($d) use ($key) { unset($d[$key]); return [$d, null]; });
    reply_result(
        502,
        ['ok' => false, 'message' => FAIL_MESSAGE],
        "We couldn't send your enquiry",
        '<p>' . h(FAIL_MESSAGE) . '</p><p><a href="../contact.html#enquiry">Back to the form</a></p>'
    );
}

$body = ['ok' => true, 'id' => $id, 'enquiry' => [
    'name' => $enq['name'], 'email' => $enq['email'], 'service' => $enq['service'], 'serviceLabel' => $label, 'details' => $enq['details'],
]];
if ($key !== '') with_store('keys', function ($d) use ($key, $body) { $d[$key] = ['status' => 'sent', 'at' => time(), 'body' => $body]; return [$d, null]; });
reply_result(
    200,
    $body,
    "Thanks, {$enq['name']}. Your enquiry is in.",
    '<p>We\'ll reply from support@alasoft.co with next steps.</p>'
    . '<p><strong>Service:</strong> ' . h($label) . '<br><strong>Work email:</strong> ' . h($enq['email']) . '<br><strong>Reference:</strong> ' . h($id) . '</p>'
    . '<p><a href="../contact.html">Send another enquiry</a> · <a href="../index.html">Back to alasoft.co</a></p>'
);
