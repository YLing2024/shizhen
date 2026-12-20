<?php
/**
 * SQLite metadata store (items, uploads and local login sessions).
 *
 * Media bytes live under data/; SQLite only holds metadata, in-flight upload
 * state and hashed session tokens (never plaintext tokens). Connections
 * enable WAL, busy_timeout and normal synchronous mode so concurrent chunk
 * writes and reads do not return SQLITE_BUSY.
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

/**
 * Returns the per-request PDO connection, creating schema/directories on
 * first use. Throws PDOException/PDO-related errors on storage failure; the
 * front controller maps uncaught exceptions to a generic 500.
 */
function sz_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    sz_ensure_dirs();
    $pdo = new PDO('sqlite:' . SZ_DB, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 10,
    ]);
    // busy_timeout first so journal-mode/schema writes wait for a concurrent
    // request instead of failing immediately.
    $pdo->exec('PRAGMA busy_timeout = 10000');
    $mode = $pdo->query('PRAGMA journal_mode = WAL')->fetchColumn();
    if (strtolower((string)$mode) !== 'wal') {
        error_log('shizhen: SQLite WAL unavailable, journal_mode=' . (string)$mode);
    }
    $pdo->exec('PRAGMA synchronous = NORMAL');
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS items (
            id          TEXT PRIMARY KEY,
            kind        TEXT NOT NULL CHECK (kind IN ('image','video')),
            ext         TEXT NOT NULL,
            mime        TEXT NOT NULL,
            name        TEXT NOT NULL,
            title       TEXT NOT NULL DEFAULT '',
            size        INTEGER NOT NULL,
            width       INTEGER NOT NULL DEFAULT 0,
            height      INTEGER NOT NULL DEFAULT 0,
            duration    REAL NOT NULL DEFAULT 0,
            thumb_ext   TEXT NOT NULL DEFAULT '',
            poster_ext  TEXT NOT NULL DEFAULT '',
            created_at  INTEGER NOT NULL
        )
        SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_items_created ON items (created_at DESC, id DESC)');
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS uploads (
            id          TEXT PRIMARY KEY,
            name        TEXT NOT NULL,
            kind        TEXT NOT NULL,
            size        INTEGER NOT NULL,
            received    INTEGER NOT NULL DEFAULT 0,
            created_at  INTEGER NOT NULL
        )
        SQL);
    // Local sessions for OIDC logins. Only the SHA-256 hex digest of the
    // bearer token is stored; created_at/expires_at are Unix seconds (UTC).
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS sessions (
            token_hash  TEXT PRIMARY KEY,
            user        TEXT NOT NULL,
            display     TEXT NOT NULL DEFAULT '',
            created_at  INTEGER NOT NULL,
            expires_at  INTEGER NOT NULL
        )
        SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_sessions_expires ON sessions (expires_at)');
    return $pdo;
}

/**
 * Looks up an item by its public ID. Invalid IDs return null without a query;
 * query is parameterised so untrusted input never reaches SQL syntax.
 */
function sz_item_by_id(string $id): ?array
{
    if (!preg_match('/^[A-Za-z0-9]{6,32}$/', $id)) {
        return null;
    }
    $st = sz_db()->prepare('SELECT * FROM items WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    return $row ?: null;
}

/**
 * Shapes a DB row for public JSON. URLs are root-relative; `created_at` is
 * Unix seconds; `thumb` is null when no thumbnail/poster exists (except
 * images, which fall back to the original URL when no derivative exists).
 *
 * @param array<string, mixed> $r Row from items.
 * @return array<string, mixed>
 */
function sz_item_public(array $r): array
{
    $thumb = null;
    if ($r['kind'] === 'image' && $r['thumb_ext'] !== '') {
        $thumb = '/t/' . $r['id'];
    } elseif ($r['kind'] === 'image') {
        $thumb = '/i/' . $r['id'] . '.' . $r['ext'];
    } elseif ($r['kind'] === 'video' && $r['poster_ext'] !== '') {
        $thumb = '/t/' . $r['id'];
    }
    return [
        'id'         => $r['id'],
        'kind'       => $r['kind'],
        'ext'        => $r['ext'],
        'mime'       => $r['mime'],
        'name'       => $r['name'],
        'title'      => $r['title'],
        'size'       => (int)$r['size'],
        'width'      => (int)$r['width'],
        'height'     => (int)$r['height'],
        'duration'   => (float)$r['duration'],
        'url'        => '/i/' . $r['id'] . '.' . $r['ext'],
        'thumb'      => $thumb,
        'created_at' => (int)$r['created_at'],
    ];
}

/**
 * Returns one page of items ordered newest first (created_at DESC, id DESC)
 * plus total/has_more pagination fields. Limit is clamped to 1..SZ_PAGE_MAX.
 *
 * @return array{items: list<array>, total: int, limit: int, offset: int, has_more: bool}
 */
function sz_list_items(int $limit, int $offset): array
{
    $limit = max(1, min($limit, SZ_PAGE_MAX));
    $offset = max(0, $offset);
    $pdo = sz_db();
    $st = $pdo->prepare('SELECT * FROM items ORDER BY created_at DESC, id DESC LIMIT :lim OFFSET :off');
    $st->bindValue(':lim', $limit, PDO::PARAM_INT);
    $st->bindValue(':off', $offset, PDO::PARAM_INT);
    $st->execute();
    $items = array_map('sz_item_public', $st->fetchAll());
    $total = (int)$pdo->query('SELECT COUNT(*) FROM items')->fetchColumn();
    return [
        'items'    => $items,
        'total'    => $total,
        'limit'    => $limit,
        'offset'   => $offset,
        'has_more' => $offset + count($items) < $total,
    ];
}

/**
 * Removes abandoned upload rows and their .part temp files older than
 * SZ_TMP_TTL. Safe to call on every init; caller may wrap it in a transaction.
 */
function sz_reap_uploads(): void
{
    $cutoff = time() - SZ_TMP_TTL;
    $pdo = sz_db();
    $st = $pdo->prepare('SELECT id FROM uploads WHERE created_at < ?');
    $st->execute([$cutoff]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $part = SZ_TMP . '/' . $id . '.part';
        if (is_file($part) && !@unlink($part)) {
            error_log('shizhen: could not remove expired upload part ' . basename($part));
        }
    }
    $pdo->prepare('DELETE FROM uploads WHERE created_at < ?')->execute([$cutoff]);
}

/**
 * Computes storage counters for the admin stats card. `used` sums original
 * item sizes plus current thumbnail/poster bytes; in-flight uploads are
 * accounted separately during quota checks.
 *
 * @return array{count:int, images:int, videos:int, used:int, quota:int, remaining:int}
 */
function sz_storage_stats(): array
{
    $pdo = sz_db();
    $counts = ['image' => 0, 'video' => 0];
    foreach ($pdo->query('SELECT kind, COUNT(*) AS n FROM items GROUP BY kind') as $row) {
        $counts[$row['kind']] = (int)$row['n'];
    }
    $used = (int)$pdo->query('SELECT COALESCE(SUM(size), 0) FROM items')->fetchColumn();
    $derivatives = sz_dir_size(SZ_THUMBS) + sz_dir_size(SZ_POSTERS);
    $used += $derivatives;
    return [
        'count'     => $counts['image'] + $counts['video'],
        'images'    => $counts['image'],
        'videos'    => $counts['video'],
        'used'      => $used,
        'quota'     => SZ_QUOTA,
        'remaining' => max(0, SZ_QUOTA - $used),
    ];
}

/** Total declared bytes of in-flight upload sessions (used by quota admission). */
function sz_pending_upload_bytes(): int
{
    return (int)sz_db()->query('SELECT COALESCE(SUM(size), 0) FROM uploads')->fetchColumn();
}
