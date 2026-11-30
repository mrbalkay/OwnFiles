<?php
/**
 * OwnFiles — kardeş uygulamalar (OwnFiles, OwnMemories, OwnCalendar) arası geçiş.
 * Web adresleri yöneticinin "Uygulamalar" ayarıdır (site_settings apps.<id>_url); sözleşme docs/INTEGRATION.md.
 */
declare(strict_types=1);

const APPS = [
    'ownfiles' => ['name' => 'OwnFiles', 'default' => 'https://balkays.taild9431e.ts.net:8444', 'scheme' => 'ownfiles'],
    'ownmemories' => ['name' => 'OwnMemories', 'default' => 'https://balkays.taild9431e.ts.net', 'scheme' => 'ownmemories'],
    'owncalendar' => ['name' => 'OwnCalendar', 'default' => 'https://owncalendar.balkay.net', 'scheme' => 'owncalendar'],
];

/** Uygulamanın web adresi (sonda / yok). Ayar boşsa varsayılan. */
function apps_url(string $id): string
{
    $v = trim((string) site_setting('apps.' . $id . '_url', ''));
    return rtrim($v !== '' ? $v : (APPS[$id]['default'] ?? ''), '/');
}

/** [{id, name, url, scheme, current}] — web uygulamasındaki geçiş menüsü için. */
function apps_list(): array
{
    $out = [];
    foreach (APPS as $id => $a) {
        $out[] = ['id' => $id, 'name' => $a['name'], 'url' => apps_url($id), 'scheme' => $a['scheme'], 'current' => $id === 'ownfiles'];
    }
    return $out;
}

/** Yönetici formu: <id>_url alanları; boş = varsayılan. Yalnız http(s) mutlak adres. */
function apps_save(array $actor, array $f): void
{
    admin_assert($actor);
    $set = [];
    foreach (array_keys(APPS) as $id) {
        $k = $id . '_url';
        if (!array_key_exists($k, $f)) {
            continue;
        }
        $v = rtrim(trim((string) $f[$k]), '/');
        if ($v !== '') {
            $p = parse_url($v);
            if (!is_array($p) || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true) || empty($p['host'])
                || isset($p['user']) || isset($p['query']) || isset($p['fragment']) || mb_strlen($v) > 500) {
                throw new ValidationError(t('admin.apps_invalid_url', ['app' => APPS[$id]['name']]), $k);
            }
        }
        $set[$id] = $v;
    }
    foreach ($set as $id => $v) {
        site_setting_set('apps.' . $id . '_url', $v === '' ? null : $v);
    }
    audit((int) $actor['id'], 'apps_update', json_encode($set, JSON_UNESCAPED_SLASHES));
}
