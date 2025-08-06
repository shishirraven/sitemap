<?php
session_start();

// Maximum number of pages to crawl
const MAX_PAGES_TO_CRAWL = 100;

// Global arrays and variables
$sitemapUrls     = [];
$visitedUrls     = [];
$debugLog        = [];
$sitemapOutput   = "";
$crawledPagesList= "";
$errorMessage    = "";
$baseURL         = "";

/** Add message to debug log */
function logDebug($message) {
    global $debugLog;
    $debugLog[] = $message;
}

/**
 * Resolves a relative URL to an absolute URL, fixing malformed protocols
 * and normalizing “..” and “.” only in the path segment.
 */
function resolveUrl($relativeUrl, $baseUrl) {
    // 1. Fix malformed protocols like "https:/example.com"
    if (preg_match('#^(https?):/(?=[^/])#', $relativeUrl, $m)) {
        $relativeUrl = str_replace($m[0], $m[1] . '://', $relativeUrl);
        logDebug("  Protocol fix: {$relativeUrl}");
    }

    // 2. If it's already absolute, strip fragment and return
    $p = parse_url($relativeUrl);
    if (!empty($p['scheme']) && !empty($p['host'])) {
        $abs = "{$p['scheme']}://{$p['host']}"
             . (!empty($p['port'])  ? ":{$p['port']}" : '')
             . ($p['path']          ?? '')
             . (!empty($p['query']) ? "?{$p['query']}" : '');
        return strtok($abs, '#');
    }

    // Parse base components
    $b = parse_url($baseUrl);
    $scheme = $b['scheme'];
    $host   = $b['host'];
    $port   = !empty($b['port']) ? ":{$b['port']}" : '';
    $basePath = $b['path'] ?? '/';

    // 3. Root-relative
    if (str_starts_with($relativeUrl, '/')) {
        $path = strtok($relativeUrl, '#?');
    } else {
        // 4. Truly relative
        $dir = rtrim(dirname($basePath), '/');
        $path = $dir . '/' . $relativeUrl;
    }

    // 5. Normalize the path: handle ".." and "."
    $segments = explode('/', $path);
    $stack = [];
    foreach ($segments as $seg) {
        if ($seg === '' || $seg === '.') {
            continue;
        }
        if ($seg === '..') {
            array_pop($stack);
        } else {
            $stack[] = $seg;
        }
    }
    $normalizedPath = '/' . implode('/', $stack);

    // 6. Rebuild absolute URL (no fragment)
    $abs = "{$scheme}://{$host}{$port}{$normalizedPath}";
    if (!empty($p['query'])) {
        $abs .= "?{$p['query']}";
    }

    return $abs;
}

/**
 * Crawls a given URL, extracts links, and adds them to the sitemap.
 */
function crawlWebsite($url, $baseURL, &$visitedUrls, &$sitemapUrls) {
    // Normalize and dedupe
    $normalizedUrl = rtrim(strtok($url, '#?'), '/');
    if ($normalizedUrl === rtrim($baseURL, '/')) {
        $normalizedUrl = $baseURL;
    }
    if (in_array($normalizedUrl, $visitedUrls) || count($visitedUrls) >= MAX_PAGES_TO_CRAWL) {
        logDebug(in_array($normalizedUrl, $visitedUrls)
            ? "Skipping (already visited): $normalizedUrl"
            : "Skipping (crawl limit reached): $normalizedUrl"
        );
        return;
    }

    $visitedUrls[] = $normalizedUrl;
    $sitemapUrls[] = $normalizedUrl;
    logDebug("Crawling: $normalizedUrl");

    // Fetch page
    $context = stream_context_create([
        'http' => [
            'timeout'    => 10,
            'user_agent' => 'Mozilla/5.0 (compatible; SitemapGenerator/1.0)'
        ]
    ]);
    $content = @file_get_contents($url, false, $context);
    if ($content === false) {
        logDebug("Failed to fetch: $normalizedUrl");
        return;
    }
    logDebug("Fetched content (".strlen($content)." bytes)");

    // Parse HTML
    $dom = new DOMDocument();
    @$dom->loadHTML($content);
    $xpath = new DOMXPath($dom);

    static $baseHost = null;
    if ($baseHost === null && !empty($baseURL)) {
        $baseHost = rtrim(parse_url($baseURL, PHP_URL_HOST), '/\\');
    }

    $links = $xpath->query('//a/@href');
    $found = 0;
    $recursed = 0;

    foreach ($links as $link) {
        $href = $link->nodeValue;
        $found++;

        // Normalize escaped slashes/backslashes
        $href = str_replace(['\/','\\'], ['/',''], $href);

        // Resolve to absolute
        if (filter_var($href, FILTER_VALIDATE_URL)) {
            $absoluteUrl = $href;
        } else {
            $absoluteUrl = resolveUrl($href, $baseURL);
        }

        $hParts = parse_url($absoluteUrl);
        $host   = rtrim($hParts['host'] ?? '', '/\\');
        $scheme = $hParts['scheme'] ?? '';

        logDebug("  href: $href");
        logDebug("  absoluteUrl: $absoluteUrl");
        logDebug("  host: $host");
        logDebug("  scheme: $scheme");

        // Only follow same-host http(s) links
        if (
            $host === $baseHost &&
            in_array($scheme, ['http','https'], true) &&
            !str_starts_with($absoluteUrl, 'mailto:') &&
            !str_starts_with($absoluteUrl, 'tel:')
        ) {
            $recursed++;
            crawlWebsite($absoluteUrl, $baseURL, $visitedUrls, $sitemapUrls);
        } else {
            $reason = $host !== $baseHost
                ? "external domain"
                : (!in_array($scheme, ['http','https'], true)
                    ? "non-web scheme"
                    : "mailto/tel or malformed");
            logDebug("  Skipping ($reason): $absoluteUrl");
        }
    }

    logDebug("Done $normalizedUrl: found $found links, recursed $recursed");
    if ($found === 0) {
        logDebug("  (No <a> tags found — maybe JS-driven content.)");
    }
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['website_url'])) {
    $inputUrl = filter_var($_POST['website_url'], FILTER_SANITIZE_URL);
    if (filter_var($inputUrl, FILTER_VALIDATE_URL)) {
        $baseURL = rtrim($inputUrl, '/') . '/';
        logDebug("Start crawl: $baseURL");
        crawlWebsite($baseURL, $baseURL, $visitedUrls, $sitemapUrls);
        logDebug("Crawl complete.");

        $sitemapUrls = array_unique($sitemapUrls);
        if (count($sitemapUrls)) {
            $crawledPagesList = "<ul class='list-disc pl-5'>";
            foreach ($sitemapUrls as $u) {
                $crawledPagesList .= "<li>".htmlspecialchars($u)."</li>";
            }
            $crawledPagesList .= "</ul>";
        } else {
            $crawledPagesList = "<p>No pages found. Maybe site uses JavaScript navigation.</p>";
        }

        // Build XML sitemap
        $xml = new SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"/>'
        );
        foreach ($sitemapUrls as $u) {
            $el = $xml->addChild('url');
            $el->addChild('loc', htmlspecialchars($u));
            $el->addChild('lastmod', date('Y-m-d'));
            $el->addChild('changefreq', 'weekly');
            $el->addChild('priority', '0.8');
        }
        $sitemapOutput = $xml->asXML();
    } else {
        $errorMessage = "Please enter a valid URL.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1.0">
  <title>Sitemap Generator</title>
  <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-100 p-6">
  <div class="max-w-3xl mx-auto bg-white p-6 rounded shadow">
    <h1 class="text-2xl font-bold mb-4">Sitemap Generator</h1>
    <form method="POST" onsubmit="showLoading()">
      <input type="url" name="website_url" placeholder="https://example.com" required
             class="border p-2 w-full mb-4" />
      <button id="generateButton" class="bg-blue-600 text-white px-4 py-2 rounded">Generate</button>
      <div id="loadingMessage" class="hidden mt-2 text-blue-600">Crawling… please wait.</div>
    </form>

    <?php if ($errorMessage): ?>
      <div class="mt-4 text-red-600"><?php echo $errorMessage; ?></div>
    <?php endif; ?>

    <?php if ($debugLog): ?>
      <h2 class="mt-6 font-semibold">Debug Log:</h2>
      <pre class="bg-gray-50 p-4 overflow-auto"><?php echo implode("\n", $debugLog); ?></pre>
    <?php endif; ?>

    <?php if ($crawledPagesList): ?>
      <h2 class="mt-6 font-semibold">Discovered Pages:</h2>
      <div class="bg-gray-50 p-4 rounded"><?php echo $crawledPagesList; ?></div>
    <?php endif; ?>

    <?php if ($sitemapOutput): ?>
      <h2 class="mt-6 font-semibold">Sitemap XML:</h2>
      <textarea readonly class="w-full h-64 border p-2"><?php echo htmlspecialchars($sitemapOutput); ?></textarea>
      <button onclick="copyToClipboard()" class="mt-2 bg-green-600 text-white px-4 py-2 rounded">Copy XML</button>
    <?php endif; ?>
  </div>

  <script>
    function showLoading() {
      document.getElementById('generateButton').disabled = true;
      document.getElementById('loadingMessage').classList.remove('hidden');
    }
    function copyToClipboard() {
      const ta = document.querySelector('textarea');
      ta.select();
      document.execCommand('copy');
      alert('Copied!');
    }
    window.onload = () => {
      document.getElementById('generateButton').disabled = false;
      document.getElementById('loadingMessage').classList.add('hidden');
    };
  </script>
</body>
</html>
