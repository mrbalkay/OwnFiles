<?php
/**
 * OwnFiles — dosya/klasör adı kuralları (Windows uyumlu, baştan zorunlu) ve karşılaştırma anahtarı.
 */
declare(strict_types=1);

const NAME_MAX_BYTES = 255;
const NAME_RESERVED = ['CON', 'PRN', 'AUX', 'NUL', 'COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'COM6', 'COM7', 'COM8', 'COM9',
    'LPT1', 'LPT2', 'LPT3', 'LPT4', 'LPT5', 'LPT6', 'LPT7', 'LPT8', 'LPT9'];

/** Adı NFC'ye çevirir ve doğrular; geçersizse ValidationError('invalid_name', 'name'). */
function name_clean(string $name): string
{
    $n = Normalizer::normalize($name, Normalizer::FORM_C);
    if (!is_string($n) || $n === '' || $n === '.' || $n === '..' || strlen($n) > NAME_MAX_BYTES
        || preg_match('/[\\\\\/:*?"<>|\x00-\x1F\x7F]/u', $n) === 1
        || preg_match('/[. ]$/u', $n) === 1) {
        throw new ValidationError('invalid_name', 'name');
    }
    $stem = strtoupper(explode('.', $n, 2)[0]);
    if (in_array($stem, NAME_RESERVED, true)) {
        throw new ValidationError('invalid_name', 'name');
    }
    return $n;
}

/** Karşılaştırma anahtarı: NFC + Unicode harf katlama ("İ" → "i"). */
function name_key(string $name): string
{
    $n = Normalizer::normalize($name, Normalizer::FORM_C);
    $n = str_replace('İ', 'i', is_string($n) ? $n : $name);
    return mb_convert_case($n, MB_CASE_FOLD, 'UTF-8');
}

/**
 * Ada uzantıdan önce " (ek)" ekler: rapor.pdf → "rapor (ek).pdf". Baştaki noktalı adlarda (".env")
 * uzantı sayılmaz. Sonuç 255 baytı aşarsa gövde kısaltılır.
 */
function name_conflict_variant(string $name, string $suffix): string
{
    $dot = strrpos($name, '.');
    [$stem, $ext] = ($dot === false || $dot === 0) ? [$name, ''] : [substr($name, 0, $dot), substr($name, $dot)];
    $add = ' (' . $suffix . ')';
    $room = NAME_MAX_BYTES - strlen($add) - strlen($ext);
    if (strlen($stem) > $room) {
        $stem = mb_strcut($stem, 0, max(1, $room), 'UTF-8');
    }
    return $stem . $add . $ext;
}
