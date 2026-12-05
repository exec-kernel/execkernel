import {describe,it,expect} from 'vitest';
import {dictionaries} from './locale';
import {demos} from './catalog';
describe('shared translations and catalog',()=>{
  it('has matching nonempty EN/ES keys',()=>{
    expect(Object.keys(dictionaries.en).sort()).toEqual(Object.keys(dictionaries.es).sort());
    expect(Object.values(dictionaries.en).every(Boolean)).toBe(true);
    expect(Object.values(dictionaries.es).every(Boolean)).toBe(true);
  });
  it('contains four approved destinations and two apps per integration',()=>{
    expect(demos).toHaveLength(4);
    expect(new Set(demos.map(d=>d.path)).size).toBe(4);
    expect(demos.filter(d=>d.mode==='local')).toHaveLength(2);
  });
});
