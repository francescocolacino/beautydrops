import fs from 'node:fs';
import path from 'node:path';
import { PATHS, toFileUrl } from '../utils/paths.js';
import { escapeHtml, formatPrice } from '../utils/format.js';

export const W = 1080;
export const H = 1920;

/** Area sicura delle Instagram Stories: fuori restano solo sfondi e superfici. */
export const SAFE = { top: 250, bottom: 1600, left: 64, right: 1016 };

const FONT_FACES = [
  ['Playfair Display', 'playfair-display', 400, 'normal'],
  ['Playfair Display', 'playfair-display', 500, 'normal'],
  ['Playfair Display', 'playfair-display', 600, 'normal'],
  ['Playfair Display', 'playfair-display', 400, 'italic'],
  ['Playfair Display', 'playfair-display', 500, 'italic'],
  ['Poppins', 'poppins', 300, 'normal'],
  ['Poppins', 'poppins', 400, 'normal'],
  ['Poppins', 'poppins', 500, 'normal'],
  ['Poppins', 'poppins', 600, 'normal'],
];

let fontCss = null;

/** Font del sito incorporati nell'HTML: il rendering non dipende dalla rete. */
function fontFaces() {
  if (fontCss) return fontCss;
  fontCss = FONT_FACES.map(([family, pkg, weight, style]) => {
    const file = path.join(PATHS.fonts, pkg, 'files', `${pkg}-latin-${weight}-${style}.woff2`);
    const data = fs.readFileSync(file).toString('base64');
    return `@font-face{font-family:'${family}';font-weight:${weight};font-style:${style};src:url(data:font/woff2;base64,${data}) format('woff2');}`;
  }).join('\n');
  return fontCss;
}

const GRAIN = `url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='320' height='320'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.9' numOctaves='2' seed='4' stitchTiles='stitch'/%3E%3CfeColorMatrix values='0 0 0 0 .5 0 0 0 0 .5 0 0 0 0 .5 0 0 0 .55 0'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E")`;

export function page({ css, body }) {
  return `<!doctype html><html lang="it"><head><meta charset="utf-8"><style>
${fontFaces()}
*{box-sizing:border-box;margin:0;padding:0}
html,body{width:${W}px;height:${H}px;overflow:hidden}
body{position:relative;font-family:'Poppins',sans-serif;-webkit-font-smoothing:antialiased;text-rendering:geometricPrecision}
.stage{position:absolute;inset:0;overflow:hidden}
.abs{position:absolute}
.serif{font-family:'Playfair Display',serif;font-feature-settings:'lnum' 1,'kern' 1}
.t{position:absolute;white-space:nowrap}
.t.wrap{white-space:normal}
.logo{position:absolute;display:block;z-index:30}
.grain{position:absolute;inset:0;background-image:${GRAIN};opacity:.16;mix-blend-mode:soft-light;pointer-events:none;z-index:90}
.product{position:absolute;display:block}
.contact{position:absolute;border-radius:50%;filter:blur(14px);pointer-events:none}
.cta{position:absolute;border-radius:999px;display:flex;align-items:center;justify-content:center}
.cta span{position:static;white-space:nowrap}
${css}
</style></head><body><div class="stage">${body}<div class="grain"></div></div></body></html>`;
}

/** Testo controllato dal QA: posizione, ritaglio, area sicura e contrasto. */
export function text(role, content, style, { cls = '', attrs = '' } = {}) {
  return `<div class="t ${cls}" data-role="${role}" style="${style}" ${attrs}>${escapeHtml(content)}</div>`;
}

/** Prezzo legato al prodotto: il QA lo confronta di nuovo con la sorgente dati. */
export function price(value, style, { cls = '', productKey = '', role = 'price' } = {}) {
  return text(role, formatPrice(value), style, {
    cls: `serif ${cls}`,
    attrs: `data-product-key="${escapeHtml(productKey)}" data-price="${value}"`,
  });
}

export function logo({ top, left, width }) {
  const height = (width * 809) / 1942;
  return `<img class="logo" data-qa="logo" src="${toFileUrl(PATHS.logo)}" style="top:${top}px;left:${left}px;width:${width}px;height:${height}px" alt="Beauty Drops">`;
}

/**
 * Colloca una foto scontornata senza deformarla: entra nel riquadro massimo
 * mantenendo le proporzioni ed è appoggiata alla linea di base `bottom`.
 */
export function placeProduct(item, { cx, bottom, maxW, maxH, z = 10, shadow = 'none', rotate = 0, contact = null, reflect = false, photoIndex = 0 }) {
  const photo = item.cutouts[photoIndex];
  const scale = Math.min(maxW / photo.width, maxH / photo.height);
  const width = Math.round(photo.width * scale);
  const height = Math.round(photo.height * scale);
  const left = Math.round(cx - width / 2);
  const top = Math.round(bottom - height);
  const transform = rotate ? `transform:rotate(${rotate}deg);transform-origin:50% 100%;` : '';
  let html = '';
  if (contact) {
    const cw = Math.round(width * (contact.scaleX ?? 0.92));
    const ch = contact.height ?? 26;
    html += `<div class="contact" style="left:${Math.round(cx - cw / 2)}px;top:${bottom - ch / 2 + (contact.dy ?? 0)}px;width:${cw}px;height:${ch}px;background:${contact.color};z-index:${z - 1}"></div>`;
  }
  if (reflect) {
    html += `<img class="product" src="${toFileUrl(photo.file)}" alt="" style="left:${left}px;top:${bottom + 2}px;width:${width}px;height:${height}px;transform:scaleY(-1);-webkit-mask-image:linear-gradient(to top,rgba(0,0,0,.26),transparent 42%);z-index:${z - 1}">`;
  }
  html += `<img class="product" data-qa="product" data-product-key="${escapeHtml(item.product.key)}" data-natural-w="${photo.width}" data-natural-h="${photo.height}" src="${toFileUrl(photo.file)}" alt="${escapeHtml(item.display)}" style="left:${left}px;top:${top}px;width:${width}px;height:${height}px;z-index:${z};filter:${shadow};${transform}">`;
  return html;
}

/** Sfera lucida, usata come goccia di luce coerente con il logo. */
export function sphere({ cx, cy, r, light, mid, dark, z = 3 }) {
  return `<div class="abs" style="left:${cx - r}px;top:${cy - r}px;width:${r * 2}px;height:${r * 2}px;border-radius:50%;z-index:${z};background:radial-gradient(circle at 34% 28%,#fff 0,${light} 16%,${mid} 52%,${dark} 100%);box-shadow:${Math.round(r * 0.14)}px ${Math.round(r * 0.24)}px ${Math.round(r * 0.6)}px rgba(90,40,70,.22)"></div>`;
}

/** Scintilla a quattro punte: riprende la stella del logo. */
export function sparkle({ cx, cy, size, color = '#fff', opacity = 1, z = 6 }) {
  return `<svg class="abs" viewBox="0 0 100 100" style="left:${cx - size / 2}px;top:${cy - size / 2}px;width:${size}px;height:${size}px;opacity:${opacity};z-index:${z}"><path d="M50 0C53 34 66 47 100 50 66 53 53 66 50 100 47 66 34 53 0 50 34 47 47 34 50 0Z" fill="${color}"/></svg>`;
}

/** Foto rettangolare ritagliata in una forma; object-fit:cover non deforma mai. */
export function placePhoto(item, { left, top, width, height, radius = '0', z = 10, border = 'none', shadow = 'none', photoIndex = 0, position = 'center' }) {
  const photo = item.cutouts[photoIndex];
  return `<img class="product" data-qa="product" data-mode="photo" data-product-key="${escapeHtml(item.product.key)}" src="${toFileUrl(photo.file)}" alt="${escapeHtml(item.display)}" style="left:${left}px;top:${top}px;width:${width}px;height:${height}px;object-fit:cover;object-position:${position};border-radius:${radius};border:${border};box-shadow:${shadow};z-index:${z}">`;
}

/** Piedistallo cilindrico: corpo con luce laterale e piano superiore ellittico. */
export function cylinder({ cx, top, width, height, rimHeight = 54, body, rim, z = 4, shadow = 'none' }) {
  const left = Math.round(cx - width / 2);
  return `
  <div class="abs" style="left:${left}px;top:${top + rimHeight / 2}px;width:${width}px;height:${height}px;z-index:${z};border-radius:0 0 50% 50%/0 0 ${rimHeight / 2}px ${rimHeight / 2}px;background:${body};box-shadow:${shadow}"></div>
  <div class="abs" style="left:${left}px;top:${top}px;width:${width}px;height:${rimHeight}px;z-index:${z + 1};border-radius:50%;background:${rim};box-shadow:inset 0 -3px 8px rgba(120,70,110,.18),inset 0 2px 3px rgba(255,255,255,.75)"></div>`;
}

/** Luce di finestra sul fondale: rettangoli sfocati in soft-light. */
export function windowLight({ angle = -22, top = 0, left = 0, width = 1500, height = 1800, opacity = 0.55, z = 2 }) {
  return `<div class="abs" style="left:${left}px;top:${top}px;width:${width}px;height:${height}px;z-index:${z};transform:rotate(${angle}deg);transform-origin:0 0;mix-blend-mode:soft-light;opacity:${opacity};filter:blur(26px);background:linear-gradient(90deg,transparent 0 6%,#fff 6% 26%,transparent 26% 31%,#fff 31% 51%,transparent 51% 56%,#fff 56% 76%,transparent 76%)"></div>`;
}

export const SLOGAN = 'Your daily drops of confidence';

/** Firma tono su tono nella fascia coperta dall'interfaccia: solo decorativa. */
export function signature({ color, top = 1672, z = 21 }) {
  return `<div class="t serif" data-role="decor" style="left:0;width:${W}px;text-align:center;top:${top}px;font-style:italic;font-weight:500;font-size:150px;line-height:1.2;letter-spacing:.01em;color:${color};z-index:${z}">Beauty Drops</div>`;
}
