<?php
/**
 * OwnFiles — seçili düğümleri (klasör yapısıyla) zip olarak hazırlar. Dosya tmp/zip-<uid>-<token>.zip;
 * 1 saat sonra bakım işi siler.
 */
declare(strict_types=1);

const ZIP_TTL = 3600;

function zip_path_for(int $u, string $token): string
{
    if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
        node_not_found();
    }
    $p = storage_path('tmp') . "/zip-$u-$token.zip";
    if (!is_file($p)) {
        node_not_found();
    }
    return $p;
}

/** @return array{path:string,name:string,size:int,token:string} */
function zip_build(int $u, array $nodeIds): array
{
    if ($nodeIds === [] || count($nodeIds) > 1000) {
        throw new ValidationError('invalid_ids', 'ids');
    }
    $nodes = array_map(fn($id) => node_get($u, (string) $id), array_values(array_unique($nodeIds)));
    $total = 0;
    foreach ($nodes as $n) {
        $total += node_tree_size($u, $n);
    }
    if ($total > (int) site_setting('zip.max_bytes', (string) (4 * 1024 ** 3))) {
        throw new ApiError(413, 'zip_too_large', 'Seçim zip için çok büyük; daha küçük parçalar halinde indirin.');
    }
    $token = bin2hex(random_bytes(16));
    $path = storage_path('tmp') . "/zip-$u-$token.zip";
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('Zip oluşturulamadı.');
    }
    foreach ($nodes as $n) {
        zip_add_node($zip, $u, $n, '');
    }
    $zip->close();
    $name = count($nodes) === 1 ? $nodes[0]['name'] . ($nodes[0]['kind'] === 'folder' ? '.zip' : '.zip') : 'OwnFiles-' . gmdate('Ymd-His') . '.zip';
    return ['path' => $path, 'name' => $name, 'size' => (int) @filesize($path), 'token' => $token];
}

function zip_add_node(ZipArchive $zip, int $u, array $n, string $prefix): void
{
    $entry = $prefix . $n['name'];
    if ($n['kind'] === 'folder') {
        $zip->addEmptyDir($entry);
        foreach (node_children($u, $n['id']) as $c) {
            zip_add_node($zip, $u, $c, $entry . '/');
        }
        return;
    }
    if (!empty($n['blob_sha256']) && is_file(blob_path($n['blob_sha256']))) {
        $zip->addFile(blob_path($n['blob_sha256']), $entry);
        $zip->setCompressionName($entry, ZipArchive::CM_STORE);
    }
}

function zips_cleanup(): int
{
    $n = 0;
    foreach (glob(storage_path('tmp') . '/zip-*.zip') ?: [] as $f) {
        if (filemtime($f) < time() - ZIP_TTL && @unlink($f)) {
            $n++;
        }
    }
    return $n;
}
