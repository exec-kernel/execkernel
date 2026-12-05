import {defineConfig} from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import {readFileSync,existsSync} from 'node:fs';
import {resolve} from 'node:path';

// Fixed, reviewed, non-secret application source. Built into the UI from the
// same files used for the backend and receiver images, not arbitrary paths.
const fromImage=existsSync(resolve('extension-source/webhook-lab.v1.json'));
const read=(local:string,name:string)=>readFileSync(resolve(fromImage?'extension-source/'+name:local),'utf8');
const fixture=read('../graphs/webhook-lab.v1.json','webhook-lab.v1.json');
const files={
 'Delivery.php':read('../backend/src/Delivery.php','Delivery.php'),
 'WebhookLabService.php':read('../backend/src/WebhookLabService.php','WebhookLabService.php'),
 'receive.cjs':read('../receiver/receive.cjs','receive.cjs')
};
export default defineConfig({
 base:'/webhook-lab/',
 define:{__A03_SOURCE__:JSON.stringify({fixture,files})},
 plugins:[react(),tailwindcss()],
 resolve:{dedupe:['react','react-dom']}
});
