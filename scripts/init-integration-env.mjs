import { readFileSync, writeFileSync } from 'node:fs';
import { randomBytes } from 'node:crypto';
import { fileURLToPath } from 'node:url';
const template = new URL('../.env.integration.example', import.meta.url);
const target = new URL('../.env.integration', import.meta.url);
let content = readFileSync(template, 'utf8').replaceAll('REPLACE_GENERATE_RANDOM', () => randomBytes(32).toString('hex'));
if (process.argv[2]) {
  const url = new URL(process.argv[2]);
  if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password || url.pathname !== '/' || url.search || url.hash) {
    throw new Error('Supply the WordPress origin, for example http://EC2_IP:8080');
  }
  content = content.replace('http://REPLACE_EC2_IP:8080', url.origin);
}
writeFileSync(target, content, { flag: 'wx', mode: 0o600 });
console.log(`Created ${fileURLToPath(target)}. Existing files are never overwritten. Set WP_PUBLIC_URL before deployment.`);
