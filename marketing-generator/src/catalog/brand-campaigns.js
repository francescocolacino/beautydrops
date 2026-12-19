import path from 'node:path';
import { resolveCatalogImage } from '../utils/paths.js';
import { extractSize, prettifyName } from '../utils/format.js';
import { firstResolvableImage, ineligibilityReason } from './eligibility.js';

/**
 * Le quattro campagne di marca. Per ogni posizione si indica il prodotto
 * desiderato, la foto migliore tra quelle della sua scheda e come scontornarla.
 *
 * `wishes` sono i prodotti preferiti in ordine; se uno manca o non è idoneo
 * prende il suo posto il primo `fallbacks` disponibile dello stesso marchio.
 * Le foto sono SEMPRE cercate tra le immagini del prodotto stesso: se l'admin
 * cambia la galleria si usa la prima foto valida e la storia viene segnalata.
 */
export const BRAND_CAMPAIGNS = [
  {
    slug: 'huda-beauty',
    brand: 'Huda Beauty',
    template: 'huda',
    title: 'Huda Beauty — Your Makeup Obsession',
    headline: 'HUDA BEAUTY — YOUR MAKEUP OBSESSION',
    phrase: 'Il glam che ti resta addosso.',
    cta: 'Ordina ora su Beauty Drops',
    wishes: [
      {
        match: /easy bake setting powder/i,
        display: 'Easy Bake Setting Powder',
        photos: [{ file: 'hu-1-cipria-grande.avif', method: 'auto' }],
      },
      {
        match: /faux filler jelly oil/i,
        display: 'Faux Filler Jelly Oil',
        // Tre flaconi della stessa foto, ritagliati uno a uno per comporli vicini.
        photos: [
          { file: 'faux-filler-jelly-oil-shades-label.jpg', method: 'auto', crop: { bottom: 0.125, right: 0.667 } },
          { file: 'faux-filler-jelly-oil-shades-label.jpg', method: 'auto', crop: { bottom: 0.125, left: 0.333, right: 0.333 } },
          { file: 'faux-filler-jelly-oil-shades-label.jpg', method: 'auto', crop: { bottom: 0.125, left: 0.667 } },
        ],
      },
      {
        match: /blush filter/i,
        display: 'Blush Filter',
        // La foto è scattata dall'alto: ogni flacone viene ritagliato e rimesso in piedi.
        photos: [
          { file: 'hu-9-blush-filter-01.jpg', method: 'shapes', shapes: [{ x0: 0.6145, y0: 0.073, x1: 0.8035, y1: 0.632, r: 0.042 }] },
          { file: 'hu-9-blush-filter-01.jpg', method: 'shapes', shapes: [{ x0: 0.2315, y0: 0.287, x1: 0.4235, y1: 0.842, r: 0.042 }] },
          { file: 'hu-9-blush-filter-01.jpg', method: 'shapes', shapes: [{ x0: 0.4215, y0: 0.362, x1: 0.6125, y1: 0.918, r: 0.042 }] },
        ],
      },
      {
        match: /high-shine lip gloss/i,
        display: 'High-Shine Lip Gloss',
        photos: [{
          file: '164-high-shine-lip-gloss-cover.jpg',
          method: 'shapes',
          shapes: [
            { x0: 0.5795, y0: 0.228, x1: 0.7105, y1: 0.795, r: 0.008 },
            { x0: 0.7205, y0: 0.226, x1: 0.8525, y1: 0.795, r: 0.008 },
            { x0: 0.8605, y0: 0.226, x1: 0.9945, y1: 0.795, r: 0.008 },
          ],
        }],
      },
    ],
    fallbacks: [
      { match: /easy bake pressed powder/i, photos: [{ file: 'hu-17-product.avif', method: 'auto' }] },
      { match: /blush lighters palette/i },
      { match: /easy bake setting spray/i },
    ],
  },
  {
    slug: 'sol-de-janeiro',
    brand: 'Sol de Janeiro',
    template: 'sol',
    title: 'Sol de Janeiro — Smells Like Summer',
    headline: 'SMELLS LIKE SUMMER',
    phrase: 'Il profumo dell’estate, sulla tua pelle.',
    cta: 'Ordina ora su Beauty Drops',
    wishes: [
      {
        match: /^perfume mist 90ml summer edition$/i,
        display: 'Perfume Mist Summer Edition',
        sub: null,
        photos: [
          { file: 'summer-edition-summer-e-amor-label.jpg', method: 'auto', crop: { bottom: 0.12 } },
          { file: 'summer-edition-carioca-crush-label.jpg', method: 'auto', crop: { bottom: 0.12 } },
          { file: 'summer-edition-beijos-de-sol-label.jpg', method: 'auto', crop: { bottom: 0.12 } },
        ],
      },
      {
        match: /bum bum cream 240ml/i,
        display: 'Bum Bum Cream',
        photos: [{ file: 'prod_6aa131f75c33b5.67866716.png', method: 'model' }],
      },
      {
        match: /^travel set$/i,
        display: 'Travel Set',
        photos: [{ file: '104-travel-set-gallery1.jpeg', method: 'auto' }],
      },
      {
        match: /crush perfume mist/i,
        display: 'Crush Perfume Mist',
        photos: [{ file: '115-crush-perfume-mist-cover.jpeg', mode: 'photo' }],
      },
    ],
    fallbacks: [
      { match: /bum bum cream 75ml/i },
      { match: /body cream 240ml/i },
      { match: /perfume mist 90ml edizione limitata/i },
    ],
  },
  {
    slug: 'summer-fridays',
    brand: 'Summer Fridays',
    template: 'summerFridays',
    title: 'Summer Fridays — Everyday Beauty Essentials',
    headline: 'EVERYDAY BEAUTY ESSENTIALS',
    phrase: 'Pochi gesti, quelli giusti.',
    cta: 'Ordina ora su Beauty Drops',
    wishes: [
      {
        match: /^gloss$/i,
        display: 'Lip Butter Balm',
        // Ritaglio che esclude la firma di un creator presente nella foto.
        photos: [{ file: 'su-1-product.jpg', mode: 'photo', crop: { left: 0, right: 0.4, top: 0.04, bottom: 0.4 } }],
      },
      {
        match: /^jet lag mask 64g$/i,
        display: 'Jet Lag Mask',
        photos: [{
          file: 'su-8-product.jpg',
          method: 'shapes',
          shapes: [{
            points: [
              [0.323, 0.03], [0.62, 0.03], [0.621, 0.06], [0.606, 0.1], [0.6, 0.3], [0.594, 0.5], [0.582, 0.7], [0.572, 0.81],
              [0.505, 0.85], [0.516, 0.86], [0.516, 0.89], [0.505, 0.902], [0.432, 0.902], [0.42, 0.89], [0.42, 0.858], [0.432, 0.85],
              [0.378, 0.81], [0.371, 0.7], [0.362, 0.5], [0.351, 0.3], [0.337, 0.1], [0.323, 0.06],
            ],
          }],
        }],
      },
      {
        match: /^lip oil$/i,
        display: 'Lip Oil',
        photos: [{ file: 'dream-lip-oil-rose-bud-label.jpg', method: 'model', crop: { bottom: 0.12 } }],
      },
      {
        match: /^mini gloss set \(4 in one\)$/i,
        imageHint: 'su-6-set-01.jpg',
        display: 'Mini Gloss Set',
        sub: '4 in 1',
        photos: [{ file: 'su-6-set-01.jpg', method: 'auto' }],
      },
    ],
    fallbacks: [
      { match: /^gloss set \(3 in one\)$/i, display: 'Gloss Set', sub: '3 in 1' },
      { match: /^lip set \(2 in one\)$/i, display: 'Lip Set', sub: '2 in 1' },
      { match: /^jet lag mask 15g$/i },
    ],
  },
  {
    slug: 'rare-beauty',
    brand: 'Rare Beauty',
    template: 'rare',
    title: 'Rare Beauty — Your Natural Glow',
    headline: 'YOUR NATURAL GLOW',
    phrase: 'Luce e colore, solo tuoi.',
    cta: 'Ordina ora su Beauty Drops',
    wishes: [
      {
        match: /soft pinch liquid blush/i,
        display: 'Soft Pinch Liquid Blush',
        photos: [{ file: '56-soft-pinch-liquid-blush-cover.jpg', method: 'auto' }],
      },
      {
        match: /soft pinch matte bouncy blush/i,
        display: 'Soft Pinch Matte Bouncy Blush',
        photos: [{ file: '60-matte-bouncy-blush-gallery2.jpg', method: 'auto' }],
      },
      {
        match: /positive light liquid luminizer/i,
        display: 'Positive Light Liquid Luminizer',
        photos: [{ file: '59-liquid-luminizer-cover.jpg', method: 'auto' }],
      },
      {
        match: /soft pinch contouring liquide/i,
        display: 'Soft Pinch Contouring Liquide',
        photos: [{ file: '63-contouring-liquide-cover.jpg', method: 'auto' }],
      },
    ],
    fallbacks: [
      { match: /stay vulnerable glossy lip balm/i },
      { match: /always an optimist/i },
    ],
  },
];

function findProduct(snapshot, campaign, wish) {
  const candidates = snapshot.products.filter(
    (p) => p.brand.trim().toLowerCase() === campaign.brand.toLowerCase() && wish.match.test(p.name),
  );
  if (!wish.imageHint) return candidates[0] ?? null;
  return candidates.find((p) => p.images.some((i) => path.basename(i) === wish.imageHint)) ?? candidates[0] ?? null;
}

/** Abbina le foto richieste a quelle realmente presenti nella scheda del prodotto. */
function resolvePhotos(product, wish) {
  const photos = [];
  const warnings = [];
  for (const spec of wish.photos ?? []) {
    const image = product.images.find((i) => path.basename(i) === spec.file);
    const file = image ? resolveCatalogImage(image) : null;
    if (file) photos.push({ ...spec, image, sourceFile: file });
  }
  if (photos.length === 0) {
    const first = firstResolvableImage(product);
    photos.push({ file: path.basename(first.image), method: 'auto', image: first.image, sourceFile: first.file });
    if (wish.photos?.length) warnings.push(`Foto prevista non più presente nella scheda di "${product.name}": usata la prima foto disponibile.`);
    else warnings.push(`"${product.name}" è un sostituto: controllare a vista lo scontorno della foto.`);
  }
  return { photos, warnings };
}

/** Sceglie fino a quattro prodotti reali per ogni campagna, con eventuali sostituti. */
export function buildBrandCampaigns(snapshot) {
  return BRAND_CAMPAIGNS.map((campaign) => {
    const selected = [];
    const excluded = [];
    const warnings = [];
    const used = new Set();

    const consider = (wish, isFallback) => {
      const product = findProduct(snapshot, campaign, wish);
      if (!product) {
        if (!isFallback) excluded.push({ wanted: String(wish.display ?? wish.match), reason: 'non presente nel catalogo' });
        return false;
      }
      if (used.has(product.key)) return false;
      const reason = ineligibilityReason(snapshot, product);
      if (reason) {
        excluded.push({ wanted: product.name, reason });
        return false;
      }
      const { photos, warnings: photoWarnings } = resolvePhotos(product, wish);
      used.add(product.key);
      warnings.push(...photoWarnings);
      selected.push({
        product,
        display: wish.display ?? prettifyName(product.name),
        sub: wish.sub !== undefined ? wish.sub : extractSize(product.name),
        photos,
        is_substitute: isFallback,
      });
      return true;
    };

    let missingSlots = 0;
    for (const wish of campaign.wishes) {
      if (!consider(wish, false)) missingSlots += 1;
    }
    for (const wish of campaign.fallbacks) {
      if (missingSlots === 0) break;
      if (consider(wish, true)) missingSlots -= 1;
    }

    return { ...campaign, selected, excluded, warnings };
  });
}
