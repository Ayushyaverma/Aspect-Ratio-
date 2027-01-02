<?php
/**
 * The editor's server side (D-230): login, and saving blogs, services and photos.
 * GET answers whether you are logged in and, if so, what is saved. Every change is
 * a POST from the site's own /admin page (src/components/admin).
 */
namespace AspectRatio;

require_once __DIR__ . '/store.php';

/** Gets the link that sets the password. The contact form's inbox (send.php): change both together. */
const PASSWORD_INBOX = 'abhikansh@aspectratio.tech';
const COOKIE = '__Host-ar-admin';
const STAY = 7 * 86400;
const LINK_LASTS = 3600;
/** Wrong passwords per visitor in 15 minutes, and links per day: Hostinger stops all mail at 100 a day. */
const TRIES = 10;
const LINKS = 5;
const MAX_BODY = 8 * 1024 * 1024;
const PASSWORD_MIN = 12;
/** Earlier versions kept of each list, in old/. */
const KEEP_OLD = 50;

/** Something in the form is wrong; the message is shown to the editor. */
final class Refused extends \Exception
{
}

function put(string $name, array $data): bool
{
    $file = folder() . "/$name.json";
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    // Written beside it and swapped in, so a visitor never reads half a file.
    return $json !== false && file_put_contents("$file.new", $json) === strlen($json) && rename("$file.new", $file);
}

function text($v, string $what, int $max, bool $needed = true): string
{
    $v = is_string($v) ? trim((string) preg_replace('/[^\P{Cc}\n\t]+/u', ' ', $v)) : '';
    if ($v === '' && $needed) {
        throw new Refused("$what is missing.");
    }
    if (mb_strlen($v, 'UTF-8') > $max) {
        throw new Refused("$what is too long: $max characters at most.");
    }
    return $v;
}

/** The part of the address that names one post or service. */
function slug($v, array &$taken, string $what): string
{
    // /services/photos is a real folder.
    if (!is_string($v) || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $v) || strlen($v) > 90 || $v === 'photos') {
        throw new Refused("$what has an address the site cannot use.");
    }
    if (isset($taken[$v])) {
        throw new Refused("There are two of \"$v\". Give one of them another name.");
    }
    $taken[$v] = true;
    return $v;
}

function items($v, string $what, int $min, int $max): array
{
    if (!is_array($v) || count($v) < $min || count($v) > $max) {
        throw new Refused("$what: between $min and $max, please.");
    }
    return array_values($v);
}

const PHOTO = '/(?:uploads/[a-f0-9]{32}\.jpg|(?:services/photos|images/blog)/[a-z0-9-]+\.webp)';

function photo($v, string $what): array
{
    $src = is_array($v) ? ($v['src'] ?? '') : '';
    $set = is_array($v) ? ($v['srcSet'] ?? '') : '';
    if (!is_string($src) || !is_string($set) || !preg_match('#^' . PHOTO . '$#D', $src) || !preg_match('#^' . PHOTO . ' \d{2,4}w(?:, ' . PHOTO . ' \d{2,4}w)*$#D', $set)) {
        throw new Refused("$what needs a photo.");
    }
    return ['src' => $src, 'srcSet' => $set];
}

function services($data): array
{
    $taken = [];
    return ['services' => array_map(function ($s) use (&$taken) {
        $name = text($s['name'] ?? '', 'A service name', 80);
        return [
            'id' => slug($s['id'] ?? '', $taken, $name),
            'name' => $name,
            'initials' => text($s['initials'] ?? '', "The initials of $name", 3),
            'summary' => text($s['summary'] ?? '', "The short line of $name", 300, false),
            'points' => array_map(fn($p) => text($p, "A point of $name", 160), items($s['points'] ?? [], "Points of $name", 0, 8)),
            'intro' => array_map(fn($p) => text($p, "The description of $name", 2000), items($s['intro'] ?? [], "Paragraphs of $name", 0, 10)),
            'photo' => photo($s['photo'] ?? null, $name),
        ];
    }, items($data['services'] ?? null, 'Services', 1, 40))];
}

function blog($data): array
{
    $slugs = [];
    $categories = array_map(function ($c) use (&$slugs) {
        $name = text($c['name'] ?? '', 'A category name', 40);
        return ['slug' => slug($c['slug'] ?? '', $slugs, $name), 'name' => $name];
    }, items($data['categories'] ?? null, 'Categories', 1, 30));
    $taken = [];
    return ['categories' => $categories, 'posts' => array_map(function ($p) use (&$taken, $slugs) {
        $title = text($p['title'] ?? '', 'A blog title', 160);
        if (!is_string($p['category'] ?? null) || !isset($slugs[$p['category']])) {
            throw new Refused("\"$title\" needs a category.");
        }
        if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', text($p['publishedAt'] ?? '', 'The date', 10), $d) || !checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
            throw new Refused("\"$title\" needs a date.");
        }
        $html = clean_html(text($p['contentHtml'] ?? '', "The text of \"$title\"", 200000));
        if (trim(strip_tags($html, '<img>')) === '') {
            throw new Refused("The text of \"$title\" is missing.");
        }
        $cover = isset($p['coverImage']) ? ['coverImage' => photo($p['coverImage'], $title) + ['alt' => text($p['coverImage']['alt'] ?? '', 'The photo description', 200, false)]] : [];
        return [
            'slug' => slug($p['slug'] ?? '', $taken, $title),
            'title' => $title,
            'excerpt' => text($p['excerpt'] ?? '', "The summary of \"$title\"", 400),
            'category' => $p['category'],
            'publishedAt' => $d[0],
            'readMinutes' => max(1, min(99, (int) ($p['readMinutes'] ?? 1))),
            'contentHtml' => $html,
            'faqs' => array_map(fn($f) => [
                'question' => text($f['question'] ?? '', 'A question', 200),
                'answer' => text($f['answer'] ?? '', 'An answer', 2000),
            ], items($p['faqs'] ?? [], "Questions of \"$title\"", 0, 20)),
        ] + $cover;
    }, items($data['posts'] ?? null, 'Blogs', 0, 500))];
}

/** What a post may be made of, and each tag's attributes with what they may hold. */
const TAGS = [
    'p' => [], 'h2' => [], 'h3' => [], 'h4' => [], 'ul' => [], 'ol' => [], 'li' => [], 'strong' => [], 'em' => [],
    'blockquote' => [], 'figure' => [], 'figcaption' => [], 'br' => [], 'hr' => [],
    'table' => [], 'thead' => [], 'tbody' => [], 'tr' => [], 'th' => [], 'td' => [],
    'a' => ['href' => '#^(?:https?://|mailto:|tel:|/(?![/\\\\])|\#)[^\s<>"]*$#iD'],
    'img' => [
        'src' => '#^' . PHOTO . '$#D',
        'srcset' => '#^' . PHOTO . ' \d{2,4}w(?:, ' . PHOTO . ' \d{2,4}w)*$#D',
        'sizes' => '/^[\w\s().,:-]{1,100}$/D', 'width' => '/^\d{1,4}$/D', 'height' => '/^\d{1,4}$/D', 'alt' => '/^/',
    ],
];
const DROPPED = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template', 'noscript', 'title', 'textarea', 'select'];

/** A stolen password must not be able to put a script on the site: only TAGS come through. */
function clean_html(string $html): string
{
    $doc = new \DOMDocument();
    // Newer tags such as <figure> only make it complain; it reads them all the same.
    @$doc->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $body = $doc->getElementsByTagName('body')->item(0);
    return $body ? trim(clean_inside($body)) : '';
}

function clean_inside(\DOMNode $parent): string
{
    $out = '';
    foreach ($parent->childNodes as $n) {
        if ($n instanceof \DOMText) {
            $out .= htmlspecialchars($n->data, ENT_NOQUOTES, 'UTF-8');
        } elseif ($n instanceof \DOMElement && !in_array($tag = strtolower($n->nodeName), DROPPED, true)) {
            $inside = clean_inside($n);
            if (!isset(TAGS[$tag])) {
                $out .= $inside;
                continue;
            }
            $open = $tag;
            foreach (TAGS[$tag] as $name => $rule) {
                if ($n->hasAttribute($name) && preg_match($rule, $n->getAttribute($name))) {
                    $open .= " $name=\"" . htmlspecialchars($n->getAttribute($name), ENT_QUOTES, 'UTF-8') . '"';
                }
            }
            if ($tag === 'img' && strpos($open, ' src=') === false) {
                continue;
            }
            $out .= in_array($tag, ['br', 'hr', 'img'], true) ? "<$open>" : "<$open>$inside</$tag>";
        }
    }
    return $out;
}

/** @return array{int, array} */
function save(array $ask, int $now): array
{
    $what = $ask['what'] ?? '';
    if ($what !== 'services' && $what !== 'blog') {
        return [400, ['error' => 'Nothing was saved.']];
    }
    $was = saved($what);
    $version = $was['version'] ?? 0;
    if (($ask['version'] ?? null) !== $version) {
        return [409, ['error' => 'Someone else saved a change after you opened this page. Copy your text somewhere safe, reload the page and add it again.']];
    }
    $new = ['version' => $version + 1] + ($what === 'services' ? services($ask['data'] ?? null) : blog($ask['data'] ?? null));
    if ($was) {
        $old = folder() . '/old';
        @mkdir($old, 0700);
        if (!copy(folder() . "/$what.json", sprintf('%s/%s-%06d.json', $old, $what, $version))) {
            return [500, ['error' => 'The server could not keep a copy of the last version, so nothing was changed.']];
        }
        foreach (array_slice(array_reverse(glob("$old/$what-*.json") ?: []), KEEP_OLD) as $f) {
            unlink($f);
        }
    }
    return put($what, $new) ? [200, $new] : [500, ['error' => 'The server could not save this. Try again in a minute.']];
}

/** @return array{int, array} */
function keep_photo(string $bytes): array
{
    $size = @getimagesizefromstring($bytes);
    if (!$size || $size[2] !== IMAGETYPE_JPEG || $size[0] > 2000 || $size[1] > 8000) {
        return [422, ['error' => 'This photo could not be used. Try a JPG or PNG.']];
    }
    // shortcut: photos no post uses any more stay on the disk, clear them out if space runs short.
    $name = substr(hash('sha256', $bytes), 0, 32) . '.jpg';
    @mkdir(folder() . '/photos', 0700);
    return file_put_contents(folder() . "/photos/$name", $bytes) === strlen($bytes)
        ? [200, ['src' => "/uploads/$name"]]
        : [500, ['error' => 'The server could not keep this photo. Try again in a minute.']];
}

/** Logs in on this device. @return array{int, array, string} the last is the new cookie */
function enter(array $login, int $now): array
{
    $token = bin2hex(random_bytes(32));
    $login['sessions'] = array_slice([hash('sha256', $token) => $now + STAY] + array_filter($login['sessions'] ?? [], fn($until) => $until > $now), 0, 20, true);
    return put('login', $login) ? [200, ['ok' => true], $token] : [500, ['error' => 'The server could not log you in. Try again in a minute.'], ''];
}

/**
 * @return array{int, array, 2?: string} status, answer, and the cookie when it changes ('' clears it)
 */
function answer(array $server, string $cookie, string $body, int $now): array
{
    $login = saved('login') ?? [];
    $in = ($login['sessions'][hash('sha256', $cookie)] ?? 0) > $now;
    $method = $server['REQUEST_METHOD'] ?? '';
    if ($method === 'GET') {
        return [200, ['in' => $in] + ($in ? ['services' => saved('services'), 'blog' => saved('blog')] : [])];
    }
    if ($method !== 'POST') {
        return [405, ['error' => 'Not allowed.']];
    }
    if (($server['HTTP_ORIGIN'] ?? '') !== SITE) {
        return [403, ['error' => 'Open the editor at ' . SITE . '/admin.']];
    }
    if (strlen($body) > MAX_BODY) {
        return [413, ['error' => 'That is too much at once.']];
    }
    $out = [401, ['error' => 'You have been logged out. Log in again in another tab, then press Save here: your text is still on this page.']];
    if (($server['CONTENT_TYPE'] ?? '') === 'image/jpeg') {
        return $in ? keep_photo($body) : $out;
    }
    $ask = json_decode($body, true);
    $do = is_array($ask) ? ($ask['do'] ?? '') : '';
    if ($do === 'save') {
        return $in ? save($ask, $now) : $out;
    }
    if ($do === 'logout') {
        unset($login['sessions'][hash('sha256', $cookie)]);
        return put('login', $login) ? [200, ['ok' => true], ''] : [500, ['error' => 'Could not log out. Try again.']];
    }
    if ($do === 'login') {
        $who = hash('sha256', $server['REMOTE_ADDR'] ?? '');
        $login['wrong'] = array_values(array_filter($login['wrong'] ?? [], fn($w) => $w[0] > $now - 900));
        if (count(array_filter($login['wrong'], fn($w) => $w[1] === $who)) >= TRIES) {
            return [429, ['error' => 'Too many wrong passwords. Try again in 15 minutes.']];
        }
        if (is_string($ask['password'] ?? null) && isset($login['password']) && password_verify($ask['password'], $login['password'])) {
            return enter($login, $now);
        }
        $login['wrong'][] = [$now, $who];
        put('login', $login);
        return [403, ['error' => 'That password is not right.']];
    }
    if ($do === 'link') {
        $login['links'] = array_values(array_filter($login['links'] ?? [], fn($at) => $at > $now - 86400));
        if (count($login['links']) >= LINKS) {
            return [429, ['error' => 'Five links went out today already. Use the newest one, or try again tomorrow.']];
        }
        $token = bin2hex(random_bytes(32));
        $login['links'][] = $now;
        $login['link'] = [hash('sha256', $token), $now + LINK_LASTS];
        $sent = put('login', $login) && mail(
            PASSWORD_INBOX,
            'Set the password for the website editor',
            "Someone asked to set the password for the editor at " . SITE . "/admin.\n\nOpen this link within an hour to choose it:\n" . SITE . "/admin#set=$token\n\nIf this was not you or your team, ignore this email. Nothing changes until the link is used.\n",
            ['From' => 'Aspect Ratio website <' . PASSWORD_INBOX . '>', 'Content-Type' => 'text/plain; charset=UTF-8'],
            '-f' . PASSWORD_INBOX
        );
        return $sent ? [200, ['ok' => true]] : [500, ['error' => 'The email could not be sent. Try again in a few minutes.']];
    }
    if ($do === 'password') {
        [$hash, $until] = $login['link'] ?? ['', 0];
        if (!is_string($ask['token'] ?? null) || $until <= $now || !hash_equals($hash, hash('sha256', $ask['token']))) {
            return [403, ['error' => 'This link has been used or is too old. Ask for a new one.']];
        }
        $password = $ask['password'] ?? '';
        if (!is_string($password) || mb_strlen($password, 'UTF-8') < PASSWORD_MIN || strlen($password) > 72) {
            return [422, ['error' => 'Use at least ' . PASSWORD_MIN . ' characters.']];
        }
        // A new password logs every device out.
        return enter(['password' => password_hash($password, PASSWORD_DEFAULT), 'links' => $login['links'] ?? []], $now);
    }
    return [400, ['error' => 'Nothing was done.']];
}

function respond(): void
{
    $now = time();
    @mkdir(folder(), 0700);
    $turn = @fopen(folder() . '/turn', 'c');
    $out = [500, ['error' => 'The server has no place to save. Ask whoever runs the hosting to let the site create a folder beside public_html.']];
    // One change at a time: two saves, or two guesses at the password, never cross.
    if ($turn && flock($turn, LOCK_EX)) {
        try {
            $out = answer($_SERVER, is_string($_COOKIE[COOKIE] ?? null) ? $_COOKIE[COOKIE] : '', (string) file_get_contents('php://input', false, null, 0, MAX_BODY + 1), $now);
        } catch (Refused $e) {
            $out = [422, ['error' => $e->getMessage()]];
        } catch (\Throwable $e) {
            error_log('admin.php: ' . $e->getMessage());
            $out = [500, ['error' => 'Something went wrong on the server, and nothing was saved.']];
        }
    }
    http_response_code($out[0]);
    header_remove('X-Powered-By');
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    if (isset($out[2])) {
        setcookie(COOKIE, $out[2], ['expires' => $out[2] === '' ? 1 : $now + STAY, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
    }
    echo json_encode($out[1], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

if (!defined('AspectRatio\TESTING')) {
    respond();
}
