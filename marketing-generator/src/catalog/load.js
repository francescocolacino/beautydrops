import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { GENERATOR_ROOT, PROJECT_ROOT, PATHS } from '../utils/paths.js';
import { parsePriceLabel } from '../utils/format.js';

const readJson = (file) => JSON.parse(fs.readFileSync(file, 'utf8'));
const nameKey = (brand, name) => `${String(brand).trim().toLowerCase()}|${String(name).trim().toLowerCase()}`;
const toBool = (value) => value === true || value === 't' || value === 1 || value === '1';
const toPrice = (value) => (value === null || value === undefined || value === '' ? null : Number.parseFloat(value));

function parseJsonField(value, fallback) {
  if (value === null || value === undefined || value === '') return fallback;
  if (typeof value !== 'string') return value;
  try {
    return JSON.parse(value);
  } catch {
    return fallback;
  }
}

/** Brand non ordinabili: letti dal codice del sito, così restano sincronizzati. */
function readUnavailableBrands() {
  const source = fs.readFileSync(path.join(PROJECT_ROOT, 'includes', 'functions.php'), 'utf8');
  const match = source.match(/const\s+UNAVAILABLE_BRANDS\s*=\s*\[([^\]]*)\]/);
  if (!match) return [];
  return [...match[1].matchAll(/'([^']+)'/g)].map((m) => m[1]);
}

function fromDatabase() {
  const hasConfig = Boolean(process.env.DATABASE_URL || (process.env.DB_HOST && process.env.DB_NAME));
  if (!hasConfig) return { ok: false, reason: 'DATABASE_URL non impostata in questo ambiente' };

  const script = path.join(GENERATOR_ROOT, 'src', 'catalog', 'export-db.php');
  const run = spawnSync('php', ['-d', 'display_errors=0', '-d', 'log_errors=0', script], {
    encoding: 'utf8',
    maxBuffer: 64 * 1024 * 1024,
    env: process.env,
  });
  // stderr non viene mai mostrato: potrebbe citare host o utente del database.
  if (run.error || run.status !== 0) return { ok: false, reason: 'connessione al database non riuscita' };

  const data = JSON.parse(run.stdout);
  const galleryByProduct = new Map();
  for (const row of data.gallery) {
    if (!galleryByProduct.has(row.product_id)) galleryByProduct.set(row.product_id, []);
    galleryByProduct.get(row.product_id).push(row.image_path);
  }

  const products = data.products.map((row) => {
    const variants = parseJsonField(row.variants, []);
    const isGrouped = variants && !Array.isArray(variants);
    return {
      id: row.id,
      key: String(row.id),
      category: row.category,
      brand: row.brand,
      name: row.name,
      product_type: row.product_type,
      variants: isGrouped ? [] : variants,
      variant_groups: isGrouped ? variants : {},
      price: toPrice(row.price),
      price_source: 'database',
      stock_quantity: row.stock_quantity,
      orderable_quantity: row.orderable_quantity,
      is_special_edition: toBool(row.is_special_edition),
      images: [...new Set([row.image_path, ...(galleryByProduct.get(row.id) ?? [])].filter(Boolean))],
    };
  });

  const offers = data.offers.map((row) => ({
    id: row.id,
    name: row.name,
    offer_price: toPrice(row.offer_price),
    active: toBool(row.active),
    created_at: row.created_at,
    product_ids: data.offerProducts.filter((link) => link.offer_id === row.id).map((link) => link.product_id),
  }));

  return {
    ok: true,
    products,
    offers,
    source: {
      type: 'database',
      offers_verified: true,
      stock_verified: true,
      notes: ['Dati letti in sola lettura dal database dello shop.'],
    },
  };
}

function fromLocalExports(dbReason) {
  const backupFile = path.join(PROJECT_ROOT, 'data', 'backups', 'live-catalog-2026-10-19.json');
  const backup = readJson(backupFile);
  const products = [];
  const names = new Set();

  for (const row of backup.products) {
    names.add(nameKey(row.brand, row.name));
    products.push({
      id: row.id,
      key: String(row.id),
      category: row.category,
      brand: row.brand,
      name: row.name,
      product_type: null,
      variants: row.variants ?? [],
      variant_groups: row.variant_groups ?? {},
      price: parsePriceLabel(row.price_label),
      price_source: 'backup catalogo live del 2026-10-19',
      stock_quantity: null,
      orderable_quantity: null,
      is_special_edition: false,
      images: row.images ?? [],
    });
  }

  const additionsDir = path.join(PROJECT_ROOT, 'data', 'product-additions');
  for (const file of fs.readdirSync(additionsDir).filter((f) => f.endsWith('.json')).sort()) {
    readJson(path.join(additionsDir, file)).forEach((row, index) => {
      if (names.has(nameKey(row.brand, row.name))) return;
      const id = `lotto:${file.replace('.json', '')}:${index}`;
      products.push({
        id,
        key: id,
        category: row.category,
        brand: row.brand,
        name: row.name,
        product_type: row.product_type ?? null,
        variants: row.variants ?? [],
        variant_groups: {},
        price: toPrice(row.price),
        price_source: `lotto di importazione ${file}`,
        stock_quantity: null,
        orderable_quantity: null,
        is_special_edition: row.special_edition === true,
        images: [row.image_path, ...(row.gallery ?? [])].filter(Boolean),
      });
    });
  }

  // Stesso effetto di scripts/seed-photo-updates.php sul catalogo live.
  const photoDir = path.join(PROJECT_ROOT, 'data', 'photo-updates');
  for (const file of fs.readdirSync(photoDir).filter((f) => f.endsWith('.json')).sort()) {
    for (const row of readJson(path.join(photoDir, file))) {
      for (const product of products) {
        if (nameKey(product.brand, product.name) === nameKey(row.brand, row.name)) product.images = row.images;
      }
    }
  }

  return {
    products,
    offers: [],
    source: {
      type: 'local-export',
      offers_verified: false,
      stock_verified: false,
      database_status: dbReason,
      notes: [
        `Database non raggiungibile: ${dbReason}. Usati gli export locali del progetto.`,
        'Le offerte esistono solo nel database: nessun export locale le contiene, quindi non sono verificabili.',
        'Prezzi: backup del catalogo live del 2026-10-19; per i prodotti aggiunti dopo, prezzo del lotto di importazione. Eventuali modifiche successive dell\'admin non sono incluse.',
        'Giacenze non presenti negli export: la disponibilità non è verificabile.',
      ],
    },
  };
}

/**
 * Sorgente dati in ordine di priorità: file di prova esplicito, database dello
 * shop in sola lettura, export locali del progetto.
 */
export function loadCatalog({ fixture } = {}) {
  let result;
  if (fixture) {
    const data = readJson(fixture);
    result = { ...data, source: { type: 'fixture', offers_verified: true, stock_verified: false, notes: [`File di prova: ${fixture}`] } };
  } else {
    const database = fromDatabase();
    result = database.ok ? database : fromLocalExports(database.reason);
  }

  const snapshot = {
    generated_at: new Date().toISOString(),
    source: result.source,
    unavailable_brands: readUnavailableBrands(),
    products: result.products.map((product) => ({ ...product, key: product.key ?? String(product.id) })),
    offers: result.offers,
  };

  if (!fixture) fs.writeFileSync(PATHS.snapshot, `${JSON.stringify(snapshot, null, 2)}\n`);
  return snapshot;
}
