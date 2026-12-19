import fs from 'node:fs';
import path from 'node:path';
import sharp from 'sharp';
import { PATHS, PROJECT_ROOT } from '../utils/paths.js';
import { H, SAFE, W } from '../templates/kit.js';
import { formatPrice } from '../utils/format.js';
import { sha256 } from './cutout.js';

const MIN_FONT_SIZE = 26;
const ASPECT_TOLERANCE = 0.012;

const parseColor = (css) => {
  const match = css.match(/rgba?\(([^)]+)\)/);
  const [r, g, b, a = 1] = match[1].split(/[ ,/]+/).map(Number);
  return { r, g, b, a };
};

const channel = (value) => {
  const v = value / 255;
  return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
};
const luminance = (r, g, b) => 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
const contrastRatio = (l1, l2) => (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);

const intersects = (a, b) => a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top;
const insideRect = (r, area) => r.left >= area.left - 0.5 && r.right <= area.right + 0.5 && r.top >= area.top - 0.5 && r.bottom <= area.bottom + 0.5;

/** Contrasto peggiore del testo rispetto allo sfondo realmente sottostante. */
function worstContrast(textItem, background) {
  const { data, info } = background;
  const { rect } = textItem;
  const color = parseColor(textItem.color);
  const samples = [];
  const stepX = Math.max(2, Math.floor(rect.width / 40));
  const stepY = Math.max(2, Math.floor(rect.height / 12));
  for (let y = Math.max(0, Math.floor(rect.top)); y < Math.min(info.height, Math.ceil(rect.bottom)); y += stepY) {
    for (let x = Math.max(0, Math.floor(rect.left)); x < Math.min(info.width, Math.ceil(rect.right)); x += stepX) {
      const i = (y * info.width + x) * info.channels;
      samples.push([data[i], data[i + 1], data[i + 2]]);
    }
  }
  if (samples.length === 0) return 21;
  const ratios = samples
    .map(([r, g, b]) => {
      // Colore del testo composto sul suo sfondo, come appare a video.
      const blend = (c, bg) => color.a * c + (1 - color.a) * bg;
      return contrastRatio(luminance(blend(color.r, r), blend(color.g, g), blend(color.b, b)), luminance(r, g, b));
    })
    .sort((a, b) => a - b);
  return ratios[Math.floor(ratios.length * 0.05)];
}

const projectRelative = (file) => path.relative(PROJECT_ROOT, file).split(path.sep).join('/');

/**
 * Controllo di ogni storia su dati misurati nel browser e sul PNG esportato,
 * confrontati di nuovo con la sorgente dati. Ogni controllo produce pass/fail e
 * il dettaglio finisce nel manifest e nella pagina di anteprima.
 */
export async function checkStory({ outputFile, layout, background, failedRequests, snapshot, items, expectedPrices = [] }) {
  const checks = [];
  const add = (name, pass, detail = '') => checks.push({ name, pass, detail });

  const meta = await sharp(outputFile).metadata();
  add('Dimensioni 1080 × 1920', meta.width === W && meta.height === H && meta.format === 'png', `${meta.width}×${meta.height} ${meta.format}`);
  const stats = await sharp(outputFile).stats();
  add('PNG integro e non vuoto', fs.statSync(outputFile).size > 50_000 && stats.channels[0].stdev > 4, `${Math.round(fs.statSync(outputFile).size / 1024)} KB`);
  add('Risorse caricate', failedRequests.length === 0, failedRequests.join(', '));

  const projectLogo = sha256(PATHS.logo);
  const logoOk = layout.logo.length === 1 && layout.logo.every((l) => {
    const onDisk = decodeURI(new URL(l.src).pathname).replace(/^\/([A-Za-z]:)/, '$1');
    const undistorted = Math.abs(l.rect.width / l.rect.height - l.naturalWidth / l.naturalHeight) < 0.02;
    return l.naturalWidth > 0 && undistorted && sha256(onDisk) === projectLogo;
  });
  add('Logo originale, non deformato', logoOk, projectRelative(PATHS.logo));
  add('Logo nell\'area sicura', layout.logo.every((l) => insideRect(l.rect, SAFE)));

  const distorted = layout.products.filter((p) => {
    if (p.naturalWidth === 0) return true;
    if (p.isPhoto) return false;
    const rendered = p.layoutWidth / p.layoutHeight;
    const natural = p.naturalWidth / p.naturalHeight;
    return Math.abs(rendered - natural) / natural > ASPECT_TOLERANCE;
  });
  add('Foto non deformate', layout.products.length > 0 && distorted.length === 0, distorted.map((p) => p.key).join(', '));

  const outsideProducts = layout.products.filter((p) => !insideRect(p.rect, SAFE));
  add('Prodotti nell\'area sicura', outsideProducts.length === 0, outsideProducts.map((p) => p.key).join(', '));

  const authenticity = items.flatMap((item) =>
    item.cutouts.map((cutout, index) => {
      const source = item.photos[index].sourceFile;
      const isOriginal = source.startsWith(path.join(PROJECT_ROOT, 'assets', 'images')) && sha256(source) === cutout.sourceSha256;
      const belongsToProduct = item.product.images.includes(item.photos[index].image);
      return { key: item.product.key, ok: isOriginal && belongsToProduct };
    }),
  );
  add('Foto originali del catalogo', authenticity.length > 0 && authenticity.every((a) => a.ok), authenticity.filter((a) => !a.ok).map((a) => a.key).join(', '));

  const texts = layout.texts.filter((t) => t.role !== 'decor');
  const decor = layout.texts.filter((t) => t.role === 'decor');

  const clipped = [...texts, ...decor].filter((t) => t.overflowX > 1 || !insideRect(t.rect, { left: 0, top: 0, right: W, bottom: H }));
  add('Nessun testo tagliato', clipped.length === 0, clipped.map((t) => t.text).join(' | '));

  const outsideSafe = texts.filter((t) => !insideRect(t.rect, SAFE));
  add('Testi nell\'area sicura', outsideSafe.length === 0, outsideSafe.map((t) => t.text).join(' | '));

  const small = texts.filter((t) => t.fontSize < MIN_FONT_SIZE);
  add('Testi leggibili su smartphone', small.length === 0, small.map((t) => `${t.text} (${t.fontSize}px)`).join(' | '));

  const lowContrast = texts
    .map((t) => ({ t, ratio: worstContrast(t, background) }))
    .filter(({ t, ratio }) => ratio < (t.fontSize >= 40 ? 3 : 4.5));
  add('Contrasto dei testi', lowContrast.length === 0, lowContrast.map(({ t, ratio }) => `${t.text} (${ratio.toFixed(1)}:1)`).join(' | '));

  const prices = texts.filter((t) => ['price', 'old-price', 'offer-price', 'discount'].includes(t.role));
  const overlappingPrice = prices.filter((t) => layout.products.some((p) => intersects(t.rect, p.rect)));
  add('Prezzi non sovrapposti ai prodotti', overlappingPrice.length === 0, overlappingPrice.map((t) => t.text).join(' | '));

  const byKey = new Map(snapshot.products.map((p) => [p.key, p]));
  const wrong = [];
  for (const t of prices.filter((p) => p.role === 'price')) {
    const product = byKey.get(t.productKey);
    if (!product || t.text !== formatPrice(product.price)) wrong.push(`${t.text} ≠ ${product ? formatPrice(product.price) : 'prodotto non trovato'}`);
  }
  for (const expected of expectedPrices.filter((p) => p.role !== 'discount')) {
    const found = texts.some((t) => t.role === expected.role && t.text.includes(formatPrice(expected.value)));
    if (!found) wrong.push(`${expected.role} ${formatPrice(expected.value)} assente`);
  }
  for (const expected of expectedPrices.filter((p) => p.role === 'discount')) {
    const found = texts.some((t) => t.role === 'discount' && t.text === `-${expected.percent}%`);
    if (!found) wrong.push(`sconto -${expected.percent}% assente`);
  }
  add('Prezzi uguali alla sorgente', prices.length > 0 && wrong.length === 0, wrong.join(' | '));

  return { checks, passed: checks.every((c) => c.pass) };
}
