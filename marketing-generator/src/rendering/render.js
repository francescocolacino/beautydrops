import fs from 'node:fs';
import path from 'node:path';
import sharp from 'sharp';
import { PATHS, ensureDir, toFileUrl } from '../utils/paths.js';
import { H, W } from '../templates/kit.js';

const INSPECT_PAGE = () => {
  const box = (el) => {
    const r = el.getBoundingClientRect();
    return { left: r.left, top: r.top, right: r.right, bottom: r.bottom, width: r.width, height: r.height };
  };
  // Ingombro reale del testo, non del riquadro che lo contiene.
  const textBox = (el) => {
    const range = document.createRange();
    range.selectNodeContents(el);
    return box(range);
  };
  return {
    texts: [...document.querySelectorAll('.t')].map((el) => {
      const style = getComputedStyle(el);
      return {
        role: el.dataset.role,
        text: el.textContent.trim(),
        rect: textBox(el),
        fontSize: Number.parseFloat(style.fontSize),
        fontWeight: Number.parseInt(style.fontWeight, 10),
        fontFamily: style.fontFamily,
        color: style.color,
        overflowX: style.whiteSpace === 'nowrap' && el.style.width ? el.scrollWidth - el.clientWidth : 0,
        productKey: el.dataset.productKey ?? null,
        price: el.dataset.price ?? null,
      };
    }),
    products: [...document.querySelectorAll('[data-qa="product"]')].map((el) => ({
      key: el.dataset.productKey,
      rect: box(el),
      layoutWidth: el.offsetWidth,
      layoutHeight: el.offsetHeight,
      naturalWidth: el.naturalWidth,
      naturalHeight: el.naturalHeight,
      isPhoto: el.dataset.mode === 'photo',
    })),
    logo: [...document.querySelectorAll('[data-qa="logo"]')].map((el) => ({
      src: decodeURI(el.src),
      rect: box(el),
      naturalWidth: el.naturalWidth,
      naturalHeight: el.naturalHeight,
    })),
    fontsLoaded: [...document.fonts].filter((f) => f.status === 'loaded').map((f) => `${f.family} ${f.weight} ${f.style}`),
  };
};

/**
 * Esporta una storia e raccoglie ciò che serve al controllo qualità: misure
 * reali dal browser e una versione senza testi per misurare il contrasto.
 */
export async function renderStory(browser, { html, outputFile }) {
  ensureDir(PATHS.tmp);
  ensureDir(path.dirname(outputFile));
  const htmlFile = path.join(PATHS.tmp, `${path.basename(outputFile, '.png')}.html`);
  fs.writeFileSync(htmlFile, html);

  const context = await browser.newContext({ viewport: { width: W, height: H }, deviceScaleFactor: 1 });
  const page = await context.newPage();
  const failedRequests = [];
  page.on('requestfailed', (request) => failedRequests.push(request.url()));

  await page.goto(toFileUrl(htmlFile), { waitUntil: 'load' });
  await page.evaluate(() => document.fonts.ready);
  await page.evaluate(() =>
    Promise.all(
      [...document.images].map((img) =>
        img.complete ? null : new Promise((resolve) => { img.onload = resolve; img.onerror = resolve; }),
      ),
    ),
  );

  const layout = await page.evaluate(INSPECT_PAGE);
  await page.screenshot({ path: outputFile, type: 'png', clip: { x: 0, y: 0, width: W, height: H } });

  await page.addStyleTag({ content: '.t{visibility:hidden!important}' });
  const noTextBuffer = await page.screenshot({ type: 'png', clip: { x: 0, y: 0, width: W, height: H } });
  await context.close();

  const background = await sharp(noTextBuffer).removeAlpha().raw().toBuffer({ resolveWithObject: true });
  return { layout, background, failedRequests };
}
