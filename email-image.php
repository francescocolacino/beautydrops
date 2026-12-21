<?php
/**
 * Immagini per le mail della newsletter (includes/newsletter.php):
 *   ?id=12   foto del prodotto, JPEG quadrato con il fondo bianco fuso nel
 *            rosa lilla del sito. Diversi programmi di posta non leggono i WebP
 *            e nessuno supporta il "multiply" usato nelle pagine.
 *   ?logo=1  logo in PNG trasparente, più leggero dell'originale.
 *
 * Il risultato resta nella cartella temporanea del server: una campagna fa
 * aprire le stesse immagini da tutti gli iscritti negli stessi minuti.
 */
require_once __DIR__ . '/includes/db.php';

const EMAIL_IMAGE_SIZE = 480;
const EMAIL_IMAGE_LOGO_WIDTH = 440;
/** Da cambiare se cambia l'aspetto delle immagini, per rifare le copie. */
const EMAIL_IMAGE_VERSION = 2;

function email_image_not_found(): never
{
    http_response_code(404);
    exit;
}

/** Vero se i quattro angoli della foto sono bianchi (o trasparenti). */
function email_image_has_white_background(GdImage $image): bool
{
    [$right, $bottom] = [imagesx($image) - 1, imagesy($image) - 1];
    foreach ([[0, 0], [$right, 0], [0, $bottom], [$right, $bottom]] as [$x, $y]) {
        $color = imagecolorsforindex($image, imagecolorat($image, $x, $y));
        if ($color['alpha'] < 100 && min($color['red'], $color['green'], $color['blue']) < 238) {
            return false;
        }
    }
    return true;
}

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

$isLogo = ($_GET['logo'] ?? '') === '1';
if ($isLogo) {
    $path = 'assets/images/beautydrops-logo.png';
} else {
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id) {
        email_image_not_found();
    }
    try {
        $stmt = get_db()->prepare('SELECT image_path FROM products WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $path = (string) $stmt->fetchColumn();
    } catch (Throwable $e) {
        http_response_code(503);
        exit;
    }
}

// Solo file dentro assets/images, anche se il percorso salvato è sbagliato.
$root = realpath(__DIR__ . '/assets/images');
$file = $path !== '' ? realpath(__DIR__ . '/' . ltrim($path, '/')) : false;
if ($root === false || $file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
    email_image_not_found();
}
$info = @getimagesize($file);
if (!$info || $info[0] * $info[1] > 24_000_000) {
    email_image_not_found();
}

$cacheDir = sys_get_temp_dir() . '/bd-email-images';
$cacheFile = $cacheDir . '/' . sha1(EMAIL_IMAGE_VERSION . '|' . $file . '|' . filemtime($file) . '|' . filesize($file))
    . ($isLogo ? '.png' : '.jpg');

if (!is_file($cacheFile)) {
    $source = @imagecreatefromstring((string) file_get_contents($file));
    if (!$source) {
        email_image_not_found();
    }
    [$width, $height] = [imagesx($source), imagesy($source)];
    if ($isLogo) {
        $newWidth = EMAIL_IMAGE_LOGO_WIDTH;
        $newHeight = (int) round($height * $newWidth / $width);
        $image = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagecopyresampled($image, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
    } else {
        $image = imagecreatetruecolor(EMAIL_IMAGE_SIZE, EMAIL_IMAGE_SIZE);
        imagefill($image, 0, 0, imagecolorallocate($image, 0xf4, 0xeb, 0xf4));
        if (email_image_has_white_background($source)) {
            // Foto intera, con un po' di margine: il bianco prende il colore del fondo.
            imagelayereffect($image, IMG_EFFECT_MULTIPLY);
            $scale = EMAIL_IMAGE_SIZE * 0.9 / max($width, $height);
        } else {
            // Foto con uno sfondo suo: riempie il quadrato. Se è molto larga o
            // molto alta si vede intera, altrimenti il prodotto verrebbe tagliato.
            $ratio = $width / $height;
            $scale = EMAIL_IMAGE_SIZE / ($ratio > 0.7 && $ratio < 1.4 ? min($width, $height) : max($width, $height));
        }
        [$newWidth, $newHeight] = [(int) ceil($width * $scale), (int) ceil($height * $scale)];
        imagecopyresampled(
            $image,
            $source,
            intdiv(EMAIL_IMAGE_SIZE - $newWidth, 2),
            intdiv(EMAIL_IMAGE_SIZE - $newHeight, 2),
            0,
            0,
            $newWidth,
            $newHeight,
            $width,
            $height
        );
    }

    // Scrittura in un file provvisorio e poi rinomina: chi arriva nello
    // stesso momento non legge mai un'immagine a metà.
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0700);
    }
    $temporary = @tempnam($cacheDir, 'new');
    if ($temporary === false) {
        http_response_code(503);
        exit;
    }
    $isLogo ? imagepng($image, $temporary, 9) : imagejpeg($image, $temporary, 85);
    rename($temporary, $cacheFile);
}

header('Content-Type: ' . ($isLogo ? 'image/png' : 'image/jpeg'));
header('Content-Length: ' . filesize($cacheFile));
header('Cache-Control: public, max-age=604800');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    readfile($cacheFile);
}
