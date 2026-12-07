import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, writeFileSync, readFileSync, rmSync, copyFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';
import { loadReleaseVersions, renderReleaseVersions } from '../release-versions.mjs';

const first = { core: '0.2.0', api: '0.2.0', javascript_sdk: '0.2.0' };
const second = { core: '0.3.1', api: '0.4.2', javascript_sdk: '0.5.3-rc.1' };
const input = Buffer.from('Versión: {{CORE_VERSION}}\r\napi:{{API_VERSION}}\nweb:{{ API_VERSION }}\n@execkernel/sdk@{{JS_SDK_VERSION}}\nHistorical: 0.2.0; DSL: 1.0; {{user}}\n');
const output = 'Versión: 0.3.1\r\napi:0.4.2\nweb:0.4.2\n@execkernel/sdk@0.5.3-rc.1\nHistorical: 0.2.0; DSL: 1.0; {{user}}\n';

test('independent versions, repetitions, whitespace and historical values', () => {
  assert.equal(renderReleaseVersions(input, second, 'example.md').toString(), output);
  const binary = Buffer.from([0, 0xff, 1, 0x7b, 0x7b, 0x00]);
  assert.strictEqual(renderReleaseVersions(binary, second, 'image.png'), binary);
});
test('unknown, malformed and binary markers fail closed', () => {
  for (const token of ['{{UNKNOWN_VERSION}}', '{{API_VERSOIN}}', '{{API_VERSION', '{{API_VERSION}']) {
    assert.throws(() => renderReleaseVersions(Buffer.from(token), second, 'bad.md'), /marker/);
  }
  assert.throws(() => renderReleaseVersions(Buffer.concat([Buffer.from([0xff]), input]), second, 'bad.zip'), /non-UTF-8/);
});
test('manifest validation and production assembly update both languages and downloads', t => {
  const temp = mkdtempSync(join(tmpdir(), 'docs-release-versions-'));
  t.after(() => rmSync(temp, { recursive: true, force: true }));
  const core = join(temp, 'core'), api = join(temp, 'api'), web = join(core, 'website');
  const scripts = resolve(dirname(fileURLToPath(import.meta.url)), '..');
  function put(path, data) {
    mkdirSync(dirname(path), { recursive: true });
    writeFileSync(path, data);
  }
  const manifest = join(core, 'release/versions.json');
  for (const invalid of [{...first, api:'0.3.0\n'}, {...first, api:'latest'}, {...first, extra:'1.0.0'}, {core:'1.0.0'}]) {
    put(manifest, JSON.stringify(invalid));
    assert.throws(() => loadReleaseVersions(manifest), /Invalid/);
  }
  put(manifest, JSON.stringify(first));
  assert.deepEqual(loadReleaseVersions(manifest), first);
  put(join(web, 'docs-navigation.json'), JSON.stringify([{label:'Examples',pages:[
    {owner:'core',slug:'getting-started/installation'}, {owner:'api',slug:'getting-started/http-api-quickstart'},
  ]}]));
  for (const script of ['docs-site.mjs','prepare-docs.mjs','release-versions.mjs','render-staged-docs.mjs']) {
    mkdirSync(join(web,'scripts'), {recursive:true});
    copyFileSync(join(scripts,script),join(web,'scripts',script));
  }
  for (const [owner,slug] of [[core,'installation'],[api,'http-api-quickstart']]) {
    for (const lang of ['en','es']) put(join(owner,'docs',lang,'getting-started',slug+'.md'),input);
    mkdirSync(join(owner,'docs/assets'), {recursive:true});
    mkdirSync(join(owner,'docs/examples'), {recursive:true});
  }
  put(join(core,'docs/assets/picture.png'),Buffer.from([0xff,0x01,0x02]));
  put(join(api,'docs/examples/compose.yaml'),Buffer.from('image: execkernel/api:{{API_VERSION}}\n'));
  put(join(core,'docs/examples/install.sh'),Buffer.from('npm install @execkernel/sdk@{{JS_SDK_VERSION}}\n'));
  function build() {
    return spawnSync(process.execPath,[join(web,'scripts/prepare-docs.mjs')],{
      env:{...process.env,EXECKERNEL_API_DIR:api,DOCS_BASE_PATH:'/'},encoding:'utf8',
    });
  }
  const page = join(web,'src/content/docs/getting-started/http-api-quickstart.md');
  const spanish = join(web,'src/content/docs/es/getting-started/installation.md');
  const compose = join(web,'public/examples/compose.yaml');
  let result = build();
  assert.equal(result.status,0,result.stderr);
  assert.match(readFileSync(compose,'utf8'),/execkernel\/api:0\.2\.0/);
  put(manifest,JSON.stringify(second));
  result = build();
  assert.equal(result.status,0,result.stderr);
  assert.equal(readFileSync(page,'utf8'),output);
  assert.equal(readFileSync(spanish,'utf8'),output);
  assert.equal(readFileSync(compose,'utf8'),'image: execkernel/api:0.4.2\n');
  assert.equal(readFileSync(join(web,'public/examples/install.sh'),'utf8'),'npm install @execkernel/sdk@0.5.3-rc.1\n');
  assert.deepEqual(readFileSync(join(web,'public/docs-assets/picture.png')),Buffer.from([0xff,0x01,0x02]));
  assert.deepEqual(readFileSync(join(api,'docs/en/getting-started/http-api-quickstart.md')),input);
  assert.match(readFileSync(join(api,'docs/examples/compose.yaml'),'utf8'),/\{\{API_VERSION\}\}/);
  // A bad marker cannot delete the last successful staging output.
  put(join(api,'docs/examples/invalid.yaml'),'image: {{UNSUPPORTED_VERSION}}\n');
  result=build();
  assert.notEqual(result.status,0);
  assert.equal(readFileSync(compose,'utf8'),'image: execkernel/api:0.4.2\n');
  // The actual review entry point renders the same bytes from the same manifest.
  const staging=join(temp,'review');
  put(join(staging,'page.md'),input);
  result=spawnSync(process.execPath,[join(web,'scripts/render-staged-docs.mjs'),manifest,staging],{encoding:'utf8'});
  assert.equal(result.status,0,result.stderr);
  assert.equal(readFileSync(join(staging,'page.md'),'utf8'),output);
});
