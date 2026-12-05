import type {Context} from '@execkernel/sdk';
type Localized=Record<'en'|'es',string>;
export type Service={id:string;name:Localized;description:Localized;duration_minutes:number};
type SlotFixture={id:string;day_offset:number;time_utc:string;available_services:string[]};
export type Agenda={version:'1.0.0';timezone:'UTC';services:Service[];slots:SlotFixture[]};
export type Slot={id:string;dayOffset:number;date:string;timeUtc:string;startEpoch:number;offered:boolean};
const localized=(v:unknown):v is Localized=>!!v&&typeof v==='object'&&['en','es'].every(k=>typeof (v as Record<string,unknown>)[k]==='string'&&!!(v as Record<string,unknown>)[k]);
export function parseAgenda(value:unknown):Agenda{
 const a=value as Agenda;
 if(!a||a.version!=='1.0.0'||a.timezone!=='UTC'||!Array.isArray(a.services)||a.services.length!==3||
  new Set(a.services.map(s=>s.id)).size!==3||!Array.isArray(a.slots)||a.slots.length!==12||new Set(a.slots.map(s=>s.id)).size!==12)throw new Error('Invalid booking fixture');
 for(const s of a.services)if(!s||!/^[a-z-]{1,40}$/.test(s.id)||!localized(s.name)||!localized(s.description)||!Number.isSafeInteger(s.duration_minutes)||s.duration_minutes<=0)throw new Error('Invalid service fixture');
 const ids=new Set(a.services.map(s=>s.id));
 for(const s of a.slots){
  if(!s||!Number.isSafeInteger(s.day_offset)||s.day_offset<0||s.day_offset>3||!['09:00','11:00','15:00'].includes(s.time_utc)||
   s.id!=='D'+s.day_offset+'-'+s.time_utc.replace(':','')||!Array.isArray(s.available_services)||new Set(s.available_services).size!==s.available_services.length||
   s.available_services.some(id=>!ids.has(id)))throw new Error('Invalid slot fixture');
 }
 return {version:a.version,timezone:a.timezone,services:a.services,slots:a.slots};
}
export const initialContext=(serviceId:string):Context=>({service_code:serviceId,slot_id:'',slot_start_epoch:0,slot_service_available:false,lead_seconds:-1,slot_reselected:false});
export function materialize(agenda:Agenda,serviceId:string,createdAt:number){
 if(!Number.isSafeInteger(createdAt)||createdAt<=0||!agenda.services.some(s=>s.id===serviceId))throw new Error('Invalid agenda anchor');
 const date=new Date(createdAt*1000);date.setUTCHours(0,0,0,0);
 const midnight=Math.floor(date.getTime()/1000),anchorDate=date.toISOString().slice(0,10);
 const slots:Slot[]=agenda.slots.map(s=>{
  const [h,m]=s.time_utc.split(':').map(Number);
  const startEpoch=midnight+s.day_offset*86400+h!*3600+m!*60;
  return {id:s.id,dayOffset:s.day_offset,date:new Date(startEpoch*1000).toISOString().slice(0,10),timeUtc:s.time_utc,startEpoch,offered:s.available_services.includes(serviceId)};
 });
 return {timezone:agenda.timezone,anchorDate,slots};
}
export function slotFacts(slot:Slot,now:number,reselected:boolean):Context{
 if(!Number.isSafeInteger(now)||now<=0)throw new Error('Invalid time observation');
 return {slot_id:slot.id,slot_start_epoch:slot.startEpoch,slot_service_available:slot.offered,lead_seconds:slot.startEpoch-now,slot_reselected:reselected};
}
