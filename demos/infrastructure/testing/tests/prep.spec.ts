import { test, expect } from '@playwright/test';

const routes = [
  ['/','showcase','portal'],
  ['/returns/','returns-center','local'],
  ['/support/','technical-support','remote'],
  ['/configurator/','product-configurator','local'],
  ['/booking/','booking-assistant','remote']
] as const;

test('gateway blocks direct engine access and unknown routes', async ({ request }) => {
  expect((await request.get('/healthz')).ok()).toBeTruthy();
  expect((await request.post('/execkernel/session/start',{data:{flow:'showcase-prep-smoke'}})).status()).toBe(404);
  expect((await request.get('/unknown/')).status()).toBe(404);
});
for (const [prefix,id,mode] of routes) {
  test(id+' renders its own independent entry and assets', async ({ page }) => {
    const failures:string[]=[];
    page.on('pageerror',e=>failures.push(e.message));
    const response=await page.goto(prefix);
    expect(response?.ok()).toBeTruthy();
    await expect(page.locator('main')).toHaveAttribute('data-app',id);
    expect(failures).toEqual([]);
  });
  if(mode==='portal')continue;
  test(id+' workspace isolation and reset',async({playwright,baseURL})=>{
    const a=await playwright.request.newContext({baseURL});
    const b=await playwright.request.newContext({baseURL});
    try{
      const health=await a.get(prefix+'api/healthz');
      expect(health.ok()).toBeTruthy();
      expect(await health.json()).toEqual({status:'ok',app:id,mode});
      const first=await a.get(prefix+'api/workspace');
      expect(first.ok()).toBeTruthy();
      const one=await first.json();
      const cookies=first.headers()['set-cookie']||'';
      expect(cookies.toLowerCase()).toContain('httponly');
      expect(cookies.toLowerCase()).toContain('samesite=strict');
      expect(cookies).toContain('Path='+prefix);
      expect(JSON.stringify(one)).not.toContain('token');
      const two=await (await b.get(prefix+'api/workspace')).json();
      expect(two.workspaceId).not.toBe(one.workspaceId);
      expect(await (await a.get(prefix+'api/workspace')).json()).toEqual(one);
      expect((await a.post(prefix+'api/workspace/reset')).status()).toBe(403);
      expect((await a.post(prefix+'api/workspace/reset',{headers:{Origin:'https://invalid.example'}})).status()).toBe(403);
      const reset=await a.post(prefix+'api/workspace/reset',{headers:{Origin:new URL(baseURL!).origin}});
      expect(reset.ok()).toBeTruthy();
      expect((await reset.json()).workspaceId).not.toBe(one.workspaceId);
      expect(await (await b.get(prefix+'api/workspace')).json()).toEqual(two);
    }finally{await a.dispose();await b.dispose();}
  });
}
