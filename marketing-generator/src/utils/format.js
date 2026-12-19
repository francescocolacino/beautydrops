/** Stesso risultato di format_price() in includes/functions.php. */
export function formatPrice(value) {
  if (value === null || value === undefined) return '';
  const [integer, decimals] = Number(value).toFixed(2).split('.');
  return `€ ${integer.replace(/\B(?=(\d{3})+(?!\d))/g, '.')},${decimals}`;
}

export function parsePriceLabel(label) {
  if (!label) return null;
  const match = String(label).replace(/\s/g, '').match(/([\d.]+,\d{2}|\d+(?:\.\d{2})?)/);
  if (!match) return null;
  const normalized = match[1].includes(',') ? match[1].replace(/\./g, '').replace(',', '.') : match[1];
  const value = Number.parseFloat(normalized);
  return Number.isFinite(value) && value > 0 ? value : null;
}

/** Stessa logica di extract_product_size() in includes/functions.php. */
export function extractSize(name) {
  const match = String(name).match(/(\d+(?:[.,]\d+)?\s?(?:ml|g|kg|l))\b/i);
  return match ? match[1].replace(',', '.').toLowerCase().replace(/(\d)(ml|g|kg|l)$/, '$1 $2') : null;
}

export function slugify(text) {
  return String(text)
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 60);
}

const SMALL_WORDS = new Set(['di', 'de', 'da', 'and', 'with', 'the', 'of', 'con', 'e', 'in']);

/**
 * Nome leggibile per la grafica. Toglie solo formato ("3.9ml") e dicitura
 * "13 colors" e sistema le maiuscole: l'identità del prodotto non cambia e il
 * nome originale resta nel manifest.
 */
export function prettifyName(name) {
  let result = String(name)
    .replace(/(\d+(?:[.,]\d+)?\s?(?:ml|g|kg|l))\b/gi, '')
    .replace(/\b\d+\s*colou?rs?\b/gi, '')
    .replace(/\s{2,}/g, ' ')
    .replace(/[\s·-]+$/g, '')
    .trim();

  const letters = result.replace(/[^a-zA-Z]/g, '');
  const isShouting = letters.length > 3 && letters === letters.toUpperCase();
  const isAllLower = letters.length > 0 && letters === letters.toLowerCase();
  if (isShouting || isAllLower) {
    result = result
      .toLowerCase()
      .split(' ')
      .map((word, i) => (i > 0 && SMALL_WORDS.has(word) ? word : word.charAt(0).toUpperCase() + word.slice(1)))
      .join(' ');
  }
  return result;
}

export const escapeHtml = (value) =>
  String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
