import { SLOGAN, cylinder, logo, page, placeProduct, price, signature, sparkle, text } from './kit.js';

const WINE = '#4a1f33';
const SHADOW = 'drop-shadow(16px 24px 24px rgba(90,40,60,.42)) drop-shadow(3px 6px 7px rgba(90,40,60,.3))';
const CONTACT = 'rgba(90,40,60,.62)';

function panelCell(item, left, top) {
  return `
  ${text('name', item.display, `left:${left}px;top:${top}px;width:450px;font-weight:500;font-size:29px;line-height:1.16;color:${WINE};z-index:21`)}
  ${price(item.product.price, `left:${left}px;top:${top + 40}px;width:430px;font-weight:600;font-size:54px;line-height:1;color:${WINE};z-index:21`, { productKey: item.product.key })}`;
}

export function rareStory(campaign, { satinUrl }) {
  const [hero, matte, luminizer, contour] = campaign.selected;

  const body = `
  <div class="abs" style="inset:0;background:url('${satinUrl}') center/cover"></div>
  <div class="abs" style="inset:0;background:linear-gradient(180deg,rgba(255,240,226,.1) 0%,rgba(255,240,226,0) 34%,rgba(120,60,86,.16) 100%)"></div>

  <div class="abs" style="left:190px;top:130px;width:700px;height:330px;background:radial-gradient(closest-side,rgba(255,247,238,.95) 0%,rgba(255,241,228,.74) 45%,rgba(255,238,224,0) 100%)"></div>
  <div class="abs" style="left:40px;top:560px;width:1000px;height:760px;border-radius:50%;background:radial-gradient(closest-side,rgba(255,244,226,.86) 0%,rgba(255,226,196,.46) 54%,rgba(255,220,190,0) 100%);z-index:2"></div>
  <div class="abs" style="left:170px;top:640px;width:740px;height:740px;border-radius:50%;border:2px solid rgba(214,172,108,.75);box-shadow:0 0 30px rgba(255,236,196,.6);z-index:3"></div>

  ${sparkle({ cx: 148, cy: 690, size: 58, color: '#fffaf0', opacity: 0.95 })}
  ${sparkle({ cx: 948, cy: 650, size: 38, color: '#fffaf0', opacity: 0.95 })}
  ${sparkle({ cx: 984, cy: 1000, size: 24, color: '#fffaf0', opacity: 0.9 })}

  ${logo({ top: 250, left: 410, width: 260 })}
  ${text('slogan', SLOGAN, `left:0;width:1080px;text-align:center;top:360px;font-style:italic;font-weight:400;font-size:27px;line-height:1.2;color:${WINE};z-index:6`, { cls: 'serif' })}

  ${text('headline', 'YOUR NATURAL', `left:0;width:1080px;text-align:center;top:410px;font-weight:500;font-size:70px;line-height:1;letter-spacing:.03em;color:${WINE};z-index:6`, { cls: 'serif' })}
  ${text('headline', 'GLOW', `left:0;width:1080px;text-align:center;top:474px;font-style:italic;font-weight:500;font-size:132px;line-height:1;letter-spacing:.03em;color:${WINE};z-index:6`, { cls: 'serif' })}

  ${cylinder({ cx: 540, top: 1192, width: 960, height: 150, rimHeight: 104, body: 'linear-gradient(90deg,#c7929f 0%,#ecc7c4 26%,#fdeadd 50%,#ecc3bd 74%,#bb8494 100%)', rim: 'radial-gradient(ellipse at 44% 30%,#fff6ec 0%,#fbe3d5 56%,#efc8c0 100%)', z: 4, shadow: '0 30px 60px rgba(90,40,60,.3)' })}

  ${placeProduct(contour, { cx: 230, bottom: 1236, maxW: 300, maxH: 500, z: 7, shadow: SHADOW, contact: { color: CONTACT, scaleX: 0.86, height: 24, dy: -4 } })}
  ${placeProduct(luminizer, { cx: 858, bottom: 1236, maxW: 300, maxH: 470, z: 7, shadow: SHADOW, contact: { color: CONTACT, scaleX: 0.86, height: 24, dy: -4 } })}
  ${placeProduct(hero, { cx: 540, bottom: 1262, maxW: 360, maxH: 620, z: 9, shadow: SHADOW, contact: { color: CONTACT, scaleX: 0.86, height: 28, dy: -4 } })}
  ${placeProduct(matte, { cx: 306, bottom: 1288, maxW: 196, maxH: 196, z: 11, shadow: SHADOW, contact: { color: CONTACT, scaleX: 0.8, height: 22, dy: -6 } })}

  <div class="abs" style="left:40px;top:1308px;width:1000px;height:236px;border-radius:28px;background:rgba(255,246,238,.82);box-shadow:0 18px 44px rgba(90,40,60,.28),inset 0 1px 0 rgba(255,255,255,.9);backdrop-filter:blur(14px);z-index:20"></div>

  ${panelCell(hero, 76, 1322)}
  ${panelCell(matte, 566, 1322)}
  <div class="abs" style="left:76px;top:1426px;width:928px;height:1px;background:rgba(74,31,51,.2);z-index:21"></div>
  ${panelCell(luminizer, 76, 1436)}
  ${panelCell(contour, 566, 1436)}

  ${text('phrase', campaign.phrase, `left:64px;top:1556px;font-style:italic;font-weight:400;font-size:32px;line-height:1.2;color:${WINE};z-index:21`, { cls: 'serif' })}
  <div class="cta" style="left:596px;top:1550px;width:420px;height:50px;background:${WINE};z-index:21">
    ${text('cta', campaign.cta, `font-weight:500;font-size:26px;letter-spacing:.01em;color:#fff3e8`)}
  </div>
  ${signature({ color: 'rgba(255,245,235,.24)' })}`;

  return page({ css: '', body });
}
