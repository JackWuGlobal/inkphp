<?php
// Data: PDO helpers and validate(). No ORM, no query builder. See docs/SPEC.md §7.
declare(strict_types=1);

/** The shared PDO connection (lazy). A connection failure is logged and answered 503; it never shows the DSN. */
function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $c = (array) config('db', []);
    $dsn = (string) ($c['dsn'] ?? '');
    $sqlite = str_starts_with($dsn, 'sqlite:');
    $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 3];
    if (!$sqlite) $opts[PDO::ATTR_EMULATE_PREPARES] = false;
    try {
        if ($sqlite && !is_dir($dir = dirname(substr($dsn, 7)))) @mkdir($dir, 0775, true);
        $pdo = new PDO($dsn, $c['user'] ?? null, $c['pass'] ?? null, $opts);
        if ($sqlite) $pdo->exec('PRAGMA foreign_keys = ON');
    } catch (PDOException $e) {
        $pdo = null;
        ink_log('error', 'db(): cannot connect', ['driver' => strstr($dsn, ':', true) ?: '?', 'error' => $e->getMessage()]);
        throw new InkUnavailable('Database unavailable'); // fresh exception: no DSN/password in its trace
    }
    return $pdo;
}

/**
 * Prepared statement, executed with $params (? or :name placeholders). A PHP bool is sent as 'true'/'false' to
 * PostgreSQL and as 1/0 elsewhere (PDO would send false as '', which PostgreSQL rejects as a boolean).
 * PostgreSQL: the ? placeholder clashes with the jsonb operators ?, ?| and ?& — write jsonb_exists(col, 'k'),
 * jsonb_exists_any(col, ?) / jsonb_exists_all(col, ?) or col->>'k' IS NOT NULL instead.
 */
function q(string $sql, array $params = []): PDOStatement
{
    $db = db();
    foreach ($params as $k => $v) {
        if (is_bool($v)) $params[$k] = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? ($v ? 'true' : 'false') : (int) $v;
    }
    $st = $db->prepare($sql);
    $st->execute($params);
    return $st;
}

/**
 * PostgreSQL array literal for a one-dimensional PHP list: pg_array(['a', 'b"c', null]) → {"a","b\"c",NULL}.
 * Bind it like any string: q('SELECT … WHERE tag = ANY(?::text[])', [pg_array($tags)]). null → null.
 * Values are sent as text (bool → t/f); nested arrays are a bug.
 */
function pg_array(?array $values): ?string
{
    if ($values === null) return null;
    $out = [];
    foreach ($values as $v) {
        if (is_array($v) || is_object($v)) throw new LogicException('pg_array(): only flat lists of scalars');
        $out[] = $v === null ? 'NULL' : '"' . addcslashes(is_bool($v) ? ($v ? 't' : 'f') : (string) $v, '"\\') . '"';
    }
    return '{' . implode(',', $out) . '}';
}

/**
 * A one-dimensional PostgreSQL array as PDO returns it ('{a,"b c",NULL}') → ['a', 'b c', null]. Elements are strings
 * (cast them yourself); null stays null. A multi-dimensional array or anything that is not an array literal throws.
 */
function pg_array_parse(?string $literal): ?array
{
    if ($literal === null) return null;
    $s = preg_replace('/^\[[^\]]*\]=/', '', $literal); // optional bounds: [0:1]={a,b}
    if (strlen($s) < 2 || $s[0] !== '{' || $s[-1] !== '}') throw new UnexpectedValueException('pg_array_parse(): not an array literal');
    $out = [];
    $n = strlen($s) - 1;
    for ($i = 1; $i < $n;) {
        if ($s[$i] === '{') throw new UnexpectedValueException('pg_array_parse(): only one-dimensional arrays');
        if ($s[$i] === '"') {
            $v = '';
            for ($i++; $i < $n && $s[$i] !== '"'; $i++) $v .= $s[$i] === '\\' ? $s[++$i] : $s[$i];
            $i++; // closing quote
        } else {
            $end = strpos($s, ',', $i);
            $end = $end === false || $end > $n ? $n : $end;
            $raw = trim(substr($s, $i, $end - $i));
            $v = strcasecmp($raw, 'NULL') === 0 ? null : $raw;
            $i = $end;
        }
        $out[] = $v;
        if ($i < $n && $s[$i] !== ',') throw new UnexpectedValueException('pg_array_parse(): bad array literal');
        $i++;
    }
    return $out;
}

/**
 * Site settings kept in the database (table ink_settings, created by bin/ink migrate): setting('icp', '') reads one,
 * settings() all of them. Values are stored as JSON, so arrays, ints and bools come back as they went in. Read once
 * per request; before the table exists every setting is its default.
 */
function setting(string $name, mixed $default = null): mixed
{
    $all = settings();
    return array_key_exists($name, $all) ? $all[$name] : $default;
}

function settings(bool $reload = false): array
{
    static $cache = null;
    if ($cache !== null && !$reload) return $cache;
    try {
        $rows = q('SELECT name, value FROM ink_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (PDOException $e) {
        $state = (string) ($e->errorInfo[0] ?? '');
        if (!in_array($state, ['42P01', '42S02'], true) && !str_contains($e->getMessage(), 'no such table')) throw $e;
        ink_log('warn', 'settings(): table ink_settings does not exist yet: run bin/ink migrate');
        return $cache = [];
    }
    $cache = [];
    foreach ($rows as $name => $json) $cache[(string) $name] = json_decode((string) $json, true);
    return $cache;
}

/** Save one setting (any JSON-encodable value); null deletes it. */
function setting_set(string $name, mixed $value): void
{
    if ($name === '' || strlen($name) > 190) throw new LogicException('setting_set(): name must be 1-190 bytes');
    if ($value === null) {
        q('DELETE FROM ink_settings WHERE name = ?', [$name]);
    } else {
        $json = json_encode($value, INK_JSON | JSON_THROW_ON_ERROR);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $upsert = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)'
            : 'ON CONFLICT (name) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at';
        q("INSERT INTO ink_settings (name, value, updated_at) VALUES (?, ?, ?) $upsert", [$name, $json, $now]);
    }
    settings(true);
}

/** First row or null. */
function one(string $sql, array $params = []): ?array
{
    $row = q($sql, $params)->fetch();
    return $row === false ? null : $row;
}

/** All rows. */
function all(string $sql, array $params = []): array { return q($sql, $params)->fetchAll(); }

/** First column of the first row, or null when there is no row. */
function val(string $sql, array $params = []): mixed
{
    $row = q($sql, $params)->fetch(PDO::FETCH_NUM);
    return $row === false ? null : $row[0];
}

/** Run $fn(db()) in a transaction: commit, or roll back and rethrow. Nested calls join the outer transaction. */
function tx(callable $fn): mixed
{
    $db = db();
    if ($db->inTransaction()) return $fn($db);
    $db->beginTransaction();
    try {
        $result = $fn($db);
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * [$clean, $errors] = validate(input(), ['email' => 'required|email', 'age' => 'int|min:18']);
 * Strings are trimmed first. Rules: required email int numeric url bool array min:N max:N in:a,b regex:/…/ (last).
 * $clean has exactly the fields with rules (typed for int/numeric/bool; null when empty and not required;
 * the trimmed input when invalid). $errors[field] = one message in the current locale.
 */
function validate(array $data, array $rules): array
{
    $clean = $errors = [];
    foreach ($rules as $field => $spec) {
        $list = ink_rules((string) $spec);
        $names = array_column($list, 0);
        $v = $data[$field] ?? null;
        if (is_string($v)) $v = trim($v);
        if ($v === null || $v === '' || $v === []) {
            $clean[$field] = null;
            if (in_array('required', $names, true)) $errors[$field] = ink_msg('必填', 'Required');
            continue;
        }
        $wantArray = in_array('array', $names, true);
        $number = in_array('int', $names, true) || in_array('numeric', $names, true);
        $error = null;
        if ($wantArray !== is_array($v)) {
            $error = $wantArray ? ['必须是列表', 'Must be a list'] : ['格式不正确', 'Invalid value'];
        } elseif (!is_array($v) && (!is_scalar($v) || (is_string($v) && !preg_match('//u', $v)))) {
            $error = ['格式不正确', 'Invalid value'];
        }
        $raw = $v;
        foreach ($list as [$rule, $arg]) {
            if ($error !== null) break;
            $error = ink_rule($rule, $arg, $v, $number);
        }
        if ($error !== null) {
            $errors[$field] = strtr(ink_msg($error[0], $error[1]), ['{n}' => (string) ($error[2] ?? '')]);
            $v = is_scalar($raw) ? $raw : null;
        }
        $clean[$field] = $v;
    }
    return [$clean, $errors];
}

/** Parse 'required|min:3|regex:/a|b/' → [[name, arg], …]. Unknown rules are a bug: LogicException. */
function ink_rules(string $spec): array
{
    $list = [];
    $at = strpos('|' . $spec, '|regex:'); // regex is last and may itself contain '|'
    foreach (explode('|', $at === false ? $spec : substr($spec, 0, max(0, $at - 1))) as $r) {
        if (($r = trim($r)) === '') continue;
        [$name, $arg] = array_pad(explode(':', $r, 2), 2, null);
        $known = in_array($name, ['required', 'email', 'int', 'numeric', 'url', 'bool', 'array', 'min', 'max', 'in'], true);
        if (!$known || (($name === 'min' || $name === 'max') && !is_numeric($arg)) || ($name === 'in' && $arg === null)) {
            throw new LogicException("validate(): bad rule '$r'");
        }
        $list[] = [$name, $arg];
    }
    if ($at !== false) $list[] = ['regex', substr($spec, $at + 6)];
    return $list;
}

/** Check one rule; may convert $v (int/numeric/bool). Returns null or [zh, en, n]. */
function ink_rule(string $rule, ?string $arg, mixed &$v, bool $number): ?array
{
    switch ($rule) {
        case 'required':
        case 'array':
            return null;
        case 'email':
            return filter_var($v, FILTER_VALIDATE_EMAIL) === false ? ['邮箱格式不正确', 'Invalid email address'] : null;
        case 'url':
            $ok = filter_var($v, FILTER_VALIDATE_URL) !== false && preg_match('~^https?://~i', (string) $v);
            return $ok ? null : ['网址格式不正确', 'Invalid URL'];
        case 'int': // an int, or a string of digits with an optional sign ('05' → 5); never a bool or float
            $s = is_int($v) ? (string) $v : (is_string($v) && preg_match('/^([+-]?)0*(\d+)$/D', $v, $m) ? ($m[1] === '-' ? '-' : '') . $m[2] : '');
            $i = filter_var($s, FILTER_VALIDATE_INT); // also rejects numbers outside PHP's int range
            if ($i === false) return ['必须是整数', 'Must be a whole number'];
            $v = $i;
            return null;
        case 'numeric': // finite numbers only ('1e999' is INF: rejected); never a bool
            if (is_bool($v) || !is_numeric($v) || !is_finite($v + 0)) return ['必须是数字', 'Must be a number'];
            $v = $v + 0;
            return null;
        case 'bool':
            $b = filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($b === null) return ['必须是“是”或“否”', 'Must be yes or no'];
            $v = $b;
            return null;
        case 'min':
        case 'max':
            if (is_array($v)) [$size, $kind] = [count($v), 2];
            elseif ($number) [$size, $kind] = [is_numeric($v) ? $v + 0 : null, 1];
            else [$size, $kind] = [preg_match_all('/./su', (string) $v), 0];
            if ($size === null || ($rule === 'min' ? $size >= $arg + 0 : $size <= $arg + 0)) return null;
            $msg = $rule === 'min'
                ? [['至少 {n} 个字符', 'At least {n} characters'], ['不能小于 {n}', 'Must be at least {n}'], ['至少选择 {n} 项', 'Choose at least {n}']]
                : [['最多 {n} 个字符', 'At most {n} characters'], ['不能大于 {n}', 'Must be at most {n}'], ['最多选择 {n} 项', 'Choose at most {n}']];
            return [...$msg[$kind], $arg];
        case 'in': // compared and stored as a string (JSON 5 → '5')
            if (!in_array((string) $v, explode(',', (string) $arg), true)) return ['选项无效', 'Invalid choice'];
            $v = (string) $v;
            return null;
        case 'regex':
            $m = @preg_match((string) $arg, (string) $v);
            if ($m === false) throw new LogicException("validate(): bad regex $arg");
            return $m === 1 ? null : ['格式不正确', 'Invalid format'];
    }
    throw new LogicException("validate(): unknown rule '$rule'");
}
