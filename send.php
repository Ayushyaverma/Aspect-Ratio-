<?php
/**
 * Mails the contact form from the site's own server (D-224). Live site only:
 * the Vercel draft runs no PHP. Answers {"success":"true"} once the server has
 * taken the mail; on anything else the form tries FormSubmit instead.
 */
namespace AspectRatio;

ini_set('display_errors', '0');

const INBOX = 'abhikansh@aspectratio.tech';
/** Both addresses: a page opened before the move to www still posts from the bare one. */
const SITES = ['https://www.aspectratio.tech', 'https://aspectratio.tech'];
/** Per visitor in ten minutes, and in all per day: Hostinger itself stops at 100 a day. */
const PER_VISITOR = 5;
const PER_DAY = 80;

function field(array $post, string $key, int $max, bool $lines = false): string
{
    $v = isset($post[$key]) && is_string($post[$key]) ? str_replace("\r\n", "\n", $post[$key]) : '';
    // Line breaks only in the message: anywhere else they could forge a mail header.
    $v = (string) preg_replace($lines ? '/[^\P{Cc}\n\t]+/u' : '/\p{Cc}+/u', ' ', $v);
    return trim(mb_substr($v, 0, $max, 'UTF-8'));
}

/** Counts this enquiry and says whether it may go. Keeps times and hashed addresses for a day. */
function allowed(string $ip, int $now): bool
{
    $f = @fopen(sys_get_temp_dir() . '/aspect-ratio-enquiries.json', 'c+');
    if (!$f || !flock($f, LOCK_EX)) {
        return false;
    }
    $who = hash('sha256', $ip);
    $log = array_filter((array) json_decode((string) stream_get_contents($f), true), fn($e) => is_array($e) && $e[0] > $now - 86400);
    $mine = array_filter($log, fn($e) => $e[1] === $who && $e[0] > $now - 600);
    $ok = count($log) < PER_DAY && count($mine) < PER_VISITOR;
    if ($ok) {
        $log[] = [$now, $who];
    }
    rewind($f);
    ftruncate($f, 0);
    fwrite($f, json_encode(array_values($log)));
    fclose($f);
    return $ok;
}

/** @return array{int, bool} the HTTP status, and whether the mail was taken */
function send(array $post, array $server, int $now): array
{
    if (($server['REQUEST_METHOD'] ?? '') !== 'POST') {
        return [405, false];
    }
    if (!in_array($server['HTTP_ORIGIN'] ?? '', SITES, true)) {
        return [403, false];
    }
    // The hidden field: only a bot fills it. It is told the message went.
    if (field($post, 'website', 200) !== '') {
        return [200, true];
    }
    $name = field($post, 'name', 200);
    $phone = field($post, 'phone', 40);
    $email = field($post, 'email', 254);
    $message = field($post, 'message', 20000, true);
    // The form's own rule (ContactForm.tsx): change both together.
    $mobile = preg_match('/^(?:0091|91|0)?([6-9])(?!\1{9})\d{9}$/D', (string) preg_replace('/\D/', '', $phone));
    if ($name === '' || !$mobile || !filter_var($email, FILTER_VALIDATE_EMAIL) || $message === '') {
        return [422, false];
    }
    if (!allowed($server['REMOTE_ADDR'] ?? '', $now)) {
        return [429, false];
    }
    $text = "Name: $name\nPhone: $phone\nEmail: $email\n";
    foreach (['services', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'] as $key) {
        $v = field($post, $key, 500);
        if ($v !== '') {
            $text .= ucfirst($key) . ": $v\n";
        }
    }
    mb_internal_encoding('UTF-8');
    $ok = mail(
        INBOX,
        mb_encode_mimeheader('Website enquiry: ' . mb_substr($name, 0, 60), 'UTF-8', 'B'),
        chunk_split(base64_encode("$text\n$message\n")),
        [
            'From' => 'Aspect Ratio website <' . INBOX . '>',
            'Reply-To' => $email,
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => 'base64',
        ],
        '-f' . INBOX
    );
    return [$ok ? 200 : 500, $ok];
}

[$status, $sent] = send($_POST, $_SERVER, time());
http_response_code($status);
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode(['success' => $sent ? 'true' : 'false']);
