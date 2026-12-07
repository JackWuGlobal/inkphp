<?php
// Routing: canonical redirect, resolver, params(), allow(), page runner, finish. See docs/SPEC.md §3-§4.
declare(strict_types=1);

/**
 * Canonical form of a raw (still percent-encoded) URL path: %XX of unreserved characters decoded and other %XX
 * upper-cased (RFC 3986 §6.2.2), no empty or '.' segments, no trailing '/'. Returns null for a '..' segment (→ 400).
 * '.php' and a leading 'index' are NOT rewritten (since 1.0.1): such URLs are 404, see ink_blocked().
 */
function ink_canonical(string $path): ?string
{
    if ($path === '' || $path[0] !== '/') return null;
    $path = preg_replace_callback('/%[0-9a-fA-F]{2}/', function (array $m): string {
        $c = rawurldecode($m[0]);
        return preg_match('/^[A-Za-z0-9._~-]$/D', $c) ? $c : strtoupper($m[0]);
    }, $path);
    $segs = [];
    foreach (explode('/', $path) as $seg) {
        if ($seg === '..') return null;
        if ($seg !== '' && $seg !== '.') $segs[] = $seg;
    }
    return '/' . implode('/', $segs);
}

/**
 * A canonical path no page URL can have: a segment ending in .php/.php5/.phtml/.phar (any case), or a first segment
 * 'index'. inkphp pages never have such URLs, so these are answered 404 before any redirect: scanners probing
 * /index.php, /wp-login.php, /phpinfo.php get the same 404 as /index.asp. Old .php links: config('redirects').
 */
function ink_blocked(string $canon): bool
{
    $segs = explode('/', ltrim($canon, '/'));
    if ($segs[0] === 'index') return true;
    foreach ($segs as $seg) {
        if (preg_match('/\.(php\d?|phtml|phar)$/iD', $seg)) return true;
    }
    return false;
}

/**
 * config('redirects'): exact canonical path => local target, answered 301 (GET/HEAD) / 308 before ink_blocked(), e.g.
 * ['/search.php' => '/search'] for links from an old site. The request's query string is appended when the target
 * has none. null when the path is not listed; a target that is not a local path is a configuration bug.
 */
function ink_redirect_target(string $canon, string $query): ?string
{
    $map = config('redirects', []);
    if (!is_array($map) || !isset($map[$canon]) || !is_string($map[$canon])) return null;
    $to = $map[$canon];
    if (!preg_match('~^/(?![/\\\\])~', $to) || preg_match('/[\x00-\x1f\x7f]/', $to)) {
        throw new LogicException("config('redirects'): '$canon' => '$to' is not a local path");
    }
    return ink_location($to, str_contains($to, '?') ? '' : $query);
}

/** Can this (decoded) segment be part of a page file path? */
function ink_name(string $seg): bool
{
    return $seg === '.well-known' || ($seg !== 'index' && preg_match('/^[a-z0-9][a-z0-9._-]*$/D', $seg) === 1);
}

/**
 * Resolve a canonical path to [absolute page file, params] under $pages, or null (→ 404).
 * Right-to-left, deepest file wins; only descends into directories that exist.
 */
function ink_resolve(string $pages, string $path): ?array
{
    $segs = array_values(array_filter(explode('/', $path), fn (string $s): bool => $s !== ''));
    if (count($segs) > 12) return null;
    foreach ($segs as $i => $seg) {
        $seg = rawurldecode($seg); // decoded exactly once
        if ($seg === '.' || $seg === '..' || preg_match('/[\/\\\\\x00-\x1f\x7f]/', $seg) || !preg_match('//u', $seg)) return null;
        $segs[$i] = $seg;
    }
    $n = count($segs);
    $max = 0; // deepest file candidate worth a stat
    for ($i = 0, $dir = $pages; $i < $n && ink_name($segs[$i]); $i++) {
        $max = $i + 1;
        if ($max === $n || !is_dir($dir .= '/' . $segs[$i])) break;
    }
    for ($i = $max; $i >= 1; $i--) {
        $file = $pages . '/' . implode('/', array_slice($segs, 0, $i)) . '.php';
        if (is_file($file)) return [$file, array_slice($segs, $i)];
    }
    return is_file($pages . '/index.php') ? [$pages . '/index.php', $segs] : null;
}

/**
 * The Location of a canonical redirect: a relative path + the raw query; '\', spaces, controls and non-ASCII are
 * percent-encoded so it can never be read as '//host' or '/\host'. Also used by `bin/ink test`.
 */
function ink_location(string $canon, string $query): string
{
    return preg_replace_callback('/[^\x21-\x7e]|\\\\/', fn (array $m): string => rawurlencode($m[0]), $canon . $query);
}

/** Canonical redirect, then resolve; returns the page file for public/index.php to require. */
function ink_route(): string
{
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $q = strpos($uri, '?');
    $path = $q === false ? $uri : substr($uri, 0, $q);
    $canon = ink_canonical($path);
    if ($canon === null) abort(400);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $code = $method === 'GET' || $method === 'HEAD' ? 301 : 308;
    $query = $q === false ? '' : substr($uri, $q);
    $legacy = ink_redirect_target($canon, $query);
    if ($legacy !== null) ink_redirect($legacy, $code);
    if (ink_blocked($canon)) abort(404);
    if ($canon !== $path) ink_redirect(ink_location($canon, $query), $code);
    [$file, $params] = ink_resolve(INK_ROOT . '/pages', $canon) ?? abort(404);
    $s = &ink_state();
    $s['page'] = $file;
    $s['params'] = $params;
    return $file;
}

/** [$a, $b] = params(1, 2): accept min..max path params (strings), padded with null to $max. Else 404. */
function params(int $min = 0, ?int $max = null): array
{
    $max ??= $min;
    if ($min < 0 || $max < $min || $max > 12) throw new LogicException("params($min, $max): need 0 <= min <= max <= 12");
    $s = &ink_state();
    $s['params_called'] = true;
    $n = count($s['params']);
    if ($n < $min || $n > $max) abort(404);
    return array_pad($s['params'], $max, null);
}

/**
 * $id = as_id($raw): a path param that must be a record id. null → null (optional param absent); a canonical positive
 * integer ('42') → int; anything else ('01', '0', '-1', '1e3', 'abc', 19+ digits) → 404. One record, one URL.
 */
function as_id(?string $v): ?int
{
    if ($v === null) return null;
    if (!preg_match('/^[1-9][0-9]{0,17}$/D', $v)) abort(404);
    return (int) $v;
}

/**
 * $year = as_int($_GET['year'] ?? null): a query value (or param) that must be an integer. null or '' → null;
 * a canonical integer ('42', '-7', '0'; no '+', leading zeros, spaces or more than 18 digits) → int; anything else
 * (including an array from ?year[]=1) → 404, so it never reaches the database as a type error.
 */
function as_int(mixed $v): ?int
{
    if ($v === null || $v === '') return null;
    if (!is_string($v) || !preg_match('/^(?:0|-?[1-9][0-9]{0,17})$/D', $v)) abort(404);
    return (int) $v;
}

/**
 * $day = as_date($_GET['day'] ?? null): 'YYYY-MM-DD' that is a real calendar date ('2026-02-30' is not) → the same
 * string; null or '' → null; anything else → 404.
 */
function as_date(mixed $v): ?string
{
    if ($v === null || $v === '') return null;
    if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) abort(404);
    return $v;
}

/**
 * allow('GET', 'POST'): any other method → 405 with an Allow header. GET implies HEAD.
 * May be called again later to narrow one URL shape: if ($id !== null) allow('GET');
 */
function allow(string ...$methods): void
{
    ink_set('allow_called', true);
    $methods = array_map('strtoupper', $methods);
    if (in_array('GET', $methods, true)) $methods[] = 'HEAD';
    $methods = array_values(array_unique($methods));
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', $methods, true)) {
        ink_error(405, '', ['Allow' => implode(', ', $methods)]);
    }
}

/** After the page: enforce params()/allow() defaults, apply the layout, downgrade cache_public() if needed. */
function ink_finish(): void
{
    $s = &ink_state();
    if ($s['finished'] || PHP_SAPI === 'cli') return;
    $s['finished'] = true;
    if ($s['page'] !== null && $s['response'] !== 'error') {
        if ($s['params'] && !$s['params_called']) ink_error(404);
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (!$s['allow_called'] && $method !== 'GET' && $method !== 'HEAD') ink_error(405, '', ['Allow' => 'GET, HEAD']);
        if ($s['layout'] !== null && $s['response'] === null) {
            [$name, $vars] = $s['layout'];
            $content = '';
            while (ob_get_level() > 0 && ($chunk = ob_get_clean()) !== false) $content = $chunk . $content;
            ob_start();
            echo ink_render(INK_ROOT . "/layouts/$name.php", ['content' => $content] + $vars);
        }
    }
    if (!headers_sent() && preg_grep('/^Cache-Control:\s*public/i', headers_list())) {
        $why = session_status() === PHP_SESSION_ACTIVE || preg_grep('/^Set-Cookie:/i', headers_list()) ? 'a session or a cookie'
            : ($s['locale_varies'] ? 'its language came from the lang cookie, Accept-Language or the default' : null);
        if ($why !== null) {
            header('Cache-Control: private, no-cache');
            ink_log('warn', "cache_public() downgraded to private: $why");
        }
    }
}
