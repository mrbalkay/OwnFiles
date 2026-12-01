<?php
/**
 * OwnFiles — herkese açık paylaşım ön denetleyicisi (/f/<token>). Yalnız paylaşım bağlantılarını sunar;
 * oturum açmaz, uygulamaya/API'ye/yönetime erişim vermez.
 *   - Paylaşım sitesi (Tailscale Funnel, 127.0.0.1:8093): server/apache-ownfiles-share.conf her isteği buraya yönlendirir.
 *   - Ana site (tailnet içi): web/f/.htaccess.
 * Sorgu: n=<düğüm> (klasör içinde gezinme/dosya), a=dl|raw|thumb|zip. Parola: POST pw → imzalı çerez.
 */
declare(strict_types=1);

define('OF_SHARE', true);
require dirname(__DIR__) . '/includes/core.php';

header_remove('X-Powered-By');
if (!is_installed()) {
    http_response_code(503);
    exit('Not available');
}
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', storage_path('logs/php-error.log'));
migrations_run();
locale(str_starts_with(strtolower((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? 'tr')), 'en') ? 'en' : 'tr');

$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$token = preg_match('#/f/([A-Za-z0-9_-]{22})/?$#', $path, $m) ? $m[1] : (string) ($_GET['t'] ?? '');
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$self = '/f/' . $token;

function sp_cookie_name(array $share): string
{
    return 'of_sp' . (int) $share['id'];
}

function sp_cookie_value(array $share): string
{
    return hash_hmac('sha256', $share['id'] . '|' . $share['password_hash'], (string) config('cron.key', 'k'));
}

function sp_page(string $title, string $body, int $status = 200): never
{
    http_response_code($status);
    $n = base64_encode(random_bytes(12));
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$n'; img-src 'self' data:; media-src 'self'; frame-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="' . e(locale()) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . e($title) . ' · OwnFiles</title><style nonce="' . $n . '">'
        . ':root{--bg:#f6f7fb;--card:#fff;--ink:#1f2433;--mut:#6b7389;--acc:#5b7cf0;--line:#e4e7f0}'
        . '@media(prefers-color-scheme:dark){:root{--bg:#14161d;--card:#1d2029;--ink:#e8eaf1;--mut:#9aa1b5;--acc:#8aa2ff;--line:#2c3040}}'
        . 'body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}'
        . '.wrap{max-width:960px;margin:0 auto;padding:24px 16px}.card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:20px}'
        . 'h1{font-size:1.25rem;margin:0 0 4px;word-break:break-word}.mut{color:var(--mut);font-size:.9rem}.brand{color:var(--mut);font-size:.85rem;margin-bottom:12px}'
        . 'a{color:var(--acc)}.btn{display:inline-block;background:var(--acc);color:#fff;text-decoration:none;border:0;border-radius:10px;padding:10px 16px;font:inherit;cursor:pointer}'
        . 'ul.ls{list-style:none;margin:16px 0 0;padding:0}ul.ls li{display:flex;gap:12px;justify-content:space-between;padding:10px 4px;border-top:1px solid var(--line)}'
        . 'ul.ls a{text-decoration:none;word-break:break-word}.pv{margin:16px 0;text-align:center}.pv img,.pv video{max-width:100%;max-height:70vh;border-radius:8px}'
        . '.pv iframe{width:100%;height:75vh;border:1px solid var(--line);border-radius:8px}pre{white-space:pre-wrap;text-align:left;background:var(--bg);padding:12px;border-radius:8px;max-height:70vh;overflow:auto}'
        . 'input{font:inherit;padding:10px;border:1px solid var(--line);border-radius:10px;background:var(--bg);color:var(--ink);width:100%;box-sizing:border-box;margin:8px 0}'
        . '.crumb{margin-bottom:8px}.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:12px}'
        . '</style></head><body><div class="wrap"><div class="brand">OwnFiles</div><div class="card">' . $body . '</div></div></body></html>';
    exit;
}

function sp_error(int $status, string $msg): never
{
    sp_page($msg, '<h1>' . e($msg) . '</h1><p class="mut">' . e(t('share.gone_hint')) . '</p>', $status);
}

try {
    $pwOk = false;
    $s = null;
    try {
        $s = share_resolve($token, null);
    } catch (ApiError $e) {
        if ($e->errorCode !== 'password_required') {
            throw $e;
        }
        $row = db_row('SELECT * FROM shares WHERE token_hash = ?', [hash('sha256', $token)]);
        if ($row !== null && hash_equals(sp_cookie_value($row), (string) ($_COOKIE[sp_cookie_name($row)] ?? ''))) {
            $s = share_resolve($token, null, true);
        } elseif ($method === 'POST') {
            try {
                $s = share_resolve($token, (string) ($_POST['pw'] ?? ''));
                $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
                setcookie(sp_cookie_name($s['share']), sp_cookie_value($s['share']), ['expires' => time() + 86400, 'path' => $self, 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
                header('Location: ' . $self, true, 303);
                exit;
            } catch (ApiError $e2) {
                if ($e2->errorCode === 'rate_limited') {
                    sp_error(429, t('auth.too_many'));
                }
                $bad = true;
            }
        }
        if ($s === null) {
            sp_page(t('share.password_title'), '<h1>' . e(t('share.password_title')) . '</h1>'
                . (!empty($bad) ? '<p class="mut">' . e(t('share.password_wrong')) . '</p>' : '')
                . '<form method="post" action="' . e($self) . '"><input type="password" name="pw" autocomplete="off" required autofocus>'
                . '<button class="btn" type="submit">' . e(t('share.open')) . '</button></form>', 401);
        }
    }

    $nodeId = (string) ($_GET['n'] ?? '');
    $node = $nodeId !== '' ? share_child($s, $nodeId) : $s['node'];
    $action = (string) ($_GET['a'] ?? '');
    $owner = (int) $s['share']['user_id'];

    if ($action === 'thumb') {
        $p = !empty($node['blob_sha256']) ? derived_find($node['blob_sha256'], 'thumb') : null;
        if ($p === null) {
            sp_error(404, t('common.not_found'));
        }
        serve_file($p, str_ends_with($p, '.webp') ? 'image/webp' : 'image/jpeg', 'thumb', true);
    }
    if ($action === 'video') {
        // Oynatma için en hızlı hazır dosya (720p akış kopyası → web kopyası → +faststart → oynatılabilir orijinal; video.php).
        // Görüntüleme izni "raw" videoyla aynı.
        $pick = $node['kind'] === 'file' && !empty($node['blob_sha256']) && preview_kind($node['mime'], $node['name']) === 'video'
            ? share_video_pick($node) : null;
        if ($pick === null) {
            sp_error(404, t('common.not_found'));
        }
        header('X-Video-Variant: ' . $pick['variant']);
        serve_file($pick['path'], $pick['mime'], $pick['variant'] === 'original' ? $node['name'] : pathinfo($node['name'], PATHINFO_FILENAME) . '.mp4', true);
    }
    if ($action === 'raw' || $action === 'dl') {
        if ($node['kind'] !== 'file' || empty($node['blob_sha256']) || !is_file(blob_path($node['blob_sha256']))) {
            sp_error(404, t('common.not_found'));
        }
        if ($action === 'dl') {
            share_assert_download($s);
        } elseif (!(int) $s['share']['allow_download'] && !in_array(preview_kind($node['mime'], $node['name']), ['image', 'video', 'pdf', 'text', 'office'], true)) {
            share_assert_download($s);
        }
        if ($action === 'raw' && preview_kind($node['mime'], $node['name']) === 'office') {
            // Office belgesi yalnız PDF önizlemesiyle satır içi gösterilir; asıl dosya "İndir" iznine bağlı.
            $pdf = derived_find($node['blob_sha256'], 'pdf');
            if ($pdf === null) {
                sp_error(404, t('share.no_preview'));
            }
            serve_file($pdf, 'application/pdf', pathinfo($node['name'], PATHINFO_FILENAME) . '.pdf', true);
        }
        $mime = $node['mime'];
        if ($action === 'raw' && preview_kind($mime, $node['name']) === 'video' && ($vp = video_probe_get($node['blob_sha256'], false)) !== null && $vp['playable']) {
            $mime = video_serve_mime($vp); // oynatılabilir MOV → video/mp4 (Firefox)
        }
        serve_file(blob_path($node['blob_sha256']), $mime, $node['name'], $action === 'raw');
    }
    if ($action === 'zip') {
        share_assert_download($s);
        if (!share_zip_allowed($s)) {
            sp_error(429, t('auth.too_many'));
        }
        // Aynı anda tek paylaşım zip'i (disk ve CPU koruması)
        if ((int) db_val("SELECT GET_LOCK('of_share_zip', 0)") !== 1) {
            sp_error(429, t('auth.too_many'));
        }
        $z = zip_build($owner, [$node['id']]);
        db_val("SELECT RELEASE_LOCK('of_share_zip')");
        register_shutdown_function(fn() => @unlink($z['path']));
        serve_file($z['path'], 'application/zip', $z['name'], false);
    }

    if ($nodeId === '') {
        share_touch($s);
    }
    $q = fn(array $p) => e($self . '?' . http_build_query($p));
    $dl = (bool) (int) $s['share']['allow_download'];
    $html = '';
    // Paylaşım içindeki yol
    if ($node['id'] !== $s['node']['id']) {
        $crumbs = [];
        $cur = $node;
        while ($cur !== null && $cur['id'] !== $s['node']['id']) {
            $cur = db_row('SELECT id, name, parent_id FROM nodes WHERE id = ?', [$cur['parent_id']]);
            if ($cur !== null) {
                array_unshift($crumbs, $cur);
            }
        }
        $html .= '<div class="crumb mut">' . implode(' › ', array_map(fn($c) => $c['id'] === $s['node']['id']
            ? '<a href="' . e($self) . '">' . e($c['name']) . '</a>' : '<a href="' . $q(['n' => $c['id']]) . '">' . e($c['name']) . '</a>', $crumbs)) . '</div>';
    }
    $html .= '<h1>' . e($node['name']) . '</h1>';
    if ($node['kind'] === 'folder') {
        $kids = share_children($s, $node['id']);
        $html .= '<div class="mut">' . e(t('share.items', ['n' => (string) count($kids)])) . '</div>';
        if ($dl && $kids) {
            $html .= '<div class="row"><a class="btn" href="' . $q(['n' => $node['id'], 'a' => 'zip']) . '">' . e(t('share.download_all')) . '</a></div>';
        }
        $html .= '<ul class="ls">';
        foreach ($kids as $k) {
            $html .= '<li><a href="' . $q(['n' => $k['id']]) . '">' . ($k['kind'] === 'folder' ? '📁 ' : '📄 ') . e($k['name']) . '</a><span class="mut">'
                . ($k['kind'] === 'file' ? e(format_bytes((int) $k['size'])) : '') . '</span></li>';
        }
        $html .= '</ul>';
    } else {
        $kind = preview_kind($node['mime'], $node['name']);
        $raw = $q(['n' => $node['id'], 'a' => 'raw']);
        $html .= '<div class="mut">' . e(format_bytes((int) $node['size'])) . '</div><div class="pv">';
        if ($kind === 'image' && !in_array($node['mime'], ['image/heic', 'image/heif'], true)) {
            $html .= '<img src="' . $raw . '" alt="">';
        } elseif ($kind === 'image' && derived_find((string) $node['blob_sha256'], 'thumb') !== null) {
            $html .= '<img src="' . $q(['n' => $node['id'], 'a' => 'thumb']) . '" alt="">';
        } elseif ($kind === 'video') {
            $src = share_video_pick($node) !== null ? $q(['n' => $node['id'], 'a' => 'video']) : $raw;
            $poster = derived_find((string) $node['blob_sha256'], 'thumb') !== null ? ' poster="' . $q(['n' => $node['id'], 'a' => 'thumb']) . '"' : '';
            $html .= '<video src="' . $src . '"' . $poster . ' controls playsinline preload="metadata"></video>';
        } elseif (str_starts_with($node['mime'], 'audio/')) {
            $html .= '<audio src="' . $raw . '" controls preload="metadata"></audio>';
        } elseif ($kind === 'pdf' || ($kind === 'office' && derived_find((string) $node['blob_sha256'], 'pdf') !== null)) {
            $html .= '<iframe src="' . $raw . '" title="' . e($node['name']) . '"></iframe>';
        } elseif ($kind === 'text' && (int) $node['size'] <= 1048576) {
            $html .= '<pre>' . e((string) file_get_contents(blob_path($node['blob_sha256']), false, null, 0, 1048576)) . '</pre>';
        } else {
            $html .= '<p class="mut">' . e(t('share.no_preview')) . '</p>';
        }
        $html .= '</div>';
        if ($dl) {
            $html .= '<div class="row"><a class="btn" href="' . $q(['n' => $node['id'], 'a' => 'dl']) . '">' . e(t('share.download')) . '</a></div>';
        }
    }
    if ($s['share']['expires_at'] !== null) {
        $html .= '<p class="mut">' . e(t('share.expires', ['date' => substr((string) $s['share']['expires_at'], 0, 10)])) . '</p>';
    }
    sp_page($node['name'], $html);
} catch (ApiError $e) {
    if ($e->status === 403) {
        sp_error(403, t('share.download_disabled'));
    }
    if ($e->status === 413) {
        sp_error(413, $e->getMessage());
    }
    sp_error(404, t('share.gone'));
} catch (Throwable $e) {
    app_log('share', get_class($e) . ': ' . $e->getMessage());
    sp_error(500, t('common.server_error'));
}
