import {defineConfig} from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import {readFileSync,existsSync} from 'node:fs';
import {resolve} from 'node:path';
import {createHash} from 'node:crypto';

// Fixed reviewed application sources, from the same build inputs as PHP.
// PHP json_encode with default flags escapes slash and non-ASCII UTF-16
// units. Preserve insertion order, matching PluginRegistration::FILES.
const names=['qr-pass-plugin.json','QrPassType.php','QrPassPayloadHook.php','QrPassPlugin.php','PluginRegistration.php'] as const;
const bundled=existsSync(resolve('extension-source/qr-pass.v1.json'));
const read=(local:string,file:string)=>readFileSync(resolve(bundled?'extension-source/'+file:local),'utf8');
const fixture=read('../graphs/qr-pass.v1.json','qr-pass.v1.json');
const files=Object.fromEntries(names.map(name=>[name,read('../backend/src/'+name,name)]));
const encoded=JSON.stringify(files).replace(/\//g,'\\/').replace(/[\u0080-\uffff]/g,c=>'\\u'+c.charCodeAt(0).toString(16).padStart(4,'0'));
const extensionChecksum=createHash('sha256').update(encoded).digest('hex');
export default defineConfig({
 base:'/qr-pass/',
 define:{__A04_SOURCE__:JSON.stringify({fixture,files,extensionChecksum})},
 plugins:[react(),tailwindcss()],
 resolve:{dedupe:['react','react-dom']}
});
