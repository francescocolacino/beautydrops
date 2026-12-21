<?php
/**
 * Decorazioni di Natale del sito pubblico: neve, sciarpa sul logo, lucine
 * sotto l'header, neve e abeti sul footer. Si aggiungono sopra la grafica di
 * sempre (stili in assets/css/christmas.css) e si accendono e spengono da
 * sole: dall'8 dicembre al 6 gennaio, ora italiana.
 */

const CHRISTMAS_FIRST_DAY = '12-08';
const CHRISTMAS_LAST_DAY = '01-06';

function christmas_is_on(?DateTimeImmutable $now = null): bool
{
    $day = ($now ?? new DateTimeImmutable('now', new DateTimeZone('Europe/Rome')))->format('m-d');
    return $day >= CHRISTMAS_FIRST_DAY || $day <= CHRISTMAS_LAST_DAY;
}

/** Una decorazione pronta da stampare, o niente fuori stagione. */
function christmas(string $piece): string
{
    if (!christmas_is_on()) {
        return '';
    }
    return match ($piece) {
        'styles' => '<link rel="stylesheet" href="' . url('assets/css/christmas.css') . '">',
        'snow' => christmas_snow(),
        'scarf' => CHRISTMAS_SCARF,
        'lights' => '<div class="xmas-lights" aria-hidden="true"></div>',
        'footer' => CHRISTMAS_FOOTER,
    };
}

/**
 * Pochi fiocchi, sparsi ma sempre uguali: ogni pagina si apre con la neve già
 * in volo. Uno su quattro è un cristallo, gli altri sono puntini.
 */
function christmas_snow(): string
{
    $flakes = '';
    for ($i = 0; $i < 24; $i++) {
        $duration = 13 + ($i * 7) % 11;
        $flakes .= sprintf(
            '<i%s style="--x:%d%%;--size:%spx;--fall:%ds;--delay:-%ds;--sway:%dpx"></i>',
            $i % 4 === 0 ? ' class="is-crystal"' : '',
            ($i * 37 + 5) % 100,
            $i % 4 === 0 ? 12 + $i % 3 * 3 : 2 + $i % 4 * 1.5,
            $duration,
            ($i * 5) % $duration,
            10 + ($i * 3) % 16
        );
    }
    return '<div class="xmas-snow" aria-hidden="true">' . $flakes . '</div>';
}

/**
 * Sciarpa attorno alla goccia del logo. Il disegno usa le stesse misure del
 * file del logo (1942x809), quindi basta sovrapporlo. Righe e coste sono
 * tratteggi dello stesso tracciato, larghi quanto la lana.
 */
const CHRISTMAS_SCARF = <<<'SVG'
<svg class="xmas-scarf" viewBox="0 0 1942 809" fill="none" aria-hidden="true">
  <g class="xmas-scarf-tail is-back">
    <path class="wool-dark" d="M424 262C474 296 500 336 514 392" stroke-width="66"/>
    <path class="stripe" d="M424 262C474 296 500 336 514 392" stroke-width="66" stroke-dasharray="17 26" stroke-dashoffset="-62"/>
    <path class="fringe" d="m486 398 5 27m9-30 5 28m9-31 5 28m9-32 5 28"/>
  </g>
  <g class="xmas-scarf-tail">
    <path class="wool" d="M404 268C420 334 396 390 412 470" stroke-width="74"/>
    <path class="rib" d="M404 268C420 334 396 390 412 470" stroke-width="74"/>
    <path class="stripe" d="M404 268C420 334 396 390 412 470" stroke-width="74" stroke-dasharray="19 27" stroke-dashoffset="-88"/>
    <path class="fringe" d="m381 477 3 30m13-32 3 31m13-33 4 31m13-33 4 30"/>
  </g>
  <path class="shade" d="M252 288Q345 352 450 286" stroke-width="16"/>
  <path class="band" d="M270 202Q345 254 436 198 462 232 452 276 345 338 250 278 240 236 270 202Z"/>
  <path class="rib" d="M260 240Q345 296 450 236" stroke-width="74"/>
  <path class="stripe" d="M260 240Q345 296 450 236" stroke-width="74" stroke-dasharray="17 27" stroke-dashoffset="-16"/>
  <rect class="knot" x="366" y="208" width="78" height="90" rx="28" transform="rotate(-8 404 254)"/>
  <path class="rib" d="M396 212Q410 254 408 298" stroke-width="60"/>
</svg>
SVG;

/** Neve posata sul bordo del footer, con tre piccoli abeti. */
const CHRISTMAS_FOOTER = <<<'SVG'
<div class="xmas-footer" aria-hidden="true">
  <svg class="xmas-trees" viewBox="0 0 150 80">
    <g class="tree" transform="translate(28 34) scale(.62)"><path d="M30 0 48 26H40L54 48H44L60 72H0L16 48H6L20 26H12Z"/><path class="snow" d="M30 0 41 16q-5 4-10 0-5 5-11 0ZM12 26l5-6q6 6 12 1 7 5 13-2l6 7-8 0-20 0ZM6 48l6-9q8 7 17 1 10 7 18-2l7 10H44 16Z"/></g>
    <g class="tree" transform="translate(98 42) scale(.5)"><path d="M30 0 48 26H40L54 48H44L60 72H0L16 48H6L20 26H12Z"/><path class="snow" d="M30 0 41 16q-5 4-10 0-5 5-11 0ZM12 26l5-6q6 6 12 1 7 5 13-2l6 7-8 0-20 0ZM6 48l6-9q8 7 17 1 10 7 18-2l7 10H44 16Z"/></g>
    <g class="tree is-front" transform="translate(56 12) scale(.92)"><path d="M30 0 48 26H40L54 48H44L60 72H0L16 48H6L20 26H12Z"/><path class="snow" d="M30 0 41 16q-5 4-10 0-5 5-11 0ZM12 26l5-6q6 6 12 1 7 5 13-2l6 7-8 0-20 0ZM6 48l6-9q8 7 17 1 10 7 18-2l7 10H44 16Z"/></g>
    <path class="star" d="M83.600 1c.7 5.200 2.300 6.800 7.500 7.500-5.200.7-6.800 2.300-7.500 7.500-.7-5.200-2.300-6.800-7.500-7.500 5.200-.7 6.800-2.300 7.500-7.500Z"/>
  </svg>
  <svg class="xmas-drift" viewBox="0 0 1200 40" preserveAspectRatio="none"><path d="M0 26C60 24 90 8 180 9s120 11 210 8S540 2 640 4s120 13 220 11 130-9 200-7 90 16 140 18c-60 6-120 3-190 6s-110 6-190 3-130-7-220-3-150 6-240 2-140-6-210-3S50 32 0 26Z"/></svg>
</div>
SVG;
