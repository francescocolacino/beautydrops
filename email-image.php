<?php
/**
 * Immagini che si vedono fuori dal sito: nelle mail della newsletter
 * (includes/newsletter.php) e nell'anteprima dei link condivisi su WhatsApp e
 * Instagram (share_tags() in includes/functions.php).
 *   ?id=12          foto del prodotto, JPEG quadrato con il fondo bianco fuso
 *                   nel rosa lilla del sito. Diversi programmi di posta non
 *                   leggono i WebP e nessuno supporta il "multiply" delle pagine.
 *   ?logo=1         logo in PNG trasparente, più leggero dell'originale.
 *   ?share=1&id=12  foto del prodotto in formato anteprima, JPEG 1200x630.
 *   ?share=1        logo sul lilla dell'header, per tutte le altre pagine.
 *
 * Il risultato resta nella cartella temporanea del server: una campagna fa
 * aprire le stesse immagini da tutti gli iscritti negli stessi minuti.
 */
require_once __DIR__ . '/includes/db.php';

const EMAIL_IMAGE_SIZE = 480;
const EMAIL_IMAGE_LOGO_WIDTH = 440;
/** Misura consigliata per le anteprime dei link. */
const SHARE_IMAGE_WIDTH = 1200;
const SHARE_IMAGE_HEIGHT = 630;
/** Da cambiare se cambia l'aspetto delle immagini, per rifare le copie. */
const EMAIL_IMAGE_VERSION = 4;

function email_image_not_found(): never
{
    http_response_code(404);
    exit;
}

/** Vero se i quattro angoli della foto sono bianchi (o trasparenti), almeno quanto $min. */
function email_image_has_white_background(GdImage $image, int $min = 238): bool
{
    [$right, $bottom] = [imagesx($image) - 1, imagesy($image) - 1];
    foreach ([[0, 0], [$right, 0], [0, $bottom], [$right, $bottom]] as [$x, $y]) {
        $color = imagecolorsforindex($image, imagecolorat($image, $x, $y));
        if ($color['alpha'] < 100 && min($color['red'], $color['green'], $color['blue']) < $min) {
            return false;
        }
    }
    return true;
}

/** Sfumatura verticale fra due colori "rrggbb", su tutta l'immagine. */
function email_image_gradient(GdImage $image, string $top, string $bottom): void
{
    [$from, $to] = [array_map('hexdec', str_split($top, 2)), array_map('hexdec', str_split($bottom, 2))];
    $last = imagesy($image) - 1;
    for ($y = 0; $y <= $last; $y++) {
        $mix = fn(int $channel) => (int) round($from[$channel] + ($to[$channel] - $from[$channel]) * $y / $last);
        imageline($image, 0, $y, imagesx($image) - 1, $y, imagecolorallocate($image, $mix(0), $mix(1), $mix(2)));
    }
}

/** Copia la foto al centro dell'immagine, ingrandita o ridotta di $scale. */
function email_image_place(GdImage $image, GdImage $photo, float $scale): void
{
    [$width, $height] = [(int) ceil(imagesx($photo) * $scale), (int) ceil(imagesy($photo) * $scale)];
    imagecopyresampled(
        $image,
        $photo,
        intdiv(imagesx($image) - $width, 2),
        intdiv(imagesy($image) - $height, 2),
        0,
        0,
        $width,
        $height,
        imagesx($photo),
        imagesy($photo)
    );
}

/** Angoli tondi: fuori dal raggio la foto diventa trasparente, con il bordo ammorbidito. */
function email_image_round(GdImage $photo, int $radius): void
{
    imagealphablending($photo, false);
    [$right, $bottom] = [imagesx($photo) - 1, imagesy($photo) - 1];
    for ($y = 0; $y < $radius; $y++) {
        for ($x = 0; $x < $radius; $x++) {
            $outside = hypot($radius - $x - 0.5, $radius - $y - 0.5) - $radius + 0.5;
            if ($outside <= 0) {
                continue;
            }
            $alpha = (int) round(127 * min(1, $outside));
            foreach ([[$x, $y], [$right - $x, $y], [$x, $bottom - $y], [$right - $x, $bottom - $y]] as [$px, $py]) {
                $color = imagecolorsforindex($photo, imagecolorat($photo, $px, $py));
                imagesetpixel($photo, $px, $py, imagecolorallocatealpha($photo, $color['red'], $color['green'], $color['blue'], max($alpha, $color['alpha'])));
            }
        }
    }
}

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

$isShare = ($_GET['share'] ?? '') === '1';
$isLogo = $isShare ? !isset($_GET['id']) : ($_GET['logo'] ?? '') === '1';
$isPng = $isLogo && !$isShare;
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
$cacheFile = $cacheDir . '/' . sha1(EMAIL_IMAGE_VERSION . '|' . ($isShare ? 'share|' : '') . $file . '|' . filemtime($file) . '|' . filesize($file))
    . ($isPng ? '.png' : '.jpg');

if (!is_file($cacheFile)) {
    $source = @imagecreatefromstring((string) file_get_contents($file));
    if (!$source) {
        email_image_not_found();
    }
    [$width, $height] = [imagesx($source), imagesy($source)];
    if ($isPng) {
        $newWidth = EMAIL_IMAGE_LOGO_WIDTH;
        $newHeight = (int) round($height * $newWidth / $width);
        $image = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagecopyresampled($image, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
    } elseif ($isLogo) {
        $image = imagecreatetruecolor(SHARE_IMAGE_WIDTH, SHARE_IMAGE_HEIGHT);
        email_image_gradient($image, '7a669b', '574672');
        email_image_place($image, $source, 820 / $width);
    } elseif ($isShare) {
        // Foto intera al centro: chi ritaglia l'anteprima in un quadrato (a
        // volte WhatsApp) prende comunque tutto il prodotto.
        $image = imagecreatetruecolor(SHARE_IMAGE_WIDTH, SHARE_IMAGE_HEIGHT);
        email_image_gradient($image, 'fbf0f5', 'e0d0ec');
        $scale = min(SHARE_IMAGE_WIDTH / $width, SHARE_IMAGE_HEIGHT / $height) * 0.92;
        if (email_image_has_white_background($source, 250)) {
            imagelayereffect($image, IMG_EFFECT_MULTIPLY);
        } else {
            // Foto con uno sfondo suo: ad angoli tondi, come una card del sito.
            $source = imagescale($source, (int) round($width * $scale), (int) round($height * $scale), IMG_BICUBIC);
            email_image_round($source, 34);
            $scale = 1.0;
        }
        email_image_place($image, $source, $scale);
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
        email_image_place($image, $source, $scale);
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
    $isPng ? imagepng($image, $temporary, 9) : imagejpeg($image, $temporary, 85);
    rename($temporary, $cacheFile);
}

header('Content-Type: ' . ($isPng ? 'image/png' : 'image/jpeg'));
header('Content-Length: ' . filesize($cacheFile));
header('Cache-Control: public, max-age=604800');
header('X-Content-Type-Options: nosniff');
if (!$isShare) {
    header('X-Robots-Tag: noindex');
}
if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    readfile($cacheFile);
}
