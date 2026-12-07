<?php
declare(strict_types=1);

/**
 * Sanctuary list sign-up.
 *
 * Receives a name, email and optional note from the "Sanctuary Updates"
 * doorway of the Start Here form and emails it to Dr. Fab. Nothing is stored
 * except short-lived rate-limit counters in storage/ (blocked from the web).
 *
 * The recipient and sender can be changed without editing this file by adding
 * 'sanctuary_signup_to' and/or 'sanctuary_signup_from' to the private
 * configuration file above public_html. Never put passwords or keys here.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

const SIGNUP_TO = 'DoctorFabJ@gmail.com';
const SIGNUP_FROM = 'website@doctorfab.org';
const SIGNUP_FROM_NAME = 'Doctor Fab Website';

const MAX_BODY_BYTES = 4000;
const MAX_NAME_CHARS = 100;
const MAX_EMAIL_CHARS = 254;
const MAX_NOTE_CHARS = 600;
const WINDOW_SECONDS = 600;
const MAX_PER_VISITOR_WINDOW = 3;
const MAX_PER_VISITOR_DAY = 6;
const MAX_SITE_WIDE_DAY = 60;

const FALLBACK_ERROR = 'We could not add you just now. Please try again in a little while.';

function json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
}

function clean_line(string $value): string
{
    $value = strip_tags($value);
    // Remove control characters (including line breaks) so nothing can be
    // smuggled into email headers.
    $value = preg_replace('/[\p{C}]+/u', ' ', $value) ?? '';
    $value = preg_replace('/\s+/u', ' ', $value) ?? '';
    return trim($value);
}

function clean_note(string $value): string
{
    $value = strip_tags($value);
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    $value = preg_replace('/[^\P{C}\n\t]/u', '', $value) ?? '';
    return trim($value);
}

function load_config(): array
{
    $paths = [
        dirname(__DIR__, 2) . '/doctorfab-companion-config.php',
        dirname(__DIR__) . '/config.php',
    ];

    foreach ($paths as $path) {
        if (is_readable($path)) {
            $config = require $path;
            return is_array($config) ? $config : [];
        }
    }

    return [];
}

function has_crisis_language(string $text): bool
{
    $patterns = [
        '/\b(suicide|suicidal|kill myself|end my life|take my life|want to die|don.?t want to live)\b/i',
        '/\b(self[-\s]?harm|hurt myself|cut myself|overdose|harm myself)\b/i',
        '/\b(kill someone|hurt someone|harm someone)\b/i',
        '/\b(immediate danger|not safe|unsafe at home|emergency|call 911)\b/i',
        '/\b(abuse|abused|assault|rape|domestic violence|being hurt)\b/i',
    ];

    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $text) === 1) {
            return true;
        }
    }

    return false;
}

/**
 * Counts sign-up attempts per visitor and for the whole site. Visitors are
 * identified only by a salted hash of their IP address, never stored as-is.
 */
function rate_limit(array $config): void
{
    $storageDir = dirname(__DIR__) . '/storage';
    if (!is_dir($storageDir) && !mkdir($storageDir, 0755, true) && !is_dir($storageDir)) {
        json_response(['error' => FALLBACK_ERROR], 503);
    }

    $salt = (string)($config['rate_limit_salt'] ?? 'doctorfab-sanctuary');
    $key = hash_hmac('sha256', 'sanctuary|' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), $salt);
    $file = $storageDir . '/sanctuary-signup-rate-limit.json';
    $now = time();
    $dayStart = $now - 86400;
    $windowStart = $now - WINDOW_SECONDS;

    $handle = fopen($file, 'c+');
    if ($handle === false || !flock($handle, LOCK_EX)) {
        json_response(['error' => FALLBACK_ERROR], 503);
    }

    $raw = stream_get_contents($handle);
    $data = $raw ? json_decode($raw, true) : [];
    if (!is_array($data)) {
        $data = [];
    }

    foreach ($data as $storedKey => $timestamps) {
        $timestamps = is_array($timestamps)
            ? array_values(array_filter($timestamps, fn($ts) => is_int($ts) && $ts >= $dayStart))
            : [];
        if ($timestamps === []) {
            unset($data[$storedKey]);
        } else {
            $data[$storedKey] = $timestamps;
        }
    }

    $mine = $data[$key] ?? [];
    $recent = array_filter($mine, fn($ts) => $ts >= $windowStart);
    $siteWide = $data['_site'] ?? [];

    if (
        count($recent) >= MAX_PER_VISITOR_WINDOW
        || count($mine) >= MAX_PER_VISITOR_DAY
        || count($siteWide) >= MAX_SITE_WIDE_DAY
    ) {
        flock($handle, LOCK_UN);
        fclose($handle);
        header('Retry-After: 600');
        json_response(['error' => 'Thank you for your patience. Please try again a little later.'], 429);
    }

    $mine[] = $now;
    $siteWide[] = $now;
    $data[$key] = array_values($mine);
    $data['_site'] = array_values($siteWide);

    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($data));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
}

function valid_address(string $address): bool
{
    return $address !== ''
        && text_length($address) <= MAX_EMAIL_CHARS
        && preg_match('/[\r\n]/', $address) !== 1
        && filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    json_response(['error' => 'Please use the sign-up form.'], 405);
}

$rawBody = file_get_contents('php://input', false, null, 0, MAX_BODY_BYTES + 1);
if ($rawBody === false || $rawBody === '' || strlen($rawBody) > MAX_BODY_BYTES) {
    json_response(['error' => 'Please shorten your note and try again.'], 400);
}

$input = json_decode($rawBody, true);
if (!is_array($input)) {
    json_response(['error' => 'Please use the sign-up form.'], 400);
}

// Hidden "website" field: people never see it, robots usually fill it in.
// Answer as if it worked so robots learn nothing, but send nothing.
if (trim((string)($input['website'] ?? '')) !== '') {
    json_response(['ok' => true]);
}

$name = clean_line((string)($input['name'] ?? ''));
$email = clean_line((string)($input['email'] ?? ''));
$note = clean_note((string)($input['note'] ?? ''));

if ($name === '') {
    json_response(['error' => 'Please add your name.'], 400);
}
if (text_length($name) > MAX_NAME_CHARS) {
    json_response(['error' => 'Please shorten your name.'], 400);
}
if (!valid_address($email)) {
    json_response(['error' => 'Please check your email address.'], 400);
}
if (text_length($note) > MAX_NOTE_CHARS) {
    json_response(['error' => 'Please keep your note under 600 characters.'], 400);
}

$config = load_config();
$to = trim((string)($config['sanctuary_signup_to'] ?? SIGNUP_TO));
$from = trim((string)($config['sanctuary_signup_from'] ?? SIGNUP_FROM));
if (!valid_address($to) || !valid_address($from)) {
    json_response(['error' => FALLBACK_ERROR], 503);
}

rate_limit($config);

try {
    $when = (new DateTimeImmutable('now', new DateTimeZone('America/New_York')))->format('l, F j, Y \a\t g:i A T');
} catch (Exception $error) {
    $when = gmdate('Y-m-d H:i') . ' UTC';
}

$crisis = has_crisis_language($note);

$lines = [
    'Someone joined the Sanctuary list on doctorfab.org.',
    '',
    'Name: ' . $name,
    'Email: ' . $email,
    'Note: ' . ($note !== '' ? $note : '(none)'),
    '',
    'Signed up: ' . $when,
    '',
];
if ($crisis) {
    $lines[] = 'Please note: their note contains words that can signal distress. The website showed them crisis resources (911 and 988).';
    $lines[] = '';
}
$lines[] = 'Reply to this email to write back to them directly.';
$body = implode("\r\n", $lines);

$subject = 'New Sanctuary list sign-up';
$headers = implode("\r\n", [
    'From: ' . SIGNUP_FROM_NAME . ' <' . $from . '>',
    'Reply-To: ' . $email,
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
    'X-Mailer: Doctor Fab website',
]);

$sent = @mail($to, $subject, $body, $headers, '-f' . $from);
if (!$sent) {
    // Some hosts refuse the envelope-sender option; try once without it.
    $sent = @mail($to, $subject, $body, $headers);
}

if (!$sent) {
    json_response(['error' => FALLBACK_ERROR], 502);
}

json_response(['ok' => true, 'crisis' => $crisis]);
