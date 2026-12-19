import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { GENERATOR_ROOT, PATHS } from './utils/paths.js';

const PORT = Number(process.env.PREVIEW_PORT ?? 4177);
const ALLOWED_ROOTS = ['previews', 'output'].map((dir) => path.join(GENERATOR_ROOT, dir));
const TYPES = { '.html': 'text/html; charset=utf-8', '.png': 'image/png', '.zip': 'application/zip' };

if (!fs.existsSync(path.join(PATHS.previews, 'index.html'))) {
  console.error('Anteprima non trovata: esegui prima npm run generate:all');
  process.exit(1);
}

http
  .createServer((request, response) => {
    const url = decodeURIComponent(new URL(request.url, 'http://localhost').pathname);
    if (url === '/') {
      response.writeHead(302, { Location: '/previews/index.html' });
      response.end();
      return;
    }
    const file = path.normalize(path.join(GENERATOR_ROOT, url));
    const allowed = ALLOWED_ROOTS.some((root) => file.startsWith(root + path.sep));
    if (!allowed || !fs.existsSync(file) || !fs.statSync(file).isFile()) {
      response.writeHead(404);
      response.end('Non trovato');
      return;
    }
    response.writeHead(200, { 'Content-Type': TYPES[path.extname(file)] ?? 'application/octet-stream' });
    fs.createReadStream(file).pipe(response);
  })
  .listen(PORT, '127.0.0.1', () => {
    console.log(`Anteprima: http://localhost:${PORT}/`);
  });
