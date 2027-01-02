<?php
/**
 * Serves the site's pages (D-230): the built HTML file, with what the team saved in
 * /admin put into it. With nothing saved, the file goes out as it is. Also serves the
 * saved photos and the sitemap. .htaccess sends those addresses here.
 */
namespace AspectRatio;

require_once __DIR__ . '/store.php';

function esc(string $s): string
{
    return str_replace('&#039;', '&#39;', htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));
}

/** "A, B and C." - the same sentence src/content/faqs.ts writes. */
function sentence(array $names): string
{
    $last = array_pop($names);
    return ($names ? implode(', ', $names) . ' and ' : '') . "$last.";
}

/** JSON that is safe inside a <script>: no "<" survives in it. */
function script_json(array $v): string
{
    return (string) json_encode($v, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** The service names search engines read in the HTML itself: structured data and the copy from src/lib/seoMirror.ts. */
function with_services(string $html, array $services): string
{
    $names = array_column($services, 'name');
    $old = $names;
    $html = preg_replace_callback('#(<script type="application/ld\+json">)(.*?)(</script>)#s', function ($m) use ($services, $names, &$old) {
        $data = json_decode($m[2], true);
        if (!isset($data['@graph'])) {
            return $m[0];
        }
        foreach ($data['@graph'] as &$node) {
            if (isset($node['knowsAbout'])) {
                $old = $node['knowsAbout'];
                $node['knowsAbout'] = $names;
            }
            if (($node['@type'] ?? '') === 'ItemList') {
                $shared = $node['itemListElement'][0]['item'];
                unset($shared['description']);
                $node['itemListElement'] = [];
                foreach ($services as $i => $s) {
                    $about = ($s['summary'] ?? '') === '' ? [] : ['description' => $s['summary']];
                    $node['itemListElement'][] = ['@type' => 'ListItem', 'position' => $i + 1, 'item' => ['name' => $s['name']] + $about + $shared];
                }
            }
        }
        return $m[1] . script_json($data) . $m[3];
    }, $html) ?? $html;
    $html = str_replace(esc(sentence($old)), esc(sentence($names)), $html);
    return preg_replace_callback('#(<section id="services">.*?<ul>).*?(</ul>)#s', function ($m) use ($services) {
        $items = '';
        foreach ($services as $s) {
            $items .= '<li><h3>' . esc($s['name']) . '</h3>' . (($s['summary'] ?? '') === '' ? '' : '<p>' . esc($s['summary']) . '</p>') . '</li>';
        }
        return $m[1] . $items . $m[2];
    }, $html) ?? $html;
}

/** The page's HTML with the saved content the page needs, for src/lib/saved.ts. */
function with_saved(string $html, string $page, string $slug, ?array $services, ?array $blog): string
{
    $give = [];
    if ($services) {
        $html = with_services($html, $services['services']);
        // Other pages only name the services (the contact form, the FAQs).
        $give['services'] = $page === 'services' ? $services['services'] : array_map(
            fn($s) => ['id' => $s['id'], 'name' => $s['name'], 'initials' => $s['initials']],
            $services['services']
        );
    }
    if ($blog) {
        // One post's text at a time: the list and the cards never show it.
        $give['blog'] = ['categories' => $blog['categories'], 'posts' => array_map(
            fn($p) => $p['slug'] === $slug ? $p : ['contentHtml' => '', 'faqs' => []] + $p,
            $blog['posts']
        )];
    }
    $end = strpos($html, '</head>');
    return $give && $end !== false
        ? substr_replace($html, '<script>window.savedContent=' . script_json($give) . '</script>', $end, 0)
        : $html;
}

/** The built sitemap, with the saved posts and services in place of the built-in ones. */
function with_addresses(string $xml, ?array $services, ?array $blog): string
{
    $lists = [
        'services' => $services ? array_column($services['services'], 'id') : null,
        'blog' => $blog ? array_column($blog['posts'], 'slug') : null,
    ];
    foreach (array_filter($lists, 'is_array') as $dir => $ids) {
        $xml = preg_replace("#\s*<url>\s*<loc>[^<]*/$dir/[^<]*</loc>.*?</url>#s", '', $xml) ?? $xml;
        $add = implode('', array_map(fn($id) => "  <url><loc>" . SITE . "/$dir/$id</loc></url>\n", $ids));
        $xml = str_replace('</urlset>', "$add</urlset>", $xml);
    }
    return $xml;
}

/** @return array{int, string, string, string} status, content type, how long it may be kept, body */
function page(string $path, string $site): array
{
    if (preg_match('#^/uploads/([a-f0-9]{32}\.jpg)$#D', $path, $m)) {
        $photo = @file_get_contents(folder() . "/photos/$m[1]");
        if ($photo !== false) {
            // Named after its own contents: a changed photo has a new address.
            return [200, 'image/jpeg', 'public, max-age=31536000, immutable', $photo];
        }
    } elseif ($path === '/sitemap.xml') {
        return [200, 'application/xml; charset=utf-8', 'no-cache', with_addresses((string) file_get_contents("$site/sitemap.xml"), saved('services'), saved('blog'))];
    } elseif (preg_match('#^/(?:([a-z]+)(?:/([^/.]+))?)?/?$#D', $path, $m)) {
        $page = $m[1] ?? '';
        $html = @file_get_contents($page === '' ? "$site/index.html" : "$site/$page/index.html");
        if ($html !== false) {
            $blog = $page === 'blog' ? saved('blog') : null;
            return [200, 'text/html; charset=utf-8', 'no-cache', with_saved($html, $page, $m[2] ?? '', saved('services'), $blog)];
        }
    }
    return [404, 'text/html; charset=utf-8', 'no-cache', (string) @file_get_contents("$site/404.html")];
}

[$status, $type, $keep, $body] = page((string) strtok($_SERVER['REQUEST_URI'] ?? '/', '?'), dirname(__DIR__));
http_response_code($status);
header_remove('X-Powered-By');
header("Content-Type: $type");
header("Cache-Control: $keep");
echo $body;
