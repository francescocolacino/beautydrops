import { SLOGAN, logo, page, placePhoto, placeProduct, signature, sparkle, sphere, text, windowLight, cylinder } from './kit.js';
import { formatPrice } from '../utils/format.js';

const PHRASES = {
  single: ['Il tuo must-have, a un prezzo speciale.', 'Da avere subito, finché dura.', 'Il gesto beauty che aspettavi.'],
  bundle: ['Insieme sono ancora meglio.', 'La tua routine in un’unica offerta.', 'Un’offerta, tutto quello che ti serve.'],
};

const pick = (list, seed) => list[Math.abs(Number.parseInt(String(seed).replace(/\D/g, '') || '0', 10)) % list.length];

/** Palette ricavata dal colore dominante del prodotto, sempre in tono pastello. */
function paletteFromHue(hue, saturation) {
  const s = Math.max(28, Math.min(62, saturation));
  const hsl = (h, sat, l) => `hsl(${Math.round(h)} ${Math.round(sat)}% ${Math.round(l)}%)`;
  return {
    top: hsl(hue + 12, s * 0.8, 91),
    mid: hsl(hue, s, 86),
    bottom: hsl(hue - 10, s * 0.9, 80),
    glow: hsl(hue + 8, s, 96),
    pedestalDark: hsl(hue, s * 0.7, 68),
    pedestalMid: hsl(hue, s * 0.8, 84),
    pedestalLight: hsl(hue + 6, s * 0.7, 96),
    sphereLight: hsl(hue, s, 90),
    sphereMid: hsl(hue, s, 74),
    sphereDark: hsl(hue, s * 0.8, 54),
    ink: hsl(hue, Math.min(55, s), 17),
    inkSoft: hsl(hue, Math.min(45, s), 26),
    band: hsl(hue, Math.min(48, s), 18),
    gold: '#ecd29b',
  };
}

function stageLayout(count) {
  if (count === 1) return [{ cx: 540, bottom: 1168, maxW: 600, maxH: 530, z: 10 }];
  if (count === 2) {
    return [
      { cx: 310, bottom: 1168, maxW: 400, maxH: 510, z: 10 },
      { cx: 770, bottom: 1168, maxW: 400, maxH: 510, z: 10 },
    ];
  }
  if (count === 3) {
    return [
      { cx: 540, bottom: 1120, maxW: 360, maxH: 470, z: 9 },
      { cx: 214, bottom: 1180, maxW: 300, maxH: 380, z: 11 },
      { cx: 866, bottom: 1180, maxW: 300, maxH: 380, z: 11 },
    ];
  }
  return [
    { cx: 300, bottom: 900, maxW: 320, maxH: 262, z: 9 },
    { cx: 780, bottom: 900, maxW: 320, maxH: 262, z: 9 },
    { cx: 300, bottom: 1188, maxW: 320, maxH: 268, z: 11 },
    { cx: 780, bottom: 1188, maxW: 320, maxH: 268, z: 11 },
  ];
}

/** Foto lifestyle in cornice, con le proporzioni originali. */
function framedPhoto(item, slot) {
  const photo = item.cutouts[0];
  const scale = Math.min(slot.maxW / photo.width, slot.maxH / photo.height);
  const width = Math.round(photo.width * scale);
  const height = Math.round(photo.height * scale);
  return placePhoto(item, {
    left: Math.round(slot.cx - width / 2),
    top: Math.round(slot.bottom - height),
    width,
    height,
    radius: '22px',
    z: slot.z,
    border: '7px solid #fff',
    shadow: '14px 24px 44px rgba(50,25,35,.32)',
  });
}

export function offerStory(offer) {
  const palette = paletteFromHue(offer.hue, offer.saturation);
  const shown = offer.items.slice(0, 4);
  const slots = stageLayout(shown.length);
  const hidden = offer.items.length - shown.length;
  const first = offer.items[0];
  const shadow = 'drop-shadow(18px 28px 28px rgba(50,25,35,.34)) drop-shadow(3px 6px 8px rgba(50,25,35,.24))';
  const contactColor = 'rgba(50,25,35,.55)';
  const phrase = pick(offer.is_bundle ? PHRASES.bundle : PHRASES.single, offer.id);

  const products = shown
    .map((item, index) => item.cutouts[0].method === 'photo'
      ? framedPhoto(item, slots[index])
      : placeProduct(item, { ...slots[index], shadow, contact: { color: contactColor, scaleX: 0.84, height: 26, dy: -4 } }))
    .join('');

  const isSingle = !offer.is_bundle;
  const variants = first.product.variants?.length ?? 0;
  const detailLine = isSingle
    ? variants === 1
      ? first.product.variants[0]
      : variants > 1
        ? `Disponibile in ${variants} varianti`
        : ''
    : `${shown.map((item) => item.display).join('\u00A0· ')}${hidden > 0 ? `\u00A0· +${hidden} altri` : ''}`;

  const eyebrow = isSingle ? 'SUPER OFFERTA' : `OFFERTA · ${offer.items.length} PRODOTTI, UN PREZZO`;
  const titleSize = offer.name.length > 26 ? 62 : offer.name.length > 16 ? 76 : 92;
  const nameLine = isSingle ? `${first.product.brand} — ${first.display}` : 'Il pacchetto include';
  const nameSize = nameLine.length > 46 ? 30 : 36;

  // Il sigillo grande resta sul prodotto singolo; nei pacchetti lo sconto sta accanto al totale.
  const discountBadge = offer.discount_percent && isSingle
    ? `<div class="abs" style="left:816px;top:640px;width:200px;height:200px;border-radius:50%;background:radial-gradient(circle at 34% 28%,#fff6dd 0%,#f1d79c 52%,#c99f53 100%);box-shadow:10px 20px 34px rgba(60,35,30,.3);z-index:18"></div>
       ${text('discount', `-${offer.discount_percent}%`, `left:816px;top:704px;width:200px;text-align:center;font-weight:600;font-size:70px;line-height:1;color:#35201a;z-index:19`, { cls: 'serif' })}`
    : '';

  const oldPrice = (top, size) => text('old-price', formatPrice(offer.original_total), `left:64px;top:${top}px;font-weight:400;font-size:${size}px;line-height:1;text-decoration:line-through;text-decoration-thickness:3px;color:#f6e7dc;z-index:21`, { cls: 'serif' });
  const offerPrice = (top, size) => text('offer-price', formatPrice(offer.offer_price), `left:64px;top:${top}px;font-weight:600;font-size:${size}px;line-height:1;color:${palette.gold};z-index:21`, { cls: 'serif' });

  let priceBlock;
  if (!offer.original_total) {
    priceBlock = offerPrice(1452, 108);
  } else if (isSingle) {
    priceBlock = `${oldPrice(1418, 44)}${offerPrice(1470, 96)}`;
  } else {
    // Pacchetto: il barrato è la somma dei prezzi singoli, e lo dice.
    priceBlock = `
    ${text('detail', 'Comprati separatamente', `left:64px;top:1404px;font-weight:400;font-size:27px;line-height:1.2;color:#f4e6dc;z-index:21`)}
    ${oldPrice(1440, 42)}
    <div class="abs" style="left:290px;top:1438px;width:128px;height:50px;border-radius:999px;background:linear-gradient(100deg,#f3deb1,#dcb873);z-index:21"></div>
    ${text('discount', `-${offer.discount_percent}%`, `left:290px;top:1444px;width:128px;text-align:center;font-weight:600;font-size:34px;line-height:1.1;color:#35201a;z-index:22`, { cls: 'serif' })}
    ${offerPrice(1494, 84)}`;
  }

  const body = `
  <div class="abs" style="inset:0;background:linear-gradient(172deg,${palette.top} 0%,${palette.mid} 52%,${palette.bottom} 100%)"></div>
  ${windowLight({ angle: -24, top: 120, left: -220, opacity: 0.34 })}
  <div class="abs" style="left:64px;top:610px;width:952px;height:800px;border-radius:476px 476px 0 0;background:linear-gradient(180deg,rgba(255,255,255,.58) 0%,rgba(255,255,255,.2) 70%,rgba(255,255,255,.04) 100%)"></div>
  <div class="abs" style="left:290px;top:140px;width:500px;height:300px;background:radial-gradient(closest-side,rgba(255,255,255,.92) 0%,rgba(255,255,255,.68) 42%,rgba(255,255,255,0) 100%)"></div>
  ${sphere({ cx: 104, cy: 740, r: 34, light: palette.sphereLight, mid: palette.sphereMid, dark: palette.sphereDark })}
  ${sparkle({ cx: 200, cy: 668, size: 44, color: '#fffaf2', opacity: 0.95 })}
  ${sparkle({ cx: 970, cy: 960, size: 28, color: '#fffaf2', opacity: 0.9 })}

  ${logo({ top: 250, left: 410, width: 260 })}
  ${text('slogan', SLOGAN, `left:0;width:1080px;text-align:center;top:360px;font-style:italic;font-weight:400;font-size:27px;line-height:1.2;color:${palette.ink}`, { cls: 'serif' })}
  ${text('eyebrow', eyebrow, `left:0;width:1080px;text-align:center;top:414px;font-weight:500;font-size:28px;letter-spacing:.3em;padding-left:.3em;color:${palette.ink}`)}
  ${text('headline', offer.name, `left:64px;width:952px;text-align:center;top:462px;font-weight:500;font-size:${titleSize}px;line-height:1.08;color:${palette.ink};text-wrap:balance`, { cls: 'serif wrap' })}

  ${cylinder({ cx: 540, top: 1136, width: 820, height: 170, rimHeight: 84, body: `linear-gradient(90deg,${palette.pedestalDark} 0%,${palette.pedestalMid} 26%,${palette.pedestalLight} 50%,${palette.pedestalMid} 74%,${palette.pedestalDark} 100%)`, rim: `radial-gradient(ellipse at 44% 30%,#fffdfb 0%,${palette.pedestalLight} 58%,${palette.pedestalMid} 100%)`, z: 4, shadow: '0 30px 60px rgba(50,25,35,.24)' })}
  ${products}
  ${discountBadge}

  <div class="abs" style="left:-60px;top:1240px;width:1200px;height:760px;z-index:20;border-radius:50%/44px 44px 0 0;background:${palette.band};box-shadow:0 -14px 34px rgba(30,15,20,.3)"></div>
  <div class="abs" style="left:-60px;top:1241px;width:1200px;height:60px;z-index:20;border-radius:50%/44px 44px 0 0;border-top:2px solid rgba(236,210,155,.6)"></div>

  ${text('name', nameLine, `left:64px;top:1276px;width:952px;font-weight:500;font-size:${nameSize}px;line-height:1.2;color:#fff4ef;z-index:21`)}
  ${detailLine ? text('detail', detailLine, `left:64px;top:1328px;width:952px;font-weight:400;font-size:28px;line-height:1.25;color:#f4e6dc;z-index:21;text-wrap:balance`, { cls: 'wrap' }) : ''}

  ${priceBlock}

  ${text('phrase', phrase, `left:560px;bottom:408px;width:456px;font-style:italic;font-weight:400;font-size:32px;line-height:1.2;text-align:right;color:#fff4ef;z-index:21;text-wrap:balance`, { cls: 'serif wrap' })}
  <div class="cta" style="left:560px;top:1524px;width:456px;height:68px;background:linear-gradient(100deg,#f3deb1,#dcb873);z-index:21">
    ${text('cta', 'Ordina ora su Beauty Drops', `font-weight:600;font-size:29px;letter-spacing:.01em;color:#35201a`)}
  </div>
  ${signature({ color: 'rgba(236,210,155,.13)' })}`;

  return page({ css: '', body });
}
