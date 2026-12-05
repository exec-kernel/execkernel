import {defineConfig} from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import {readFileSync,existsSync} from 'node:fs';
import {resolve} from 'node:path';
import {createHash} from 'node:crypto';

// Build-time references to the exact, fixed, intentionally viewable files.
// PHP json_encode default slash/Unicode escaping is reproduced for its digest.
const dir=existsSync(resolve('extension-source/chart-plugin.json'))?resolve('extension-source'):resolve('../backend/src');
const files=Object.fromEntries(['chart-plugin.json','ChartPlugin.php','ChartPayloadHook.php','PluginRegistration.php'].map(name=>[name,readFileSync(resolve(dir,name),'utf8')]));
const phpJson=JSON.stringify(files).replace(/\//g,'\\/').replace(/[^\u0000-\u007f]/g,c=>'\\u'+c.charCodeAt(0).toString(16).padStart(4,'0'));
const checksum=createHash('sha256').update(phpJson,'utf8').digest('hex');
const fixture=readFileSync(existsSync(resolve('extension-source/chart-lab.v1.json'))?resolve('extension-source/chart-lab.v1.json'):resolve('../graphs/chart-lab.v1.json'),'utf8');
export default defineConfig({
 base:'/chart-lab/',
 define:{__A02_SOURCE__:JSON.stringify({files,checksum,fixture})},
 plugins:[react(),tailwindcss()],
 resolve:{dedupe:['react','react-dom']}
});
