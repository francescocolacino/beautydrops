import { chromium } from 'playwright';

/** Usa il browser di Playwright se installato, altrimenti Chrome o Edge di sistema. */
export async function launchBrowser() {
  const attempts = [{}, { channel: 'chrome' }, { channel: 'msedge' }];
  let lastError;
  for (const options of attempts) {
    try {
      return await chromium.launch({ headless: true, ...options });
    } catch (error) {
      lastError = error;
    }
  }
  throw new Error(`Nessun browser disponibile per il rendering: ${lastError?.message}`);
}
