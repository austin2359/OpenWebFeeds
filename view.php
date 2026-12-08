<?php
/*
Your Circle HTML Viewer
- Reads cache.xml generated locally from the same feed list as index.php
- Displays the feed as a normal web page
- Sanitizes Substack-heavy descriptions so broken widget/embed markup does not spill onto the page
- Keeps normal images and preserves class/style attributes
- Rebuilds cache.xml directly when missing, stale, or refresh=1 is requested; no redirect loop
*/

error_reporting(E_ALL);
ini_set('display_errors', 0);

if (!defined('CACHE_FILE')) define('CACHE_FILE', __DIR__ . '/cache.xml');
if (!defined('CACHE_LIFETIME')) define('CACHE_LIFETIME', 900); // 15 minutes

$force_refresh = isset($_GET['refresh']) && $_GET['refresh'] === '1';
$debug_mode = isset($_GET['debug']) && $_GET['debug'] === '1';

function cache_needs_rebuild() {
    return !file_exists(CACHE_FILE) || (time() - filemtime(CACHE_FILE) >= CACHE_LIFETIME);
}

if ($force_refresh || cache_needs_rebuild()) {
    /*
    Feed order here is only for organization.
    Final output below is cumulative and chronological.
    */
    $feeds = [
        ['name' => 'GB819 / Termite Underground', 'urls' => ['https://gb819.substack.com/feed']],
    ];


    $merged_items = [];
    $seen_guids = [];
    $debug_messages = [];

    function fetch_url($url, &$debug_messages) {
        $ch = curl_init();

        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_HTTPHEADER => [
                'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:115.0) Gecko/20100101 Firefox/115.0',
                'Accept: application/rss+xml, application/atom+xml, application/xml;q=0.9, text/xml;q=0.8, */*;q=0.5',
                'Accept-Language: en-US,en;q=0.7',
            ],
        ]);

        $body = curl_exec($ch);
        $err = curl_error($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $final_url = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        if ($body === false || $body === '') {
            $debug_messages[] = "Fetch failed: $url :: $err";
            return null;
        }

        if ($http_code >= 400) {
            $debug_messages[] = "HTTP $http_code for $url; final URL: $final_url";
            return null;
        }

        return $body;
    }

    function xml_load_feed($raw, $url, &$debug_messages) {
        $raw = trim($raw);
        $raw = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $raw);

        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($raw, 'SimpleXMLElement', LIBXML_NOCDATA);
        if (!$xml) {
            $errors = libxml_get_errors();
            $first_error = isset($errors[0]) ? trim($errors[0]->message) : 'Unknown XML parse error';
            $debug_messages[] = "XML parse failed for $url :: $first_error";
            libxml_clear_errors();
            return null;
        }

        return $xml;
    }

    function first_nonempty(...$values) {
        foreach ($values as $value) {
            $value = trim((string)$value);
            if ($value !== '') return $value;
        }
        return '';
    }

    function get_atom_link($item) {
        if (!isset($item->link)) return '';

        foreach ($item->link as $link) {
            $attrs = $link->attributes();
            $href = isset($attrs['href']) ? (string)$attrs['href'] : '';
            $rel = isset($attrs['rel']) ? (string)$attrs['rel'] : '';
            if ($href !== '' && ($rel === '' || $rel === 'alternate')) {
                return $href;
            }
        }

        $attrs = $item->link->attributes();
        if (isset($attrs['href'])) return (string)$attrs['href'];

        return (string)$item->link;
    }

    function get_item_description($item) {
        $description = first_nonempty($item->description ?? '', $item->summary ?? '', $item->content ?? '');

        $namespaces = $item->getNamespaces(true);
        if (isset($namespaces['content'])) {
            $content_ns = $item->children($namespaces['content']);
            if (isset($content_ns->encoded) && trim((string)$content_ns->encoded) !== '') {
                $description = (string)$content_ns->encoded;
            }
        }

        return $description;
    }

    foreach ($feeds as $feed) {
        $source_name = $feed['name'];
        $loaded = false;

        foreach ($feed['urls'] as $feed_url) {
            $raw = fetch_url($feed_url, $debug_messages);
            if ($raw === null) continue;

            $xml = xml_load_feed($raw, $feed_url, $debug_messages);
            if ($xml === null) continue;

            if (isset($xml->channel->item)) {
                $items = $xml->channel->item;
            } elseif (isset($xml->entry)) {
                $items = $xml->entry;
            } else {
                $debug_messages[] = "No RSS item or Atom entry nodes found for $feed_url";
                continue;
            }

            foreach ($items as $item) {
                $title = first_nonempty($item->title ?? '', '(untitled)');
                $link = get_atom_link($item);
                if ($link === '') $link = first_nonempty($item->guid ?? '', $feed_url);

                $date_string = first_nonempty($item->pubDate ?? '', $item->published ?? '', $item->updated ?? '');
                $timestamp = strtotime($date_string);
                if (!$timestamp) $timestamp = time();

                $guid = first_nonempty($item->guid ?? '', $item->id ?? '', $link);
                $dedupe_key = md5($source_name . '|' . $guid . '|' . $link);
                if (isset($seen_guids[$dedupe_key])) continue;
                $seen_guids[$dedupe_key] = true;

                $merged_items[] = [
                    'source' => $source_name,
                    'title' => $title,
                    'link' => $link,
                    'description' => get_item_description($item),
                    'timestamp' => $timestamp,
                    'date' => date(DATE_RSS, $timestamp),
                    'guid' => $guid,
                ];
            }

            $loaded = true;
            break;
        }

        if (!$loaded) $debug_messages[] = "All feed URLs failed for source: $source_name";
    }

    usort($merged_items, function($a, $b) {
        return $b['timestamp'] <=> $a['timestamp'];
    });

    $merged_items = array_slice($merged_items, 0, 100);

    $output = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $output .= '<rss version="2.0">' . "\n";
    $output .= '  <channel>' . "\n";
    $output .= '    <title>Your Circle Master Feed</title>' . "\n";
    $output .= '    <link>https://gb819.substack.com/</link>' . "\n";
    $output .= '    <description>Unified cumulative chronological feed.</description>' . "\n";
    $output .= '    <lastBuildDate>' . date(DATE_RSS) . '</lastBuildDate>' . "\n";


    foreach ($merged_items as $item) {
        $title = '[' . $item['source'] . '] ' . $item['title'];

        $output .= '    <item>' . "\n";
        $output .= '      <title><![CDATA[' . $title . ']]></title>' . "\n";
        $output .= '      <link>' . htmlspecialchars($item['link'], ENT_XML1 | ENT_COMPAT, 'UTF-8') . '</link>' . "\n";
        $output .= '      <description><![CDATA[' . $item['description'] . ']]></description>' . "\n";
        $output .= '      <pubDate>' . $item['date'] . '</pubDate>' . "\n";
        $output .= '      <guid isPermaLink="false">' . htmlspecialchars($item['guid'], ENT_XML1 | ENT_COMPAT, 'UTF-8') . '</guid>' . "\n";
        $output .= '    </item>' . "\n";
    }

    if ($debug_mode && !empty($debug_messages)) {
        $output .= "    <!-- DEBUG\n";
        foreach ($debug_messages as $message) {
            $output .= '    ' . str_replace(['--', '<', '>'], ['-', '&lt;', '&gt;'], $message) . "\n";
        }
        $output .= "    -->\n";
    }

    $output .= '  </channel>' . "\n";
    $output .= '</rss>' . "\n";

    @file_put_contents(CACHE_FILE, $output);
}

libxml_use_internal_errors(true);
$xml = simplexml_load_file(CACHE_FILE, 'SimpleXMLElement', LIBXML_NOCDATA);
if (!$xml || !isset($xml->channel->item)) {
    http_response_code(500);
    echo 'Feed cache could not be read or rebuilt. Try <a href="index.php?refresh=1">refreshing the XML feed</a> first.';
    exit;
}

function h($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function repair_mojibake($s) {
    $s = (string)$s;

    // Common UTF-8 read as Windows-1252/ISO-8859-1 cases.
    $map = [
        'ðŸ“Œ' => '📌',
        'â€™' => '’',
        'â€œ' => '“',
        'â€' => '”',
        'â€˜' => '‘',
        'â€“' => '–',
        'â€”' => '—',
        'â€¦' => '…',
        'Â ' => ' ',
    ];

    return strtr($s, $map);
}

function remove_substack_widgets($html) {
    // Remove whole widget blocks, but do not remove normal article images.
    $widget_patterns = [
        '~<div\b[^>]*(?:subscription-widget|subscription-widget-wrap-editor|subscribe-widget|subscribe-widget-wrap|data-component-name=["\']SubscribeWidgetToDOM["\'])[^>]*>.*?</div>\s*</div>\s*</div>~is',
        '~<div\b[^>]*(?:subscription-widget|subscription-widget-wrap-editor|subscribe-widget|subscribe-widget-wrap|data-component-name=["\']SubscribeWidgetToDOM["\'])[^>]*>.*?</div>~is',
        '~<form\b[^>]*class=["\'][^"\']*subscription-widget-subscribe[^"\']*["\'][^>]*>.*?</form>~is',
        '~<p\b[^>]*class=["\'][^"\']*button-wrapper[^"\']*["\'][^>]*>.*?</p>~is',
        '~<div\b[^>]*data-component-name=["\']ButtonCreateButton["\'][^>]*>.*?</div>~is',
        '~<script\b[^>]*>.*?</script>~is',
        '~<style\b[^>]*>.*?</style>~is',
        '~<iframe\b[^>]*>.*?</iframe>~is',
        '~<object\b[^>]*>.*?</object>~is',
        '~<embed\b[^>]*>.*?</embed>~is',
        '~<lite-youtube\b[^>]*>.*?</lite-youtube>~is',
        '~<lite-vimeo\b[^>]*>.*?</lite-vimeo>~is',
        '~<twitter-widget\b[^>]*>.*?</twitter-widget>~is',
    ];

    foreach ($widget_patterns as $pattern) {
        $html = preg_replace($pattern, '', $html);
    }

    return $html;
}

function sanitize_description($html) {
    $html = repair_mojibake((string)$html);
    if (trim($html) === '') return '';

    $html = remove_substack_widgets($html);

    // Remove data-* and event-handler attributes. Keep class/style as requested.
    $html = preg_replace('/\sdata-[a-zA-Z0-9_-]+=("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
    $html = preg_replace('/\son[a-zA-Z]+=("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);

    // Remove Substack editor-only controls inside image blocks, while keeping the image itself.
    $html = preg_replace('~<div\b[^>]*class=["\'][^"\']*(?:image-link-expand|pencraft|icon-container|fake-input-wrapper|fake-input|fake-button)[^"\']*["\'][^>]*>.*?</div>~is', '', $html);
    $html = preg_replace('~<button\b[^>]*>.*?</button>~is', '', $html);
    $html = preg_replace('~<svg\b[^>]*>.*?</svg>~is', '', $html);

    // Permit reading markup, links, and normal images. Remove forms/widgets/frames/etc.
    $allowed_tags = '<p><br><a><strong><b><em><i><ul><ol><li><blockquote><h1><h2><h3><h4><h5><h6><img><figure><figcaption><picture><source><div><span>';
    $html = strip_tags($html, $allowed_tags);

    // Rebuild anchors safely. This avoids script: URLs and forces external links to new tabs.
    $html = preg_replace_callback('~<a\s+([^>]*)href=["\']([^"\']+)["\']([^>]*)>(.*?)</a>~is', function ($m) {
        $href_raw = html_entity_decode(trim($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (!preg_match('~^(https?://|mailto:)~i', $href_raw)) {
            $text = html_entity_decode(trim(strip_tags($m[4])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return h($text !== '' ? $text : $href_raw);
        }
        $text = html_entity_decode(trim(strip_tags($m[4])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($text === '') $text = $href_raw;
        return '<a href="' . h($href_raw) . '" target="_blank" rel="noopener noreferrer">' . h($text) . '</a>';
    }, $html);

    // Rebuild images safely. Keep class/style, alt, width, height, srcset, sizes, loading, fetchpriority.
    $html = preg_replace_callback('~<img\b([^>]*)>~is', function ($m) {
        $attrs = $m[1];
        if (!preg_match('/\ssrc=["\']([^"\']+)["\']/i', ' ' . $attrs, $src_match)) return '';
        $src = html_entity_decode(trim($src_match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (!preg_match('~^https?://~i', $src)) return '';

        $keep = ['alt', 'width', 'height', 'class', 'style', 'srcset', 'sizes', 'loading', 'fetchpriority'];
        $out = ' src="' . h($src) . '"';
        foreach ($keep as $name) {
            if (preg_match('/\s' . preg_quote($name, '/') . '=["\']([^"\']*)["\']/i', ' ' . $attrs, $am)) {
                $value = html_entity_decode($am[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($name === 'srcset' && stripos($value, 'javascript:') !== false) continue;
                $out .= ' ' . $name . '="' . h($value) . '"';
            }
        }
        return '<img' . $out . '>';
    }, $html);

    // Keep source tags for picture images, but strip unsafe attributes. Preserve class/style too.
    $html = preg_replace_callback('~<source\b([^>]*)>~is', function ($m) {
        $attrs = $m[1];
        $keep = ['type', 'srcset', 'sizes', 'media', 'class', 'style'];
        $out = '';
        foreach ($keep as $name) {
            if (preg_match('/\s' . preg_quote($name, '/') . '=["\']([^"\']*)["\']/i', ' ' . $attrs, $am)) {
                $value = html_entity_decode($am[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (($name === 'srcset' || $name === 'media') && stripos($value, 'javascript:') !== false) continue;
                $out .= ' ' . $name . '="' . h($value) . '"';
            }
        }
        return '<source' . $out . '>';
    }, $html);

    // Remove empty paragraphs/divs left behind by widget stripping.
    $html = preg_replace('~<(p|div|span)\b([^>]*)>\s*</\1>~i', '', $html);
    $html = preg_replace("~\n{3,}~", "\n\n", $html);

    return trim($html);
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Your Circle Master Feed</title>
<style>
body { max-width: 900px; margin: 2rem auto; padding: 0 1rem; font-family: system-ui, sans-serif; line-height: 1.5; background: #050505; color: #e8e8e8; }
a { overflow-wrap: anywhere; color: #9ecbff; }
a:visited { color: #c9a7ff; }
img { max-width: 100%; height: auto; }
.item { border: 1px solid #444; border-radius: 8px; padding: 1rem; margin: 1rem 0; background: #111; }
.item.pinned { border: 2px solid #999; padding: 1rem; margin-bottom: 1rem; background: #171717; }
.item.pinned h2::before { content: "Pinned: "; font-size: .8rem; font-weight: 600; opacity: .75; text-transform: uppercase; letter-spacing: .04em; }
.date { opacity: .75; font-size: .9rem; }
.description { margin-top: .75rem; }
.description form,
.description iframe,
.description object,
.description embed,
.description script,
.description style { display: none !important; }
</style>
</head>
<body>
<h1>Your Circle Master Feed</h1>
<p><a href="index.php?refresh=1">Refresh XML feed</a></p>
<?php foreach ($xml->channel->item as $item):
    $title = repair_mojibake((string)$item->title);
    $link = (string)$item->link;
    $date = repair_mojibake((string)$item->pubDate);
    $desc = sanitize_description((string)$item->description);
    $guid = (string)$item->guid;
    $is_pinned = str_starts_with($title, '📌') || stripos($guid, 'pinned-') !== false;
?>
<article class="item<?php echo $is_pinned ? ' pinned' : ''; ?>">
    <h2><a href="<?php echo h($link); ?>" target="_blank" rel="noopener noreferrer"><?php echo h($title); ?></a></h2>
    <div class="date"><?php echo h($date); ?></div>
    <?php if ($desc !== ''): ?><div class="description"><?php echo $desc; ?></div><?php endif; ?>
</article>
<?php endforeach; ?>
</body>
</html>
