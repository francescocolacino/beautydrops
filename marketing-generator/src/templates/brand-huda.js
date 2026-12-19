import { SLOGAN, cylinder, logo, page, placeProduct, price, signature, sparkle, sphere, text, windowLight } from './kit.js';

const PLUM = '#34173a';
const CREAM = '#fff4ef';
const GOLD = '#ecd29b';

const SHADOW = 'drop-shadow(16px 26px 26px rgba(90,40,100,.36)) drop-shadow(3px 6px 8px rgba(90,40,100,.26))';
const CONTACT = 'rgba(86,36,86,.62)';

const PEDESTAL_BODY = 'linear-gradient(90deg,#b783ad 0%,#e5bcd5 22%,#fff0f6 46%,#efc9dd 66%,#ad789f 100%)';
const PEDESTAL_RIM = 'linear-gradient(115deg,#fffafb 0%,#fbe5ee 52%,#f0cfe0 100%)';
const LILAC_BODY = 'linear-gradient(90deg,#9f86c4 0%,#cfbbe9 26%,#f1e8fb 50%,#c8b3e4 72%,#9076b8 100%)';
const LILAC_RIM = 'linear-gradient(115deg,#fbf7ff 0%,#eadff8 55%,#d9c9ef 100%)';
const NUDE_BODY = 'linear-gradient(90deg,#c99a84 0%,#ecccb6 26%,#fff0e4 50%,#e8c4ac 72%,#bd8a73 100%)';
const NUDE_RIM = 'linear-gradient(115deg,#fffaf4 0%,#faeadd 55%,#efd6c3 100%)';

function priceColumn(item, left, { highlight = false } = {}) {
  const width = 222;
  return `
  ${text('name', item.display, `left:${left}px;top:1372px;width:${width}px;text-align:center;font-weight:500;font-size:29px;line-height:1.16;color:${CREAM};text-wrap:balance;z-index:21`, { cls: 'wrap' })}
  ${price(item.product.price, `left:${left}px;top:1450px;width:${width}px;text-align:center;font-weight:600;font-size:${highlight ? 62 : 56}px;line-height:1;color:${GOLD};z-index:21`, { productKey: item.product.key })}`;
}

export function hudaStory(campaign) {
  const [hero, a, b, c] = campaign.selected;
  // Ordine visivo da sinistra: tubi, cipria, blush, gloss.
  const columns = [a, hero, b, c];
  const columnLeft = (index) => 64 + index * (222 + 21.3);

  const body = `
  <div class="abs" style="inset:0;background:linear-gradient(172deg,#cdb2e2 0%,#e4c0e0 28%,#f3cfdc 56%,#f6d6cf 80%,#efc4bf 100%)"></div>
  ${windowLight({ angle: -24, top: 120, left: -220, opacity: 0.38 })}
  <div class="abs" style="left:64px;top:600px;width:952px;height:900px;border-radius:476px 476px 0 0;background:linear-gradient(180deg,rgba(255,255,255,.55) 0%,rgba(255,240,244,.3) 60%,rgba(255,240,244,.08) 100%)"></div>
  <div class="abs" style="left:290px;top:140px;width:500px;height:300px;background:radial-gradient(closest-side,rgba(255,255,255,.92) 0%,rgba(255,255,255,.68) 42%,rgba(255,255,255,0) 100%)"></div>

  ${sphere({ cx: 984, cy: 700, r: 44, light: '#f5c9e0', mid: '#d68dbd', dark: '#9c5a93' })}
  ${sphere({ cx: 92, cy: 760, r: 28, light: '#f0d7f2', mid: '#c9a5da', dark: '#8d68a8' })}
  ${sphere({ cx: 960, cy: 840, r: 17, light: '#fbe3ea', mid: '#eeb4c6', dark: '#c0799a' })}
  ${sparkle({ cx: 120, cy: 650, size: 52, color: '#fffaf2', opacity: 0.95 })}
  ${sparkle({ cx: 880, cy: 668, size: 30, color: '#fffaf2', opacity: 0.9 })}

  ${logo({ top: 250, left: 410, width: 260 })}
  ${text('slogan', SLOGAN, `left:0;width:1080px;text-align:center;top:360px;font-style:italic;font-weight:400;font-size:27px;line-height:1.2;color:${PLUM}`, { cls: 'serif' })}

  ${text('eyebrow', 'HUDA BEAUTY —', `left:0;width:1080px;text-align:center;top:412px;font-weight:500;font-size:28px;letter-spacing:.42em;padding-left:.42em;color:${PLUM}`)}
  ${text('headline', 'YOUR MAKEUP', `left:0;width:1080px;text-align:center;top:452px;font-weight:500;font-size:78px;line-height:1;letter-spacing:.02em;color:${PLUM}`, { cls: 'serif' })}
  ${text('headline', 'OBSESSION', `left:0;width:1080px;text-align:center;top:524px;font-style:italic;font-weight:500;font-size:106px;line-height:1;letter-spacing:.015em;color:${PLUM}`, { cls: 'serif' })}

  ${cylinder({ cx: 540, top: 1032, width: 520, height: 330, rimHeight: 60, body: PEDESTAL_BODY, rim: PEDESTAL_RIM, z: 4, shadow: '0 30px 70px rgba(100,50,110,.25)' })}
  ${cylinder({ cx: 196, top: 1190, width: 276, height: 200, rimHeight: 44, body: LILAC_BODY, rim: LILAC_RIM, z: 6 })}
  ${cylinder({ cx: 884, top: 1190, width: 276, height: 200, rimHeight: 44, body: NUDE_BODY, rim: NUDE_RIM, z: 6 })}
  ${cylinder({ cx: 540, top: 1292, width: 380, height: 90, rimHeight: 40, body: PEDESTAL_BODY, rim: PEDESTAL_RIM, z: 8 })}

  ${placeProduct(hero, { cx: 540, bottom: 1062, maxW: 410, maxH: 400, z: 7, shadow: SHADOW, contact: { color: CONTACT, scaleX: 0.74, height: 30, dy: -8 } })}
  ${placeProduct(a, { cx: 106, bottom: 1212, maxW: 120, maxH: 306, z: 9, shadow: SHADOW, photoIndex: 0, contact: { color: CONTACT, scaleX: 0.9, height: 16, dy: -2 } })}
  ${placeProduct(a, { cx: 196, bottom: 1216, maxW: 120, maxH: 322, z: 10, shadow: SHADOW, photoIndex: 1, contact: { color: CONTACT, scaleX: 0.9, height: 16, dy: -2 } })}
  ${placeProduct(a, { cx: 286, bottom: 1212, maxW: 120, maxH: 306, z: 9, shadow: SHADOW, photoIndex: 2, contact: { color: CONTACT, scaleX: 0.9, height: 16, dy: -2 } })}
  ${placeProduct(c, { cx: 884, bottom: 1214, maxW: 244, maxH: 350, z: 9, shadow: SHADOW, contact: { color: CONTACT, scaleX: 0.9, height: 18, dy: -2 } })}
  ${placeProduct(b, { cx: 452, bottom: 1306, maxW: 100, maxH: 228, z: 11, shadow: SHADOW, photoIndex: 0, contact: { color: CONTACT, scaleX: 0.9, height: 14, dy: -2 } })}
  ${placeProduct(b, { cx: 540, bottom: 1316, maxW: 104, maxH: 240, z: 12, shadow: SHADOW, photoIndex: 1, contact: { color: CONTACT, scaleX: 0.9, height: 14, dy: -2 } })}
  ${placeProduct(b, { cx: 628, bottom: 1306, maxW: 100, maxH: 228, z: 11, shadow: SHADOW, photoIndex: 2, contact: { color: CONTACT, scaleX: 0.9, height: 14, dy: -2 } })}

  <div class="abs" style="left:-60px;top:1336px;width:1200px;height:640px;z-index:20;border-radius:50%/44px 44px 0 0;background:linear-gradient(180deg,#452049 0%,#34173a 34%,#2a1231 100%);box-shadow:0 -14px 34px rgba(60,20,70,.3)"></div>
  <div class="abs" style="left:-60px;top:1337px;width:1200px;height:60px;z-index:20;border-radius:50%/44px 44px 0 0;border-top:2px solid rgba(236,210,155,.6)"></div>

  ${columns.map((item, index) => priceColumn(item, columnLeft(index), { highlight: item === hero })).join('')}
  ${[1, 2, 3].map((index) => `<div class="abs" style="left:${columnLeft(index) - 11}px;top:1380px;width:1px;height:124px;background:rgba(236,210,155,.4);z-index:21"></div>`).join('')}

  ${text('phrase', campaign.phrase, `left:64px;top:1534px;font-style:italic;font-weight:400;font-size:36px;line-height:1.2;color:${CREAM};z-index:21`, { cls: 'serif' })}
  <div class="cta" style="left:596px;top:1522px;width:420px;height:70px;background:linear-gradient(100deg,#f3deb1,#dcb873);z-index:21">
    ${text('cta', campaign.cta, `font-weight:600;font-size:28px;letter-spacing:.01em;color:${PLUM}`)}
  </div>
  ${signature({ color: 'rgba(236,210,155,.13)' })}`;

  return page({ css: '', body });
}
