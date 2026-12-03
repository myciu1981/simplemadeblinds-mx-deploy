<?php
/**
 * Project quotation form: POST /api/leads (.htaccess rewrites it to this file).
 * JSON in, 2xx out.
 *
 * Each lead is appended to ~/smb-leads.jsonl (outside public_html) BEFORE any
 * email is attempted, so a lead is never lost to a mail failure.
 *
 * The Resend key lives in ~/smb-config.php, outside the document root: a file
 * in the docroot would be overwritten by every deploy and leak into the repo.
 *   <?php return ['resend_api_key' => 're_...'];
 * Without the key, the owner notification falls back to local mail(): info@
 * is a mailbox on this same server, so local delivery works. The customer
 * auto-reply is sent only through Resend, because the domain's SPF points at
 * Amazon SES and mail() to outside addresses would land in spam.
 *
 * Review copy: when a file named PREVIEW sits in the document root (written by
 * `node script/build-site.mjs --preview`), submissions are tests. They go to
 * ~/smb-leads-preview.jsonl, the owner e-mail subject starts with [PRUEBA] and
 * no auto-reply is sent.
 *
 * Syntax deliberately stays within PHP 7.4 so it does not depend on the
 * version set in MultiPHP Manager.
 */

declare(strict_types=1);

const SITE          = 'simplemadeblinds.mx';
const CONTACT_EMAIL = 'info@simplemadeblinds.mx';
const SENDER        = 'noreply@simplemadeblinds.mx';
const CONTACT_NAME  = 'Erick Escamilla';

// 5 submissions per IP per 10 minutes.
const RATE_LIMIT  = 5;
const RATE_WINDOW = 600;

header('Content-Type: application/json; charset=utf-8');

function respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

/** The account's home directory: /home/<account>, derived from this file's path. */
function privateDir(): string
{
    if (preg_match('#^(/home/[^/]+)/#', __DIR__, $m)) {
        return $m[1];
    }
    return dirname(__DIR__, 3);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, ['message' => 'Method not allowed']);
}

function rateLimited(string $ip): bool
{
    $file = sys_get_temp_dir() . '/smb-leads-' . sha1($ip) . '.txt';
    $now = time();
    $hits = [];

    if (is_readable($file)) {
        foreach (explode("\n", trim((string) file_get_contents($file))) as $line) {
            $t = (int) $line;
            if ($t > $now - RATE_WINDOW) {
                $hits[] = $t;
            }
        }
    }

    if (count($hits) >= RATE_LIMIT) {
        return true;
    }

    $hits[] = $now;
    @file_put_contents($file, implode("\n", $hits), LOCK_EX);

    return false;
}

/** Trims, strips control characters (header injection) and caps length. */
function field($value, int $max): string
{
    if (!is_string($value)) {
        return '';
    }
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $value);

    return mb_substr(trim((string) $value), 0, $max);
}

/** A value from a fixed list, or '' when it is not on the list. */
function choice($value, array $allowed): string
{
    return is_string($value) && isset($allowed[$value]) ? $value : '';
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function sendViaResend(string $key, array $payload): array
{
    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $key,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);

    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        return [false, 'curl: ' . $err];
    }
    if ($code < 200 || $code >= 300) {
        return [false, 'resend ' . $code . ': ' . (string) $body];
    }

    return [true, ''];
}

function sendViaMail(string $to, string $subject, string $html, string $replyTo): bool
{
    $headers = [
        'From: SMB Mexico <' . SENDER . '>',
        'Reply-To: ' . $replyTo,
        'MIME-Version: 1.0',
        'Content-Type: text/html; charset=UTF-8',
    ];

    return mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $html, implode("\r\n", $headers));
}

// ── Labels (Polish: the owner notification is read by the owner) ───────────

$roleLabels = [
    'developer'  => 'Deweloper',
    'architect'  => 'Architekt / biuro projektowe',
    'hotel'      => 'Hotel',
    'windows'    => 'Firma okienna',
    'distributor' => 'Dystrybutor',
    'installer'  => 'Ekipa montażowa',
    'contractor' => 'Firma budowlana / wykonawca',
    'homeowner'  => 'Osoba prywatna',
    'other'      => 'Inne',
    // Value sent by the form before November 2026.
    'otro'        => 'Inne',
];
$projectLabels = [
    'vertical'   => 'Budynek wielorodzinny',
    'horizontal' => 'Domy / osiedle',
    'hotel'      => 'Hotel',
    'commercial' => 'Biura / komercyjny',
    'renovation' => 'Modernizacja',
    // Values sent by the form before November 2026.
    'residential' => 'Residential',
    'hospitality' => 'Hospitality',
];
$productLabels = [
    'seguridad'   => 'Rolety zewnętrzne W-RZ',
    'venecianas'  => 'Żaluzje fasadowe W-ŻF',
    'screen'      => 'Rolety screen W-RS',
    'mosquiteros' => 'Moskitiery W-M',
    'pergola'     => 'Pergola ARZ',
    'garage'      => 'Brama garażowa',
];
$openingsLabels = [
    '1-10'    => '1-10',
    '11-50'   => '11-50',
    '51-200'  => '51-200',
    '200+'    => 'ponad 200',
    'unknown' => 'jeszcze nie wiadomo',
];
$timelineLabels = [
    '0-3'  => 'do 3 miesięcy',
    '3-6'  => '3-6 miesięcy',
    '6-12' => '6-12 miesięcy',
    '12+'  => 'ponad rok',
];

// ── Input ──────────────────────────────────────────────────────────────────

$data = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($data)) {
    respond(400, ['message' => 'Validation error']);
}

// Honeypot filled → bot. Pretend success so it does not retry.
if (!empty($data['website'])) {
    respond(201, ['ok' => true]);
}

$products = [];
if (isset($data['products']) && is_array($data['products'])) {
    foreach ($data['products'] as $p) {
        if (is_string($p) && isset($productLabels[$p]) && !in_array($p, $products, true)) {
            $products[] = $p;
        }
    }
}

$lead = [
    'name'        => field($data['name'] ?? null, 200),
    'company'     => field($data['company'] ?? null, 200),
    'role'        => choice($data['role'] ?? null, $roleLabels),
    'email'       => field($data['email'] ?? null, 200),
    'phone'       => field($data['phone'] ?? null, 40),
    'city'        => field($data['city'] ?? null, 120),
    'projectType' => choice($data['projectType'] ?? null, $projectLabels),
    'products'    => $products,
    'openings'    => choice($data['openings'] ?? null, $openingsLabels),
    'timeline'    => choice($data['timeline'] ?? null, $timelineLabels),
    'message'     => field($data['message'] ?? null, 5000),
    'consent'     => ($data['consent'] ?? false) === true,
    'language'    => field($data['language'] ?? null, 2),
];
if (!in_array($lead['language'], ['es', 'pl', 'en'], true)) {
    $lead['language'] = 'es';
}

$homeowner = $lead['role'] === 'homeowner';

// A private person has no company; everyone else must name one.
if (
    $lead['name'] === ''
    || $lead['role'] === ''
    || $lead['city'] === ''
    || (!$homeowner && $lead['company'] === '')
    || !$lead['consent']
    || !filter_var($lead['email'], FILTER_VALIDATE_EMAIL)
) {
    respond(400, ['message' => 'Validation error']);
}

$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
if (rateLimited($ip)) {
    respond(429, ['message' => 'Too many requests']);
}

// ── Record first ───────────────────────────────────────────────────────────

$home = privateDir();
$preview = is_file(dirname(__DIR__) . '/PREVIEW');
$record = ['createdAt' => date('c')] + $lead + ['ip' => $ip];
@file_put_contents(
    $home . ($preview ? '/smb-leads-preview.jsonl' : '/smb-leads.jsonl'),
    json_encode($record, JSON_UNESCAPED_UNICODE) . "\n",
    FILE_APPEND | LOCK_EX
);

// ── Owner notification ─────────────────────────────────────────────────────

$row = static function (string $label, string $value): string {
    return '<tr><td style="padding:10px 0;border-bottom:1px solid #DDDFE3;color:#697080;width:160px;vertical-align:top;">' . $label
        . '</td><td style="padding:10px 0;border-bottom:1px solid #DDDFE3;color:#21242C;">' . $value . '</td></tr>';
};

$productNames = [];
foreach ($lead['products'] as $p) {
    $productNames[] = $productLabels[$p];
}

$rows = $row('Imię i nazwisko', h($lead['name']))
    . $row('Firma', h($lead['company'] !== '' ? $lead['company'] : '—'))
    . $row('Działalność', h($roleLabels[$lead['role']]))
    . $row('Miasto i stan', h($lead['city']))
    . $row('Email', '<a href="mailto:' . h($lead['email']) . '" style="color:#1A355C;">' . h($lead['email']) . '</a>')
    . $row('Telefon', h($lead['phone'] !== '' ? $lead['phone'] : '—'))
    . ($lead['projectType'] !== '' ? $row('Rodzaj projektu', h($projectLabels[$lead['projectType']])) : '')
    . ($productNames ? $row('Produkty', h(implode(', ', $productNames))) : '')
    . ($lead['openings'] !== '' ? $row('Liczba otworów', h($openingsLabels[$lead['openings']])) : '')
    . ($lead['timeline'] !== '' ? $row('Termin budowy', h($timelineLabels[$lead['timeline']])) : '')
    . ($lead['message'] !== '' ? $row('Wiadomość', nl2br(h($lead['message']))) : '')
    . $row('Aviso de privacidad', 'zaakceptowane')
    . $row('Język', strtoupper($lead['language']));

$heading = $homeowner ? 'Zapytanie od osoby prywatnej (lista oczekujących na montera)' : 'Nowe zapytanie o wycenę projektu';

$ownerHtml = '<div style="font-family:\'Segoe UI\',Arial,sans-serif;max-width:600px;margin:0 auto;background:#ffffff;">'
    . '<div style="background:#1A355C;padding:24px 32px;"><h1 style="color:#ffffff;margin:0;font-size:20px;font-weight:400;">Simple Made Blinds Mexico</h1></div>'
    . '<div style="padding:32px;"><h2 style="color:#1A355C;font-size:18px;margin:0 0 24px;">' . $heading . '</h2>'
    . '<table style="width:100%;border-collapse:collapse;">' . $rows . '</table>'
    . '<p style="margin-top:24px;font-size:13px;color:#697080;">Wiadomość wysłana automatycznie z formularza na stronie ' . SITE
    . ($preview ? ' (KOPIA TESTOWA)' : '') . '</p>'
    . '</div></div>';

$from = $lead['company'] !== '' ? $lead['name'] . ' (' . $lead['company'] . ')' : $lead['name'];
$ownerSubject = ($preview ? '[PRUEBA] ' : '')
    . ($homeowner ? 'Osoba prywatna: ' : 'Zapytanie o wycenę: ') . $from . ', ' . $lead['city'];

$config = @include $home . '/smb-config.php';
$apiKey = is_array($config) && isset($config['resend_api_key']) ? (string) $config['resend_api_key'] : '';

$sent = false;
$problem = 'no resend key';
if ($apiKey !== '') {
    // Reply-To is the customer, so answering the notification writes to them.
    list($sent, $problem) = sendViaResend($apiKey, [
        'from'     => 'SMB Mexico <' . SENDER . '>',
        'to'       => [CONTACT_EMAIL],
        'reply_to' => [$lead['email']],
        'subject'  => $ownerSubject,
        'html'     => $ownerHtml,
    ]);
}
// A Resend failure is otherwise invisible when the mail() fallback succeeds,
// and without Resend customers get no auto-reply - so it is always logged.
function logResendProblem(string $home, string $what, string $problem): void
{
    @file_put_contents(
        $home . '/smb-resend-errors.log',
        date('c') . "\t" . $what . "\t" . $problem . "\n",
        FILE_APPEND | LOCK_EX
    );
}

if ($apiKey !== '' && !$sent) {
    logResendProblem($home, 'owner', $problem);
}

if (!$sent && sendViaMail(CONTACT_EMAIL, $ownerSubject, $ownerHtml, $lead['email'])) {
    $sent = true;
}

if (!$sent) {
    @file_put_contents(
        $home . '/smb-leads-failed.log',
        date('c') . "\t" . $problem . "\t" . json_encode($lead, JSON_UNESCAPED_UNICODE) . "\n",
        FILE_APPEND | LOCK_EX
    );
    // The lead is already recorded; the visitor still sees an error so they
    // use WhatsApp or email instead of assuming it went through.
    respond(500, ['message' => 'Internal server error']);
}

// ── Customer auto-reply (Resend only; its failure must not fail the lead) ──

if ($apiKey !== '' && !$preview) {
    $content = [
        'es' => [
            'subject'   => 'Recibimos su solicitud',
            'greeting'  => 'Hola %s:',
            'body'      => 'Recibimos su solicitud de cotización. Le responderá ' . CONTACT_NAME . ' por correo o por WhatsApp. Si ya tiene planos o medidas de los vanos, puede enviarlos en respuesta a este correo.',
            'homeowner' => 'Recibimos sus datos. Vendemos a través de arquitectos e instaladores; le avisaremos cuando haya un instalador asociado en su zona.',
            'sub'       => 'Para cualquier duda, escríbanos a',
            'tagline'   => 'Sistemas exteriores para proyectos de construcción',
        ],
        'pl' => [
            'subject'   => 'Otrzymaliśmy zapytanie',
            'greeting'  => 'Dzień dobry %s,',
            'body'      => 'Otrzymaliśmy zapytanie o wycenę. Odpowie ' . CONTACT_NAME . ', e-mailem lub przez WhatsApp. Jeśli mają Państwo rysunki lub wymiary otworów, można je przesłać w odpowiedzi na tę wiadomość.',
            'homeowner' => 'Otrzymaliśmy Państwa dane. Sprzedajemy przez architektów i monterów; damy znać, gdy w okolicy pojawi się współpracujący monter.',
            'sub'       => 'W razie pytań prosimy o kontakt:',
            'tagline'   => 'Systemy zewnętrzne dla inwestycji budowlanych',
        ],
        'en' => [
            'subject'   => 'We have received your request',
            'greeting'  => 'Hello %s,',
            'body'      => 'We have received your quotation request. ' . CONTACT_NAME . ' will answer you by e-mail or WhatsApp. If you already have drawings or opening sizes, you can send them in reply to this message.',
            'homeowner' => 'We have received your details. We sell through architects and installers; we will let you know when there is a partner installer in your area.',
            'sub'       => 'If you have any questions, write to',
            'tagline'   => 'Exterior systems for construction projects',
        ],
    ];
    $t = $content[$lead['language']];
    $firstName = explode(' ', $lead['name'])[0];

    $customerHtml = '<div style="font-family:\'Segoe UI\',Arial,sans-serif;max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #DDDFE3;border-radius:8px;overflow:hidden;">'
        // Outlook ignores max-width and div padding: the logo needs width/height
        // attributes (the file is 2400 x 317) and the band is a table cell.
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;"><tr>'
        . '<td align="center" bgcolor="#1A355C" style="background:#1A355C;padding:24px;">'
        . '<img src="https://' . SITE . '/logo-email.png" alt="Simple Made Blinds Mexico" width="240" height="32" style="width:240px;height:32px;max-width:240px;display:block;margin:0 auto;border:0;" />'
        . '</td></tr></table>'
        . '<div style="padding:40px 32px;">'
        . '<h2 style="color:#1A355C;font-size:20px;margin:0 0 20px;font-weight:600;">' . h(sprintf($t['greeting'], $firstName)) . '</h2>'
        . '<p style="color:#21242C;line-height:1.6;margin:0 0 20px;font-size:16px;">' . h($homeowner ? $t['homeowner'] : $t['body']) . '</p>'
        . '<p style="color:#21242C;line-height:1.6;margin:0 0 24px;font-size:16px;">' . h($t['sub'])
        . ' <a href="mailto:' . CONTACT_EMAIL . '" style="color:#1A355C;text-decoration:underline;font-weight:500;">' . CONTACT_EMAIL . '</a></p>'
        . '<div style="border-top:1px solid #DDDFE3;margin-top:32px;padding-top:24px;"><p style="color:#697080;font-size:14px;margin:0;line-height:1.5;">'
        . '<strong style="color:#697080;">Simple Made Blinds Mexico</strong><br />' . h($t['tagline']) . '<br />'
        . '<a href="https://' . SITE . '" style="color:#1A355C;text-decoration:none;">' . SITE . '</a></p></div>'
        . '</div></div>';

    // Resend allows 2 requests per second.
    sleep(1);
    list($replied, $replyProblem) = sendViaResend($apiKey, [
        'from'     => 'Simple Made Blinds Mexico <' . SENDER . '>',
        'to'       => [$lead['email']],
        'reply_to' => [CONTACT_EMAIL],
        'subject'  => $t['subject'],
        'html'     => $customerHtml,
    ]);
    if (!$replied) {
        logResendProblem($home, 'auto-reply', $replyProblem);
    }
}

respond(201, ['ok' => true]);
