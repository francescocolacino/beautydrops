import { SLOGAN, logo, page, placePhoto, placeProduct, price, signature, sparkle, text } from './kit.js';
import { palmFrond } from './backgrounds.js';

const SIENNA = '#6e2406';
const CREAM = '#fff6e3';

const SHADOW = 'drop-shadow(18px 22px 22px rgba(150,70,10,.42)) drop-shadow(3px 5px 6px rgba(150,70,10,.3))';
const CONTACT = 'rgba(130,60,10,.62)';

function priceCell(item, left, top) {
  const label = item.sub ? `${item.display} · ${item.sub}` : item.display;
  return `
  ${text('name', label, `left:${left}px;top:${top}px;width:462px;font-weight:500;font-size:29px;line-height:1.2;color:${SIENNA};z-index:21`)}
  ${price(item.product.price, `left:${left}px;top:${top + 40}px;width:462px;font-weight:600;font-size:54px;line-height:1;color:${SIENNA};z-index:21`, { productKey: item.product.key })}`;
}

export function solStory(campaign) {
  const [edition, cream, travel, crush] = campaign.selected;

  const palms = `
  <svg class="abs" viewBox="0 0 1080 1920" style="inset:0;z-index:3;opacity:.17;mix-blend-mode:multiply;filter:blur(3.5px)" fill="#a8480a">
    ${palmFrond({ x: 1130, y: 80, length: 640, angle: 142, spread: 0.36, droop: -0.2 })}
    ${palmFrond({ x: 1120, y: 520, length: 500, angle: 188, spread: 0.36, droop: 0.28 })}
    ${palmFrond({ x: -50, y: 40, length: 590, angle: 38, spread: 0.34, droop: 0.22 })}
    ${palmFrond({ x: -50, y: 580, length: 430, angle: 8, spread: 0.36, droop: -0.26 })}
  </svg>`;

  const body = `
  <div class="abs" style="inset:0;background:linear-gradient(180deg,#fff0c9 0%,#ffd98a 26%,#ffbf58 54%,#ff9f3e 78%,#f58a2c 100%)"></div>
  <div class="abs" style="left:-170px;top:60px;width:1420px;height:1420px;border-radius:50%;background:radial-gradient(closest-side,rgba(255,250,214,.9) 0%,rgba(255,231,146,.55) 46%,rgba(255,214,112,0) 100%);z-index:1"></div>
  <div class="abs" style="left:150px;top:400px;width:780px;height:780px;border-radius:50%;background:radial-gradient(circle at 40% 34%,#ffe98f 0%,#ffcf3c 52%,#ffa81f 100%);box-shadow:0 0 130px 40px rgba(255,190,70,.55);z-index:2"></div>
  ${palms}

  <div class="abs" style="left:300px;top:150px;width:480px;height:290px;background:radial-gradient(closest-side,rgba(255,252,238,.95) 0%,rgba(255,248,222,.72) 45%,rgba(255,244,210,0) 100%);z-index:4"></div>
  ${logo({ top: 250, left: 410, width: 260 })}
  ${text('slogan', SLOGAN, `left:0;width:1080px;text-align:center;top:360px;font-style:italic;font-weight:400;font-size:27px;line-height:1.2;color:${SIENNA};z-index:6`, { cls: 'serif' })}

  ${text('headline', 'SMELLS LIKE', `left:0;width:1080px;text-align:center;top:412px;font-weight:500;font-size:70px;line-height:1;letter-spacing:.05em;color:${SIENNA};z-index:6`, { cls: 'serif' })}
  ${text('headline', 'SUMMER', `left:0;width:1080px;text-align:center;top:476px;font-style:italic;font-weight:500;font-size:148px;line-height:1;letter-spacing:.015em;color:${SIENNA};z-index:6`, { cls: 'serif' })}

  <svg class="abs" viewBox="0 0 1080 700" preserveAspectRatio="none" style="left:0;top:1120px;width:1080px;height:800px;z-index:7">
    <defs>
      <linearGradient id="dune" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffd597"/><stop offset="1" stop-color="#f0a95a"/></linearGradient>
    </defs>
    <path d="M0 110C210 30 380 150 600 110S930 30 1080 96V700H0Z" fill="url(#dune)"/>
  </svg>

  ${placeProduct(cream, { cx: 170, bottom: 1250, maxW: 214, maxH: 560, z: 10, shadow: SHADOW, contact: { color: CONTACT, scaleX: 0.92, height: 26, dy: -4 } })}
  ${placeProduct(edition, { cx: 372, bottom: 1248, maxW: 170, maxH: 510, z: 10, shadow: SHADOW, photoIndex: 0, contact: { color: CONTACT, scaleX: 0.9, height: 22, dy: -3 } })}
  ${placeProduct(edition, { cx: 660, bottom: 1248, maxW: 170, maxH: 510, z: 10, shadow: SHADOW, photoIndex: 2, contact: { color: CONTACT, scaleX: 0.9, height: 22, dy: -3 } })}
  ${placeProduct(edition, { cx: 516, bottom: 1262, maxW: 190, maxH: 570, z: 12, shadow: SHADOW, photoIndex: 1, contact: { color: CONTACT, scaleX: 0.9, height: 24, dy: -3 } })}

  ${placePhoto(crush, { left: 766, top: 700, width: 250, height: 250, radius: '50%', z: 9, border: `7px solid ${CREAM}`, shadow: '10px 20px 34px rgba(140,60,10,.36)', position: '50% 42%' })}
  ${placeProduct(travel, { cx: 882, bottom: 1250, maxW: 268, maxH: 232, z: 11, shadow: SHADOW, contact: { color: CONTACT, scaleX: 0.92, height: 20, dy: -3 } })}

  ${sparkle({ cx: 760, cy: 640, size: 44, color: '#fffbea', opacity: 0.95, z: 8 })}
  ${sparkle({ cx: 94, cy: 610, size: 30, color: '#fffbea', opacity: 0.9, z: 8 })}

  <svg class="abs" viewBox="0 0 1080 700" preserveAspectRatio="none" style="left:0;top:1236px;width:1080px;height:700px;z-index:20">
    <path d="M0 62C230 8 420 92 640 56S940 10 1080 54V700H0Z" fill="#fff4dc"/>
    <path d="M0 62C230 8 420 92 640 56S940 10 1080 54" fill="none" stroke="#ffffff" stroke-width="4"/>
  </svg>

  ${priceCell(cream, 64, 1296)}
  ${priceCell(edition, 554, 1296)}
  ${priceCell(crush, 64, 1408)}
  ${priceCell(travel, 554, 1408)}

  ${text('phrase', campaign.phrase, `left:64px;top:1536px;width:520px;font-style:italic;font-weight:400;font-size:32px;line-height:1.2;color:${SIENNA};z-index:21`, { cls: 'serif' })}
  <div class="cta" style="left:604px;top:1522px;width:412px;height:70px;background:linear-gradient(100deg,#b83d08,#982f06);z-index:21">
    ${text('cta', campaign.cta, `font-weight:600;font-size:27px;letter-spacing:.01em;color:#fffaf0`)}
  </div>
  ${signature({ color: 'rgba(214,120,50,.2)' })}`;

  return page({ css: '', body });
}
