import { resolveCatalogImage } from '../utils/paths.js';

const lower = (value) => String(value).trim().toLowerCase();

export const isBrandUnavailable = (snapshot, brand) =>
  snapshot.unavailable_brands.map(lower).includes(lower(brand));

/**
 * Il sito non blocca gli ordini in base alle quantità (a catalogo restano 0/0
 * per molti prodotti): "esaurito" vale solo se per quel brand le giacenze sono
 * effettivamente gestite, cioè se almeno un suo prodotto ha una quantità > 0.
 */
export function isSoldOut(snapshot, product) {
  if (product.stock_quantity === null || product.stock_quantity === undefined) return false;
  const tracked = snapshot.products.some(
    (p) => lower(p.brand) === lower(product.brand) && (p.stock_quantity > 0 || p.orderable_quantity > 0),
  );
  return tracked && product.stock_quantity <= 0 && product.orderable_quantity <= 0;
}

export function firstResolvableImage(product) {
  for (const image of product.images ?? []) {
    const file = resolveCatalogImage(image);
    if (file) return { image, file };
  }
  return null;
}

/** @returns {string|null} motivo di esclusione, null se il prodotto è idoneo */
export function ineligibilityReason(snapshot, product) {
  if (isBrandUnavailable(snapshot, product.brand)) return `brand "${product.brand}" momentaneamente non ordinabile sul sito`;
  if (isSoldOut(snapshot, product)) return 'esaurito';
  if (product.price === null || product.price === undefined || !(product.price > 0)) return 'prezzo non impostato';
  if (!firstResolvableImage(product)) return 'nessuna foto originale trovata nel progetto';
  return null;
}
