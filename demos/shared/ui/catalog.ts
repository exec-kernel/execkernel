import type { MessageKey } from './locale';
export type AppId='technical-support'|'returns-center'|'product-configurator'|'booking-assistant';
export type Demo = {id:AppId; path:string; title:MessageKey; description:MessageKey; focus:MessageKey; mode:'local'|'remote'; accent:string; code:string; ready?:boolean};
export const demos: readonly Demo[] = [
  {id:'technical-support',path:'/support/',title:'appSupport',description:'descSupport',focus:'focusSupport',mode:'remote',accent:'#2563eb',code:'01',ready:true},
  {id:'returns-center',path:'/returns/',title:'appReturns',description:'descReturns',focus:'focusReturns',mode:'local',accent:'#14835e',code:'02',ready:true},
  {id:'product-configurator',path:'/configurator/',title:'appConfigurator',description:'descConfigurator',focus:'focusConfigurator',mode:'local',accent:'#7553c6',code:'03',ready:true},
  {id:'booking-assistant',path:'/booking/',title:'appBooking',description:'descBooking',focus:'focusBooking',mode:'remote',accent:'#087f86',code:'05',ready:true}
];
export function getDemo(id:string):Demo {
  const demo=demos.find(d=>d.id===id);
  if(!demo) throw new Error('Unknown showcase application');
  return demo;
}
