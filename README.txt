Your Circle - demo

Upload index.php and view.php to the same writable directory on a PHP 8+ web host with cURL, SimpleXML and DOM enabled. Open view.php for the browser view or index.php for RSS. cache.xml is generated automatically. Do not copy an old cache.

To add feeds, edit the $feeds array in BOTH PHP files. The demo includes only https://gb819.substack.com/feed.

This is a minimally modified archival version, not a security-audited release. Existing TLS certificate verification is disabled in the fetch code; HTML filtering is not a comprehensive security sanitizer. Review these before adding untrusted feeds or deploying in production. No live testing performed.
