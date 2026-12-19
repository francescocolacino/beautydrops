import path from 'node:path';
import fs from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));

export const GENERATOR_ROOT = path.resolve(here, '..', '..');
export const PROJECT_ROOT = path.resolve(GENERATOR_ROOT, '..');

export const PATHS = {
  snapshot: path.join(GENERATOR_ROOT, 'catalog-snapshot.json'),
  manifest: path.join(GENERATOR_ROOT, 'manifest.json'),
  processed: path.join(GENERATOR_ROOT, 'assets', 'processed'),
  backgrounds: path.join(GENERATOR_ROOT, 'assets', 'backgrounds'),
  outputOffers: path.join(GENERATOR_ROOT, 'output', 'offers'),
  outputBrands: path.join(GENERATOR_ROOT, 'output', 'brands'),
  outputZip: path.join(GENERATOR_ROOT, 'output', 'beautydrops-stories.zip'),
  previews: path.join(GENERATOR_ROOT, 'previews'),
  tmp: path.join(GENERATOR_ROOT, '.tmp'),
  logo: path.join(PROJECT_ROOT, 'assets', 'images', 'beautydrops-logo.png'),
  fonts: path.join(GENERATOR_ROOT, 'node_modules', '@fontsource'),
};

export function ensureDir(dir) {
  fs.mkdirSync(dir, { recursive: true });
  return dir;
}

export const toFileUrl = (p) => pathToFileURL(p).href;

export const relToGenerator = (p) => path.relative(GENERATOR_ROOT, p).split(path.sep).join('/');
export const relToProject = (p) => path.relative(PROJECT_ROOT, p).split(path.sep).join('/');

/**
 * Traduce il percorso salvato nel database in un file reale del progetto.
 * Stessa logica del sito in produzione: le foto caricate dall'admin stanno in
 * assets/images/products/ e all'avvio del container vengono ripristinate da
 * assets/images/uploads-backup/ (scripts/restore-uploads.php).
 */
export function resolveCatalogImage(imagePath) {
  if (!imagePath) return null;
  const clean = String(imagePath).replace(/\\/g, '/').replace(/^\/+/, '');
  if (!clean.startsWith('assets/images/') || clean.includes('..')) return null;

  const direct = path.join(PROJECT_ROOT, clean);
  if (fs.existsSync(direct)) return direct;

  if (clean.startsWith('assets/images/products/')) {
    const backup = path.join(PROJECT_ROOT, 'assets', 'images', 'uploads-backup', path.basename(clean));
    if (fs.existsSync(backup)) return backup;
  }
  return null;
}
