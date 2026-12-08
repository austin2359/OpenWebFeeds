<?php
/*
Your Circle Master Feed
- Pulls RSS/Atom feeds from Substack, WordPress, YouTube/OpenRSS, Odysee, and BitChute
- Sorts everything chronologically, newest first
- Caches output so your server does not hammer every source on every page load

Manual refresh:
  /YourCircle/index.php?refresh=1

Debug mode:
  /YourCircle/index.php?refresh=1&debug=1
*/

error_reporting(E_ALL);
ini_set('display_errors', 0);

define('CACHE_FILE', __DIR__ . '/cache.xml');
define('CACHE_LIFETIME', 900); // 15 minutes. Change to 1800 for 30 minutes.

$force_refresh = isset($_GET['refresh']) && $_GET['refresh'] === '1';
$debug_mode = isset($_GET['debug']) && $_GET['debug'] === '1';
if (file_exists(CACHE_FILE) && !$force_refresh && (time() - filemtime(CACHE_FILE) < CACHE_LIFETIME)) {
    header("Content-Type: text/xml; charset=utf-8");
    readfile(CACHE_FILE);
    exit;
}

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

header("Content-Type: text/xml; charset=utf-8");
echo $output;
