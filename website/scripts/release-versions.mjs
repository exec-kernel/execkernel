import { readFileSync } from 'node:fs';

const fields = Object.freeze({
  CORE_VERSION: 'core',
  API_VERSION: 'api',
  JS_SDK_VERSION: 'javascript_sdk',
});
const version = /^(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-[0-9A-Za-z]+(?:[.-][0-9A-Za-z]+)*)?$/;
// Uppercase template identifiers in canonical documentation are reserved.
// Keep ordinary numbers and unrelated lowercase template expressions intact.
const marker = /\{\{[ \t]*([A-Z][A-Z0-9_]*)[ \t]*\}\}/g;
const unfinishedVersion = /\{\{[ \t]*[A-Z][A-Z0-9_]*_VERSION\b/;

export function loadReleaseVersions(path) {
  const versions = JSON.parse(readFileSync(path, 'utf8'));
  const keys = Object.values(fields);
  if (!versions || typeof versions !== 'object' || Array.isArray(versions)
      || Object.keys(versions).length !== keys.length
      || keys.some(key => !Object.hasOwn(versions, key)
        || typeof versions[key] !== 'string' || version.exec(versions[key])?.[0] !== versions[key])) {
    throw new Error('Invalid release/versions.json: ' + path);
  }
  return Object.freeze(versions);
}

export function renderReleaseVersions(bytes, versions, source) {
  // Latin-1 is used only to discover ASCII markers, including in binary inputs.
  // A file without a marker is copied byte for byte.
  const probe = bytes.toString('latin1');
  if (!new RegExp(marker.source).test(probe) && !unfinishedVersion.test(probe)) {
    return bytes;
  }
  let text;
  try {
    text = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true }).decode(bytes);
  } catch (error) {
    throw new Error('Release marker in a non-UTF-8 documentation resource: ' + source, { cause: error });
  }
  const rendered = text.replace(marker, (token, key) => {
    if (!Object.hasOwn(fields, key)) throw new Error('Unknown documentation version marker ' + token + ' in ' + source);
    return versions[fields[key]];
  });
  if (unfinishedVersion.test(rendered)) throw new Error('Unresolved documentation version marker in ' + source);
  return Buffer.from(rendered, 'utf8');
}
