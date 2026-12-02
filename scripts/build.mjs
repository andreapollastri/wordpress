// The demo's "asset build": no dependencies, it only records that it ran.
// Cipi runs it in each new release, before the release goes live, when the app
// was created (or edited) with --node-build="npm run build".
import { existsSync, readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const out = join(root, 'wp-content/themes/cipi-blog/assets/build-info.json');
const revisionFile = join(root, 'REVISION');

const info = {
  builtAt: new Date().toISOString().replace(/\.\d+Z$/, 'Z'),
  node: process.versions.node,
  revision: existsSync(revisionFile) ? readFileSync(revisionFile, 'utf8').trim() : null,
};

mkdirSync(dirname(out), { recursive: true });
writeFileSync(out, JSON.stringify(info, null, 2) + '\n');
console.log(`build-info.json written: ${info.builtAt}, Node ${info.node}`);
