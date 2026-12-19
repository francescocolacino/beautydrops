import { SLOGAN, logo, page, placePhoto, placeProduct, price, signature, text, windowLight } from './kit.js';

const TAUPE = '#43332c';
const TAUPE_SOFT = '#6a544a';
const LINE = 'rgba(67,51,44,.28)';

const SHADOW = 'drop-shadow(16px 18px 18px rgba(92,66,50,.34)) drop-shadow(2px 4px 5px rgba(92,66,50,.24))';
const CONTACT = 'rgba(84,58,42,.55)';

function ledgerRow(item, top, last) {
  const label = item.sub ? `${item.display} · ${item.sub}` : item.display;
  return `
  ${text('name', label, `left:64px;top:${top + 11}px;width:680px;font-weight:400;font-size:33px;line-height:1.2;color:${TAUPE};z-index:21`)}
  ${price(item.product.price, `left:760px;top:${top + 4}px;width:256px;text-align:right;font-weight:600;font-size:50px;line-height:1.1;color:${TAUPE};z-index:21`, { productKey: item.product.key })}
  ${last ? '' : `<div class="abs" style="left:64px;top:${top + 62}px;width:952px;height:1px;background:${LINE};z-index:21"></div>`}`;
}

export function summerFridaysStory(campaign) {
  const [balm, mask, oil, set] = campaign.selected;

  const body = `
  <div class="abs" style="inset:0;background:linear-gradient(176deg,#f7efe4 0%,#f1e4d6 48%,#e9d7c8 100%)"></div>
  ${windowLight({ angle: -20, top: 60, left: -260, opacity: 0.7 })}

  <div class="abs" style="left:0;top:1206px;width:1080px;height:714px;background:linear-gradient(180deg,#e5d1c1 0%,#dcc5b3 100%);z-index:3"></div>
  <div class="abs" style="left:0;top:1206px;width:1080px;height:1px;background:rgba(255,255,255,.7);z-index:4"></div>

  ${logo({ top: 250, left: 64, width: 260 })}
  ${text('slogan', SLOGAN, `left:64px;top:360px;font-style:italic;font-weight:400;font-size:27px;line-height:1.2;color:${TAUPE_SOFT};z-index:6`, { cls: 'serif' })}

  ${text('headline', 'EVERYDAY', `left:64px;top:412px;font-weight:400;font-size:82px;line-height:1;letter-spacing:.02em;color:${TAUPE};z-index:6`, { cls: 'serif' })}
  ${text('headline', 'BEAUTY', `left:64px;top:496px;font-weight:400;font-size:82px;line-height:1;letter-spacing:.02em;color:${TAUPE};z-index:6`, { cls: 'serif' })}
  ${text('headline', 'ESSENTIALS', `left:64px;top:580px;font-style:italic;font-weight:400;font-size:82px;line-height:1;letter-spacing:.02em;color:${TAUPE};z-index:6`, { cls: 'serif' })}

  ${placePhoto(balm, { left: 640, top: 262, width: 376, height: 600, radius: '188px 188px 12px 12px', z: 5, border: '1px solid rgba(255,255,255,.7)', shadow: '18px 26px 50px rgba(92,66,50,.24)' })}

  <div class="abs" style="left:92px;top:1120px;width:300px;height:110px;background:linear-gradient(180deg,#f4e9dc 0%,#e7d6c6 100%);border-radius:10px 10px 0 0;box-shadow:16px 22px 34px rgba(92,66,50,.2);z-index:7"></div>
  <div class="abs" style="left:408px;top:1160px;width:216px;height:70px;background:linear-gradient(180deg,#eedfd0 0%,#dfccba 100%);border-radius:10px 10px 0 0;box-shadow:14px 18px 28px rgba(92,66,50,.18);z-index:7"></div>
  <div class="abs" style="left:640px;top:1176px;width:376px;height:54px;background:linear-gradient(180deg,#f4e9dc 0%,#e9dacb 100%);border-radius:10px 10px 0 0;box-shadow:14px 18px 28px rgba(92,66,50,.18);z-index:7"></div>

  ${placeProduct(mask, { cx: 242, bottom: 1126, maxW: 230, maxH: 430, z: 9, shadow: SHADOW, contact: { color: CONTACT, scaleX: 0.8, height: 18, dy: -2 } })}
  ${placeProduct(oil, { cx: 516, bottom: 1166, maxW: 200, maxH: 320, z: 9, shadow: SHADOW, contact: { color: CONTACT, scaleX: 0.92, height: 16, dy: -2 } })}
  ${placeProduct(set, { cx: 828, bottom: 1182, maxW: 372, maxH: 240, z: 9, shadow: SHADOW, contact: { color: CONTACT, scaleX: 0.96, height: 16, dy: -2 } })}

  ${ledgerRow(balm, 1252, false)}
  ${ledgerRow(mask, 1316, false)}
  ${ledgerRow(oil, 1380, false)}
  ${ledgerRow(set, 1444, true)}

  ${text('phrase', campaign.phrase, `left:64px;top:1538px;font-style:italic;font-weight:400;font-size:36px;line-height:1.2;color:${TAUPE_SOFT};z-index:21`, { cls: 'serif' })}
  <div class="cta" style="left:596px;top:1522px;width:420px;height:70px;background:${TAUPE};z-index:21">
    ${text('cta', campaign.cta, `font-weight:500;font-size:28px;letter-spacing:.01em;color:#f8f0e6`)}
  </div>
  ${signature({ color: 'rgba(120,90,70,.13)' })}`;

  return page({ css: '', body });
}
