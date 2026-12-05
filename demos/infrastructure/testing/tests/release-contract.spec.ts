import {test, expect} from '@playwright/test';

const sections={
  basic:['/graph-basics/','/labels-metadata/','/terminal-outputs/','/context-conditions/'],
  advanced:['/custom-rules/','/chart-lab/','/webhook-lab/','/qr-pass/'],
  app:['/support/','/returns/','/booking/','/configurator/']
};

test('C07 catalog exposes exactly the 12 approved demos in EN and ES',async({page})=>{
  await page.goto('/');
  await expect(page.locator('[data-catalog]')).toHaveCount(3);
  const routes=Object.values(sections).flat();
  await expect(page.locator('a[data-demo]')).toHaveCount(12);
  for(const [section,paths] of Object.entries(sections)){
    const links=page.locator(`[data-catalog="${section}"] a[data-demo]`);
    await expect(links).toHaveCount(4);
    expect(await links.evaluateAll(xs=>xs.map(x=>x.getAttribute('href')))).toEqual(paths);
  }
  await expect(page.locator('a[href="/playground/"],a[href="/expenses/"]')).toHaveCount(0);
  await page.getByRole('button',{name:'ES',exact:true}).click();
  await expect(page.locator('a[data-demo]')).toHaveCount(12);
  expect(await page.locator('a[data-demo]').evaluateAll(xs=>xs.map(x=>x.getAttribute('href')))).toEqual(routes);
});

test('C07 twelve pages work while the two frozen demos are not served',async({request})=>{
  for(const path of Object.values(sections).flat()){
    const response=await request.get(path);
    expect(response.status(),path).toBe(200);
  }
  for(const path of ['/playground/','/playground/api/healthz','/expenses/','/expenses/api/healthz']){
    const response=await request.get(path);
    expect(response.status(),path).toBe(404);
  }
});

test('C07 approved Node and PHP backends are healthy',async({request})=>{
  for(const path of ['/returns/api/healthz','/configurator/api/healthz',
                     '/support/api/healthz','/booking/api/healthz',
                     '/graph-basics/api/healthz','/labels-metadata/api/healthz',
                     '/custom-rules/api/healthz','/chart-lab/api/healthz']){
    const result=await request.get(path);
    expect(result.status(),path).toBe(200);
  }
});
