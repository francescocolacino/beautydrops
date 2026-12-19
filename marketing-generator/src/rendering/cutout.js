import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import sharp from 'sharp';
import { PATHS, ensureDir } from '../utils/paths.js';

/**
 * Scontorno delle foto originali del catalogo.
 *
 * Il modello produce SOLO una maschera di trasparenza: i pixel del prodotto
 * (etichette, forma, colori, logo del produttore) restano quelli del file
 * originale. Nessun contenuto viene generato o ridisegnato.
 * Il risultato è messo in cache in assets/processed/ con una chiave che dipende
 * dal contenuto del file sorgente e dalle opzioni: se la foto cambia, lo
 * scontorno viene rifatto da solo.
 */

const CUTOUT_VERSION = 5;
const WORK_LONG_SIDE = 1600;

export const sha256 = (file) => crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');

let removeBackgroundFn = null;
async function getRemover() {
  if (!removeBackgroundFn) {
    const mod = await import('@imgly/background-removal-node');
    removeBackgroundFn = mod.removeBackground;
  }
  return removeBackgroundFn;
}

/** Rimuove dalla foto ciò che non è prodotto: etichette di tonalità, riflessi, margini. */
function cropRegion(meta, crop = {}) {
  const left = Math.round(meta.width * (crop.left ?? 0));
  const top = Math.round(meta.height * (crop.top ?? 0));
  const right = Math.round(meta.width * (crop.right ?? 0));
  const bottom = Math.round(meta.height * (crop.bottom ?? 0));
  return { left, top, width: meta.width - left - right, height: meta.height - top - bottom };
}

async function normalizeSource(sourcePath, crop) {
  const meta = await sharp(sourcePath).rotate().metadata();
  const region = cropRegion(meta, crop);
  const longSide = Math.max(region.width, region.height);
  const scale = longSide < WORK_LONG_SIDE ? WORK_LONG_SIDE / longSide : 1;
  // Lo scontorno lavora meglio su una dimensione stabile: ingrandire con
  // Lanczos è un semplice ridimensionamento, non aggiunge contenuto.
  return sharp(sourcePath)
    .rotate()
    .extract(region)
    .resize({
      width: Math.round(region.width * scale),
      height: Math.round(region.height * scale),
      kernel: 'lanczos3',
    })
    .removeAlpha()
    .toColourspace('srgb')
    .png()
    .toBuffer();
}

async function maskFromModel(pngBuffer) {
  const removeBackground = await getRemover();
  const blob = new Blob([pngBuffer], { type: 'image/png' });
  const result = await removeBackground(blob, { model: 'medium', output: { format: 'image/png', quality: 1 } });
  const output = Buffer.from(await result.arrayBuffer());
  return sharp(output).ensureAlpha().extractChannel('alpha').raw().toBuffer({ resolveWithObject: true });
}

/**
 * Sfondo chiaro uniforme: stima il colore dello sfondo dal bordo e costruisce la
 * maschera per distanza colore, riempiendo solo la regione collegata al bordo.
 * In questo modo le parti chiare interne al prodotto restano opache.
 */
function maskFromLightBackground(rgb, width, height, { tolerance = 16, softness = 34 } = {}) {
  const channels = rgb.length / (width * height);
  const samples = [];
  const push = (x, y) => {
    const i = (y * width + x) * channels;
    samples.push([rgb[i], rgb[i + 1], rgb[i + 2]]);
  };
  for (let x = 0; x < width; x += 3) { push(x, 0); push(x, height - 1); }
  for (let y = 0; y < height; y += 3) { push(0, y); push(width - 1, y); }
  const median = (k) => samples.map((s) => s[k]).sort((a, b) => a - b)[samples.length >> 1];
  const bg = [median(0), median(1), median(2)];

  const distance = new Float32Array(width * height);
  for (let p = 0; p < width * height; p++) {
    const i = p * channels;
    const dr = rgb[i] - bg[0];
    const dg = rgb[i + 1] - bg[1];
    const db = rgb[i + 2] - bg[2];
    distance[p] = Math.sqrt(dr * dr + dg * dg + db * db);
  }

  const reached = new Uint8Array(width * height);
  const stack = [];
  const seed = (p) => {
    if (!reached[p] && distance[p] <= tolerance + softness) { reached[p] = 1; stack.push(p); }
  };
  for (let x = 0; x < width; x++) { seed(x); seed((height - 1) * width + x); }
  for (let y = 0; y < height; y++) { seed(y * width); seed(y * width + width - 1); }
  while (stack.length) {
    const p = stack.pop();
    const x = p % width;
    const y = (p - x) / width;
    if (x > 0) seed(p - 1);
    if (x < width - 1) seed(p + 1);
    if (y > 0) seed(p - width);
    if (y < height - 1) seed(p + width);
  }

  const alpha = new Uint8Array(width * height);
  for (let p = 0; p < width * height; p++) {
    if (!reached[p]) { alpha[p] = 255; continue; }
    const t = (distance[p] - tolerance) / softness;
    alpha[p] = Math.round(255 * Math.min(1, Math.max(0, t)));
  }
  return { alpha, bg };
}

/** Toglie l'alone del vecchio sfondo dai soli pixel di bordo semitrasparenti. */
function decontaminate(rgba, width, height, bg) {
  for (let p = 0; p < width * height; p++) {
    const i = p * 4;
    const a = rgba[i + 3] / 255;
    if (a <= 0.02 || a >= 0.98) continue;
    for (let c = 0; c < 3; c++) {
      rgba[i + c] = Math.max(0, Math.min(255, Math.round((rgba[i + c] - (1 - a) * bg[c]) / a)));
    }
  }
}

/** Contrasto sulla maschera del modello: elimina i residui deboli (ombre) e rende pieno l'interno. */
const levelsModel = (value) => Math.round(255 * Math.min(1, Math.max(0, (value - 30) / 190)));

/**
 * Maschera disegnata da forme geometriche in coordinate relative alla foto:
 * serve per i flaconi in acrilico trasparente su sfondo bianco, che nessuna
 * maschera automatica separa dallo sfondo.
 */
async function maskFromShapes(shapes, width, height, crop = {}) {
  const left = crop.left ?? 0;
  const top = crop.top ?? 0;
  const spanX = 1 - left - (crop.right ?? 0);
  const spanY = 1 - top - (crop.bottom ?? 0);
  const toX = (v) => ((v - left) / spanX) * width;
  const toY = (v) => ((v - top) / spanY) * height;
  const body = shapes.map((shape) => {
    if (shape.points) {
      const points = shape.points.map(([x, y]) => `${toX(x).toFixed(1)},${toY(y).toFixed(1)}`).join(' ');
      return `<polygon points="${points}" fill="#fff"/>`;
    }
    const x = toX(shape.x0);
    const y = toY(shape.y0);
    const w = toX(shape.x1) - x;
    const h = toY(shape.y1) - y;
    const r = (shape.r ?? 0) * width;
    return `<rect x="${x.toFixed(1)}" y="${y.toFixed(1)}" width="${w.toFixed(1)}" height="${h.toFixed(1)}" rx="${r.toFixed(1)}" fill="#fff"/>`;
  }).join('');
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}"><rect width="100%" height="100%" fill="#000"/>${body}</svg>`;
  const { data } = await sharp(Buffer.from(svg)).blur(0.7).removeAlpha().extractChannel(0).raw().toBuffer({ resolveWithObject: true });
  return data;
}

function alphaBounds(rgba, width, height, threshold = 24) {
  let minX = width, minY = height, maxX = -1, maxY = -1;
  for (let y = 0; y < height; y++) {
    for (let x = 0; x < width; x++) {
      if (rgba[(y * width + x) * 4 + 3] > threshold) {
        if (x < minX) minX = x;
        if (x > maxX) maxX = x;
        if (y < minY) minY = y;
        if (y > maxY) maxY = y;
      }
    }
  }
  return maxX < 0 ? null : { left: minX, top: minY, width: maxX - minX + 1, height: maxY - minY + 1 };
}

/**
 * @param {string} sourcePath foto originale del catalogo
 * @param {{crop?:object, method?:'auto'|'model'|'light'|'shapes', shapes?:Array, tolerance?:number, softness?:number, slug:string}} options
 * @returns {Promise<{file:string,width:number,height:number,sourceSha256:string,method:string}>}
 */
export async function getCutout(sourcePath, options) {
  ensureDir(PATHS.processed);
  const { crop = {}, method = 'auto', shapes, tolerance, softness, slug } = options;
  const sourceSha256 = sha256(sourcePath);
  const key = crypto
    .createHash('sha256')
    .update(JSON.stringify({ sourceSha256, crop, method, shapes, tolerance, softness, v: CUTOUT_VERSION }))
    .digest('hex')
    .slice(0, 12);
  const file = path.join(PATHS.processed, `${slug}-${key}.png`);
  const metaFile = `${file}.json`;

  if (fs.existsSync(file) && fs.existsSync(metaFile)) {
    return { file, ...JSON.parse(fs.readFileSync(metaFile, 'utf8')) };
  }

  const normalized = await normalizeSource(sourcePath, crop);
  const { data: rgb, info } = await sharp(normalized).removeAlpha().raw().toBuffer({ resolveWithObject: true });
  const { width, height } = info;

  const rgba = Buffer.alloc(width * height * 4);
  for (let p = 0; p < width * height; p++) {
    rgba[p * 4] = rgb[p * 3];
    rgba[p * 4 + 1] = rgb[p * 3 + 1];
    rgba[p * 4 + 2] = rgb[p * 3 + 2];
  }

  let usedMethod = method;
  let bg = [255, 255, 255];
  let edgeCleanup = true;
  if (method === 'shapes') {
    const mask = await maskFromShapes(shapes, width, height, crop);
    for (let p = 0; p < width * height; p++) rgba[p * 4 + 3] = mask[p];
    edgeCleanup = false;
  } else if (method === 'light') {
    const m = maskFromLightBackground(rgb, width, height, { tolerance, softness });
    bg = m.bg;
    for (let p = 0; p < width * height; p++) rgba[p * 4 + 3] = m.alpha[p];
  } else {
    const model = await maskFromModel(normalized);
    if (model.info.width !== width || model.info.height !== height) {
      throw new Error(`Maschera di dimensione inattesa per ${sourcePath}`);
    }
    if (method === 'auto') {
      // Sfondo chiaro: il modello decide cosa è prodotto (le zone bianche
      // interne restano piene), la distanza colore rifinisce solo il contorno.
      const m = maskFromLightBackground(rgb, width, height, { tolerance, softness });
      bg = m.bg;
      for (let p = 0; p < width * height; p++) {
        const value = levelsModel(model.data[p]);
        rgba[p * 4 + 3] = value >= 245 ? 255 : Math.min(m.alpha[p], value);
      }
    } else {
      edgeCleanup = false;
      for (let p = 0; p < width * height; p++) rgba[p * 4 + 3] = levelsModel(model.data[p]);
    }
  }

  if (edgeCleanup) decontaminate(rgba, width, height, bg);

  const bounds = alphaBounds(rgba, width, height);
  if (!bounds) throw new Error(`Scontorno vuoto per ${sourcePath}`);

  const result = await sharp(rgba, { raw: { width, height, channels: 4 } })
    .extract(bounds)
    .png({ compressionLevel: 8 })
    .toBuffer({ resolveWithObject: true });

  fs.writeFileSync(file, result.data);
  const meta = { width: result.info.width, height: result.info.height, sourceSha256, method: usedMethod };
  fs.writeFileSync(metaFile, JSON.stringify(meta));
  return { file, ...meta };
}

/**
 * Foto inserita intera (non scontornabile, per esempio uno scatto lifestyle):
 * solo ritaglio dei margini, nessun altro intervento sui pixel.
 */
export async function getPhoto(sourcePath, { crop = {}, slug }) {
  ensureDir(PATHS.processed);
  const sourceSha256 = sha256(sourcePath);
  const key = crypto.createHash('sha256').update(JSON.stringify({ sourceSha256, crop, v: CUTOUT_VERSION })).digest('hex').slice(0, 12);
  const file = path.join(PATHS.processed, `${slug}-photo-${key}.png`);
  const meta = await sharp(sourcePath).rotate().metadata();
  const region = cropRegion(meta, crop);
  if (!fs.existsSync(file)) {
    await sharp(sourcePath).rotate().extract(region).png({ compressionLevel: 8 }).toFile(file);
  }
  return { file, width: region.width, height: region.height, sourceSha256, method: 'photo' };
}
