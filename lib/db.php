<?php
/**
 * SQLite metadata store. Media bytes stay on the filesystem; SQLite only
 * holds item metadata and in-flight upload state.
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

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
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA synchronous = NORMAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');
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
    return $pdo;
}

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

/** @return array{items: list<array>, total: int, limit: int, offset: int, has_more: bool} */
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

/** Removes abandoned upload state (DB rows + temp parts). */
function sz_reap_uploads(): void
{
    $cutoff = time() - SZ_TMP_TTL;
    $pdo = sz_db();
    $st = $pdo->prepare('SELECT id FROM uploads WHERE created_at < ?');
    $st->execute([$cutoff]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        @unlink(SZ_TMP . '/' . $id . '.part');
    }
    $pdo->prepare('DELETE FROM uploads WHERE created_at < ?')->execute([$cutoff]);
}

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
        'count'      => $counts['image'] + $counts['video'],
        'images'     => $counts['image'],
        'videos'     => $counts['video'],
        'used'       => $used,
        'quota'      => SZ_QUOTA,
        'remaining'  => max(0, SZ_QUOTA - $used),
    ];
}
