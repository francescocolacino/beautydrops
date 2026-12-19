import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { PATHS, ensureDir, toFileUrl } from '../utils/paths.js';
import { H, W } from './kit.js';

/** Scala cromatica ombre → luci del tessuto, un valore per punto di controllo. */
const channelTable = (stops, index) => stops.map((hex) => (Number.parseInt(hex.slice(1 + index * 2, 3 + index * 2), 16) / 255).toFixed(3)).join(' ');

function satinSvg({ stops, seed, angle, frequency, surfaceScale, azimuth, elevation }) {
  return `<!doctype html><html><body style="margin:0;background:#000">
<svg xmlns="http://www.w3.org/2000/svg" width="${W}" height="${H}">
  <defs>
    <filter id="satin" x="0" y="0" width="100%" height="100%" color-interpolation-filters="sRGB">
      <feTurbulence type="fractalNoise" baseFrequency="${frequency}" numOctaves="3" seed="${seed}"/>
      <feDiffuseLighting surfaceScale="${surfaceScale}" diffuseConstant="1.08" lighting-color="#fff">
        <feDistantLight azimuth="${azimuth}" elevation="${elevation}"/>
      </feDiffuseLighting>
      <feGaussianBlur stdDeviation="5"/>
      <feComponentTransfer>
        <feFuncR type="table" tableValues="${channelTable(stops, 0)}"/>
        <feFuncG type="table" tableValues="${channelTable(stops, 1)}"/>
        <feFuncB type="table" tableValues="${channelTable(stops, 2)}"/>
      </feComponentTransfer>
    </filter>
  </defs>
  <g transform="rotate(${angle} ${W / 2} ${H / 2})">
    <rect x="-1100" y="-1100" width="${W + 2200}" height="${H + 2200}" filter="url(#satin)"/>
  </g>
</svg></body></html>`;
}

/** Tessuto satinato generato con filtri SVG e salvato in assets/backgrounds/. */
export async function ensureSatin(browser, name, definition) {
  ensureDir(PATHS.backgrounds);
  const hash = crypto.createHash('sha256').update(JSON.stringify(definition)).digest('hex').slice(0, 10);
  const file = path.join(PATHS.backgrounds, `${name}-${hash}.png`);
  if (!fs.existsSync(file)) {
    const context = await browser.newContext({ viewport: { width: W, height: H } });
    const page = await context.newPage();
    await page.setContent(satinSvg(definition));
    await page.screenshot({ path: file, type: 'png', clip: { x: 0, y: 0, width: W, height: H } });
    await context.close();
  }
  return toFileUrl(file);
}

export const SATIN = {
  rare: {
    stops: ['#ae7c90', '#c698a6', '#dfb6b6', '#f0d0c2', '#fce4d4'],
    seed: 41,
    angle: -34,
    frequency: '0.0009 0.0032',
    surfaceScale: 96,
    azimuth: 240,
    elevation: 62,
  },
};

/** Foglia di palma per la luce filtrata del set Sol de Janeiro. */
export function palmFrond({ x, y, length, angle, spread = 0.34, leaflets = 17, droop = 0.24 }) {
  const parts = [];
  for (let i = 0; i < leaflets; i++) {
    const t = i / (leaflets - 1);
    const px = length * t;
    const py = droop * length * t * t;
    const leafLength = length * spread * Math.sin(Math.PI * Math.min(0.98, t * 0.92 + 0.08));
    const width = 15 - 10 * t;
    for (const side of [-1, 1]) {
      const tilt = (1.05 - 0.45 * t) * side;
      const tipX = px + Math.cos(tilt) * leafLength;
      const tipY = py + Math.sin(tilt) * leafLength;
      parts.push(`M${px.toFixed(1)} ${(py - width).toFixed(1)}L${tipX.toFixed(1)} ${tipY.toFixed(1)}L${(px + width * 1.6).toFixed(1)} ${(py + width).toFixed(1)}Z`);
    }
  }
  return `<g transform="translate(${x} ${y}) rotate(${angle})"><path d="${parts.join('')}"/></g>`;
}
