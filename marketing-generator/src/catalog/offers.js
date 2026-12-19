import { firstResolvableImage, isBrandUnavailable, isSoldOut } from './eligibility.js';

/** Port esatto di calculate_offer_savings() in includes/functions.php. */
export function calculateOfferSavings(offerPrice, products) {
  let sum = 0;
  for (const product of products) {
    if (product.price === null || product.price === undefined) return { sum: null, discount_percent: null };
    sum += Number(product.price);
  }
  if (sum <= 0) return { sum: null, discount_percent: null };
  const discount = Math.round((1 - offerPrice / sum) * 100);
  return { sum, discount_percent: Math.max(0, discount) };
}

/**
 * Applica alle offerte le stesse regole della homepage (solo attive, prodotti
 * ordinati per nome) e aggiunge i controlli necessari per una grafica veritiera.
 */
export function buildOffers(snapshot) {
  const byId = new Map(snapshot.products.map((product) => [String(product.id), product]));
  const eligible = [];
  const excluded = [];

  for (const offer of snapshot.offers) {
    const reject = (reason) => excluded.push({ id: offer.id, name: offer.name, reason });

    if (!offer.active) { reject('offerta disattivata'); continue; }
    if (!(offer.offer_price > 0)) { reject('prezzo offerta non valido'); continue; }

    const products = offer.product_ids
      .map((id) => byId.get(String(id)))
      .filter(Boolean)
      .sort((a, b) => a.name.localeCompare(b.name, 'it', { sensitivity: 'base' }));

    if (products.length === 0) { reject('nessun prodotto collegato'); continue; }

    const unavailable = products.find((p) => isBrandUnavailable(snapshot, p.brand));
    if (unavailable) { reject(`contiene ${unavailable.brand}, momentaneamente non ordinabile sul sito`); continue; }

    const soldOut = products.find((p) => isSoldOut(snapshot, p));
    if (soldOut) { reject(`"${soldOut.name}" risulta esaurito`); continue; }

    const missingPhoto = products.find((p) => !firstResolvableImage(p));
    if (missingPhoto) { reject(`foto originale mancante per "${missingPhoto.name}"`); continue; }

    const savings = calculateOfferSavings(offer.offer_price, products);
    // Il barrato ha senso solo se il prezzo di partenza è davvero più alto.
    const hasRealDiscount = savings.sum !== null && savings.sum > offer.offer_price && savings.discount_percent > 0;

    eligible.push({
      ...offer,
      products,
      is_bundle: products.length > 1,
      original_total: hasRealDiscount ? savings.sum : null,
      discount_percent: hasRealDiscount ? savings.discount_percent : null,
    });
  }

  return { eligible, excluded };
}
