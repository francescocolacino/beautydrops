import fs from 'node:fs';
import path from 'node:path';
import sharp from 'sharp';
import { loadCatalog } from './catalog/load.js';
import { buildBrandCampaigns } from './catalog/brand-campaigns.js';
import { buildOffers, calculateOfferSavings } from './catalog/offers.js';
import { firstResolvableImage } from './catalog/eligibility.js';
import { getCutout, getPhoto } from './rendering/cutout.js';
import { launchBrowser } from './rendering/browser.js';
import { renderStory } from './rendering/render.js';
import { checkStory } from './rendering/qa.js';
import { writeArchive, writePreview } from './rendering/preview.js';
import { ensureSatin, SATIN } from './templates/backgrounds.js';
import { hudaStory } from './templates/brand-huda.js';
import { solStory } from './templates/brand-sol.js';
import { summerFridaysStory } from './templates/brand-summer-fridays.js';
import { rareStory } from './templates/brand-rare.js';
import { offerStory } from './templates/offer.js';
import { GENERATOR_ROOT, PATHS, ensureDir, relToGenerator, relToProject, resolveCatalogImage } from './utils/paths.js';
import { extractSize, formatPrice, prettifyName, slugify } from './utils/format.js';

const TEMPLATES = { huda: hudaStory, sol: solStory, summerFridays: summerFridaysStory, rare: rareStory };

function parseArgs(argv) {
  const [mode = 'all', ...rest] = argv;
  if (!['offers', 'brands', 'all'].includes(mode)) throw new Error(`Comando sconosciuto: ${mode}`);
  const value = (flag) => {
    const index = rest.indexOf(flag);
    return index >= 0 ? rest[index + 1] : undefined;
  };
  return { mode, fixture: value('--fixture'), out: value('--out') };
}

const productSlug = (item) => slugify(`${item.product.brand}-${item.product.name}`);

async function prepareItem(item) {
  item.cutouts = [];
  for (const photo of item.photos) {
    const slug = productSlug(item);
    item.cutouts.push(
      photo.mode === 'photo'
        ? await getPhoto(photo.sourceFile, { crop: photo.crop, slug })
        : await getCutout(photo.sourceFile, { ...photo, slug }),
    );
  }
}

const describeItems = (items) =>
  items.map((item) => ({
    id: item.product.id,
    brand: item.product.brand,
    source_name: item.product.name,
    display_name: item.display,
    price: item.product.price,
    price_label: formatPrice(item.product.price),
    price_source: item.product.price_source,
    is_substitute: Boolean(item.is_substitute),
    images: item.photos.map((photo, index) => ({
      source: relToProject(photo.sourceFile),
      sha256: item.cutouts[index].sourceSha256,
      processing: item.cutouts[index].method,
    })),
  }));

async function renderAndCheck(browser, { html, outputFile, snapshot, items, expectedPrices }) {
  const rendered = await renderStory(browser, { html, outputFile });
  const qa = await checkStory({ outputFile, ...rendered, snapshot, items, expectedPrices });
  return qa;
}

async function generateBrands(browser, snapshot, outputDir) {
  const satinUrl = await ensureSatin(browser, 'satin-rare', SATIN.rare);
  const stories = [];
  const exclusions = [];

  for (const campaign of buildBrandCampaigns(snapshot)) {
    exclusions.push(...campaign.excluded.map((e) => ({ campaign: campaign.brand, ...e })));
    if (campaign.selected.length < 4) {
      stories.push({
        id: `brand-${campaign.slug}`, kind: 'brand', campaign: campaign.title, brand: campaign.brand, file: null, products: [], passed: false,
        checks: [{ name: 'Prodotti sufficienti', pass: false, detail: `solo ${campaign.selected.length} su 4` }], warnings: campaign.warnings,
      });
      continue;
    }

    for (const item of campaign.selected) await prepareItem(item);
    const outputFile = path.join(outputDir, `${campaign.slug}.png`);
    const html = TEMPLATES[campaign.template](campaign, { satinUrl });
    const qa = await renderAndCheck(browser, { html, outputFile, snapshot, items: campaign.selected });

    stories.push({
      id: `brand-${campaign.slug}`,
      kind: 'brand',
      campaign: campaign.title,
      brand: campaign.brand,
      headline: campaign.headline,
      file: relToGenerator(outputFile),
      products: describeItems(campaign.selected),
      checks: qa.checks,
      passed: qa.passed,
      warnings: campaign.warnings,
    });
    console.log(`${qa.passed ? 'OK ' : 'KO '} ${campaign.brand}: ${campaign.selected.map((i) => `${i.display} ${formatPrice(i.product.price)}`).join(' · ')}`);
  }
  return { stories, exclusions };
}

/** Vero se la foto ha un bordo chiaro e uniforme, cioè uno scatto da studio scontornabile. */
async function isStudioShot(file) {
  const { data, info } = await sharp(file).rotate().resize(96, 96, { fit: 'fill' }).removeAlpha().raw().toBuffer({ resolveWithObject: true });
  let border = 0;
  let plain = 0;
  for (let y = 0; y < 96; y++) {
    for (let x = 0; x < 96; x++) {
      if (x > 2 && x < 93 && y > 2 && y < 93) continue;
      const i = (y * 96 + x) * info.channels;
      const r = data[i]; const g = data[i + 1]; const b = data[i + 2];
      border += 1;
      if (Math.min(r, g, b) > 222 && Math.max(r, g, b) - Math.min(r, g, b) < 14) plain += 1;
    }
  }
  return plain / border >= 0.8;
}

/**
 * Foto per le offerte. Ordine di preferenza: scatto da studio senza etichetta,
 * scatto da studio con etichetta (ritagliata), infine foto lifestyle intera.
 * Le foto lifestyle non vengono mai scontornate: il risultato sarebbe sfrangiato.
 */
async function chooseOfferPhoto(product) {
  const resolved = product.images.map((image) => ({ image, sourceFile: resolveCatalogImage(image) })).filter((p) => p.sourceFile);
  const isLabelled = (p) => /label/i.test(path.basename(p.image));
  const isSwatch = (p) => /swatch|shades/i.test(path.basename(p.image));
  const candidates = resolved.filter((p) => !isSwatch(p));
  for (const candidate of candidates.filter((p) => !isLabelled(p))) {
    if (await isStudioShot(candidate.sourceFile)) return { ...candidate, method: 'auto' };
  }
  for (const candidate of candidates.filter(isLabelled)) {
    if (await isStudioShot(candidate.sourceFile)) return { ...candidate, method: 'auto', crop: { bottom: 0.12 } };
  }
  const first = candidates[0] ?? resolved[0] ?? { image: firstResolvableImage(product).image, sourceFile: firstResolvableImage(product).file };
  return { ...first, mode: 'photo' };
}

/** Tonalità dominante dei pixel opachi del prodotto, per adattare la palette. */
async function dominantHue(file) {
  const { data, info } = await sharp(file).resize(64, 64, { fit: 'inside' }).ensureAlpha().raw().toBuffer({ resolveWithObject: true });
  const bins = new Array(36).fill(0);
  let saturationSum = 0;
  let weightSum = 0;
  for (let i = 0; i < data.length; i += info.channels) {
    if (data[i + 3] < 200) continue;
    const r = data[i] / 255; const g = data[i + 1] / 255; const b = data[i + 2] / 255;
    const max = Math.max(r, g, b); const min = Math.min(r, g, b); const delta = max - min;
    const lightness = (max + min) / 2;
    if (delta < 0.08 || lightness < 0.12 || lightness > 0.94) continue;
    const saturation = delta / (1 - Math.abs(2 * lightness - 1));
    let hue = max === r ? ((g - b) / delta) % 6 : max === g ? (b - r) / delta + 2 : (r - g) / delta + 4;
    hue = (hue * 60 + 360) % 360;
    bins[Math.floor(hue / 10)] += saturation;
    saturationSum += saturation;
    weightSum += 1;
  }
  if (weightSum === 0) return { hue: 340, saturation: 40 };
  const top = bins.indexOf(Math.max(...bins));
  return { hue: top * 10 + 5, saturation: (saturationSum / weightSum) * 100 };
}

async function generateOffers(browser, snapshot, outputDir) {
  const { eligible, excluded } = buildOffers(snapshot);
  const stories = [];

  for (const offer of eligible) {
    const items = [];
    for (const product of offer.products) {
      items.push({
        product,
        display: prettifyName(product.name),
        sub: extractSize(product.name),
        photos: [await chooseOfferPhoto(product)],
      });
    }
    for (const item of items) await prepareItem(item);

    const { hue, saturation } = await dominantHue(items[0].cutouts[0].file);
    const data = { ...offer, items, hue, saturation };
    const outputFile = path.join(outputDir, `offerta-${offer.id}-${slugify(offer.name)}.png`);

    // Valori attesi ricalcolati dal database, indipendenti da ciò che la grafica mostra.
    const source = snapshot.offers.find((o) => String(o.id) === String(offer.id));
    const sourceProducts = source.product_ids.map((id) => snapshot.products.find((p) => String(p.id) === String(id)));
    const savings = calculateOfferSavings(source.offer_price, sourceProducts);
    const expectedPrices = [{ role: 'offer-price', value: source.offer_price }];
    if (offer.original_total !== null) {
      expectedPrices.push({ role: 'old-price', value: savings.sum });
      expectedPrices.push({ role: 'discount', percent: savings.discount_percent });
    }

    const qa = await renderAndCheck(browser, { html: offerStory(data), outputFile, snapshot, items, expectedPrices });

    stories.push({
      id: `offer-${offer.id}`,
      kind: 'offer',
      campaign: offer.name,
      brand: [...new Set(items.map((i) => i.product.brand))].join(', '),
      file: relToGenerator(outputFile),
      offer_price: offer.offer_price,
      offer_price_label: formatPrice(offer.offer_price),
      original_total: offer.original_total,
      original_total_label: offer.original_total ? formatPrice(offer.original_total) : null,
      discount_percent: offer.discount_percent,
      is_bundle: offer.is_bundle,
      products: describeItems(items),
      checks: qa.checks,
      passed: qa.passed,
      warnings: ['Scontorno automatico della foto del prodotto: da controllare a vista.'],
    });
    console.log(`${qa.passed ? 'OK ' : 'KO '} Offerta "${offer.name}": ${formatPrice(offer.offer_price)}`);
  }
  return { stories, excluded };
}

function clearPngs(directory, keep) {
  ensureDir(directory);
  for (const file of fs.readdirSync(directory)) {
    if (file.endsWith('.png') && !keep.has(file)) fs.rmSync(path.join(directory, file));
  }
}

function readPreviousManifest() {
  try {
    return JSON.parse(fs.readFileSync(PATHS.manifest, 'utf8'));
  } catch {
    return { stories: [], brand_exclusions: [], offers_excluded: [] };
  }
}

async function main() {
  const options = parseArgs(process.argv.slice(2));
  const snapshot = loadCatalog({ fixture: options.fixture });

  console.log(`Sorgente dati: ${snapshot.source.type} · ${snapshot.products.length} prodotti`);
  for (const note of snapshot.source.notes) console.log(`  - ${note}`);

  const offersDir = options.out ? path.join(options.out, 'offers') : PATHS.outputOffers;
  const brandsDir = options.out ? path.join(options.out, 'brands') : PATHS.outputBrands;

  const browser = await launchBrowser();
  const previous = readPreviousManifest();
  let brandResult = null;
  let offerResult = null;
  try {
    if (options.mode !== 'offers') brandResult = await generateBrands(browser, snapshot, brandsDir);
    if (options.mode !== 'brands') offerResult = await generateOffers(browser, snapshot, offersDir);
  } finally {
    await browser.close();
  }

  if (brandResult) clearPngs(brandsDir, new Set(brandResult.stories.filter((s) => s.file).map((s) => path.basename(s.file))));
  if (offerResult) clearPngs(offersDir, new Set(offerResult.stories.filter((s) => s.file).map((s) => path.basename(s.file))));

  const keptKind = (kind) => previous.stories.filter((s) => s.kind === kind);
  const stories = [...(offerResult ? offerResult.stories : keptKind('offer')), ...(brandResult ? brandResult.stories : keptKind('brand'))];
  const offersExcluded = offerResult ? offerResult.excluded : previous.offers_excluded ?? [];
  const brandExclusions = brandResult ? brandResult.exclusions : previous.brand_exclusions ?? [];

  const failed = stories.filter((s) => !s.passed);
  const manifest = {
    generated_at: new Date().toISOString(),
    data_source: snapshot.source,
    offers_status: snapshot.source.offers_verified ? 'verificate' : 'non verificabili',
    summary: {
      active_offers_found: snapshot.source.offers_verified ? snapshot.offers.filter((o) => o.active).length : null,
      offer_stories: stories.filter((s) => s.kind === 'offer' && s.file).length,
      brand_stories: stories.filter((s) => s.kind === 'brand' && s.file).length,
      qa_failed: failed.map((s) => s.id),
    },
    offers_excluded: offersExcluded,
    brand_exclusions: brandExclusions,
    stories,
  };

  if (options.fixture) {
    console.log(`Prova completata (nessun manifest scritto): ${options.out ?? 'output/'}`);
  } else {
    fs.writeFileSync(PATHS.manifest, `${JSON.stringify(manifest, null, 2)}\n`);
    writeArchive(manifest);
    writePreview(manifest);
    console.log(`\nStorie offerte: ${manifest.summary.offer_stories} · Storie marchio: ${manifest.summary.brand_stories}`);
    console.log(`Risultati in: ${path.join(GENERATOR_ROOT, 'output')}`);
    console.log('Anteprima: npm run preview');
  }

  if (!snapshot.source.offers_verified) {
    console.warn('\nATTENZIONE: offerte non verificabili senza accesso al database (DATABASE_URL). Nessuna storia offerta generata.');
  }
  if (failed.length > 0) {
    console.error(`\nControllo qualità NON superato: ${failed.map((s) => s.id).join(', ')}`);
    for (const story of failed) {
      for (const check of story.checks.filter((c) => !c.pass)) console.error(`  [${story.id}] ${check.name}: ${check.detail}`);
    }
    process.exitCode = 1;
  }
}

main().catch((error) => {
  console.error(error);
  process.exit(1);
});
