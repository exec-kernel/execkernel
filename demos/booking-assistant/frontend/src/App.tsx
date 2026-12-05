import {useEffect,useRef,useState,type ReactNode} from 'react';
import {LocaleProvider,LanguageSwitch,useLocale} from '../shared/ui/locale';
import {Button,Panel,Notice} from '../shared/ui/primitives';
import {edgeLabel} from '../shared/contracts/inspection';
import {BookingInspector} from './BookingInspector';
import {useBooking} from './useBooking';
import {candidateEdge,cancelledEdge,expiryEdge,expired,selectable,type CaseView,type Slot,type Edge,type Service} from './api';
import {copy,dayName,fullDate,monthName,countdown,recoveryText,feedbackText} from './copy';
type Model=ReturnType<typeof useBooking>;
type SymbolName='wrench'|'oil'|'check'|'gauge'|'calendar'|'clock'|'arrow'|'back'|'refresh'|'reset'|'shield'|'receipt'|'warning';
function Icon({name,size=20}:{name:SymbolName;size?:number}){
 const paths:Record<SymbolName,ReactNode>={
 wrench:<path d="M14.7 6.4a5.5 5.5 0 0 0-7-3.2l3.4 3.4-1.3 3.2-3.2 1.3-3.4-3.4a5.5 5.5 0 0 0 7 7l6.8 6.8a2.1 2.1 0 0 0 3-3l-6.8-6.8a5.5 5.5 0 0 0 1.5-5.3Z"/>,
 oil:<><path d="M12 2s-6.5 7-6.5 12a6.5 6.5 0 0 0 13 0C18.5 9 12 2 12 2Z"/><path d="M9 15a3 3 0 0 0 3 3"/></>,
 check:<><rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4V2h6v2M8 12l3 3 5-6"/></>,
 gauge:<><path d="M4 19a10 10 0 1 1 16 0Z"/><path d="m12 15 5-5M5 15h1M7 8l1 1M12 5v2M18 15h1"/></>,
 calendar:<><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4M17 3v4M3 10h18M7 14h2M12 14h2M7 17h2"/></>,
 clock:<><circle cx="12" cy="12" r="9"/><path d="M12 7v5l4 2"/></>,
 arrow:<path d="M3 12h17m-6-6 6 6-6 6"/>,back:<path d="M21 12H4m6-6-6 6 6 6"/>,
 refresh:<><path d="M20 7v5h-5M4 17v-5h5"/><path d="M20 12a8 8 0 0 0-14-5M4 12a8 8 0 0 0 14 5"/></>,
 reset:<><path d="M4 8V3m0 5h5"/><path d="M4 8a9 9 0 1 1-1 8"/></>,
 shield:<><path d="m12 3 8 3v6c0 5-5 8-8 9-3-1-8-4-8-9V6z"/><path d="m8 12 3 3 5-6"/></>,
 receipt:<><path d="M5 3v18l3-2 4 2 4-2 3 2V3l-3 2-4-2-4 2zM9 10h6M9 14h6"/></>,
 warning:<><path d="m12 3 10 18H2zM12 9v5M12 17v.1"/></>
 };
 return <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.65" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">{paths[name]}</svg>;
}
function ServiceIcon({id}:{id:string}){return <Icon name={id==='oil-service'?'oil':id==='vehicle-check'?'check':'gauge'} size={26}/>;}
function Reset({model}:{model:Model}){
 const {lang}=useLocale(),c=copy(lang),[open,setOpen]=useState(false),[ack,setAck]=useState(false);
 return <Panel open={open} onOpenChange={v=>{setOpen(v);if(v)setAck(false);}} title={c.resetTitle} description={c.resetDesc}
 trigger={<Button data-testid="reset-workspace" disabled={model.busy||!model.result} className="mp-quiet"><Icon name="reset" size={16}/>{c.reset}</Button>}>
 {model.ack&&<label className="mp-checkbox"><input type="checkbox" data-testid="ack-reset" checked={ack} onChange={e=>setAck(e.target.checked)}/>{c.resetAck}</label>}
 <div className="mp-dialog-actions"><Button onClick={()=>setOpen(false)}>{c.cancel}</Button><Button className="mp-danger" data-testid="confirm-reset" disabled={model.busy||(model.ack&&!ack)} onClick={()=>{setOpen(false);void model.reset(ack);}}>{c.resetConfirm}</Button></div>
 </Panel>;
}
function Cancel({edge,model}:{edge:Edge;model:Model}){
 const {lang}=useLocale(),c=copy(lang),[open,setOpen]=useState(false);
 return <Panel open={open} onOpenChange={setOpen} title={c.cancelTitle} description={c.cancelDesc}
 trigger={<Button data-testid={'edge-'+edge.id} className="mp-cancel" disabled={model.locked||!selectable(edge)}>{edge.label}</Button>}>
 <div className="mp-dialog-actions"><Button onClick={()=>setOpen(false)}>{c.cancel}</Button><Button className="mp-danger" data-testid="confirm-cancel" disabled={model.locked||!selectable(edge)} onClick={()=>{setOpen(false);void model.next(edge);}}>{c.cancelConfirm}</Button></div>
 </Panel>;
}
function Stage({step}:{step:number}){
 const {lang}=useLocale(),c=copy(lang);
 return <ol className="mp-progress" role="list" aria-label={c.status}>{[c.step1,c.step2,c.step3,c.step4].map((v,i)=><li key={i} aria-current={step===i+1?'step':undefined} data-done={step>i+1}><span className="mp-step-num" aria-hidden="true">{step>i+1?'✓':String(i+1).padStart(2,'0')}</span><span>{v}</span></li>)}</ol>;
}
function Timer({model}:{model:Model}){
 const {lang}=useLocale(),c=copy(lang);
 if(!model.case||model.case.state.isTerminal||model.secondsLeft===null)return null;
 const ended=expired(model.case);
 return <div className={'mp-timer'+(ended?' mp-timer-ended':'')} data-testid="booking-timer"><span className="mp-timer-icon"><Icon name="clock" size={22}/></span><div><span>{c.window}</span><strong data-testid="countdown" aria-label={c.window}>{ended?'00:00':countdown(Math.min(model.secondsLeft,model.catalog?.policy.windowSeconds??model.secondsLeft))}</strong></div><small>{ended?c.expiry:model.secondsLeft===0?c.timerEnd:c.timerHint}</small></div>;
}
function ServicePicker({model,selected,onSelect}:{model:Model;selected:string;onSelect:(id:string)=>void}){
 const {lang}=useLocale(),c=copy(lang);
 return <section className="mp-section" data-testid="service-picker"><div className="mp-section-heading"><span className="mp-index">01 / {c.step1}</span><h2>{c.serviceTitle}</h2><p>{c.serviceIntro}</p></div>
 <div className="mp-service-list" role="group" aria-label={c.serviceTitle}>
 {model.catalog?.services.map(s=><button className="mp-service" key={s.id} data-testid={'service-'+s.id} aria-pressed={selected===s.id} disabled={model.locked} onClick={()=>onSelect(s.id)}>
 <span className="mp-service-icon"><ServiceIcon id={s.id}/></span><span className="mp-service-text"><strong>{s.name[lang]}</strong><small>{s.description[lang]}</small></span><span className="mp-duration">{s.duration_minutes} {c.minutes}</span><span className="mp-radio" aria-hidden="true"/></button>)}
 </div>
 <div className="mp-main-actions"><Button className="mp-primary" data-testid="start-booking" disabled={model.locked||!selected} onClick={()=>void model.start(selected)}>{c.start}<Icon name="arrow"/></Button></div>
 </section>;
}
function Calendar({model,day,setDay,slotId,setSlot}:{model:Model;day:number;setDay:(d:number)=>void;slotId:string;setSlot:(s:string)=>void}){
 const {lang}=useLocale(),c=copy(lang),cs=model.case!;
 const dates=Array.from(new Map(cs.agenda.slots.map(s=>[s.dayOffset,s.date])).entries()).sort(([a],[b])=>a-b);
 const candidate=cs.payload.edges.find(candidateEdge),picked=cs.agenda.slots.find(s=>s.id===slotId);
 const blocked=model.locked||expired(cs);
 return <section className="mp-section" data-testid="calendar"><div className="mp-section-heading"><span className="mp-index">02 / {c.step2}</span><h2>{cs.state.nodeId===30?cs.payload.title:c.agenda}</h2><p>{c.agendaIntro}</p></div>
 <div className="mp-calendar-head"><span><Icon name="calendar" size={18}/>{c.selectDay}</span><span className="mp-utc">UTC</span></div>
 <div className="mp-dates" role="group" aria-label={c.selectDay}>{dates.map(([offset,date])=><button className="mp-day" key={offset} data-testid={'day-'+offset} aria-pressed={day===offset} disabled={blocked} onClick={()=>{setDay(offset);setSlot('');}}>
 <span>{dayName(date,lang)}</span><strong>{date.slice(-2)}</strong><small>{monthName(date,lang)}</small><span className="mp-sr"> {date.slice(0,4)}</span></button>)}</div>
 <div className="mp-calendar-head mp-time-head"><span><Icon name="clock" size={18}/>{c.time}</span><span className="mp-utc">UTC</span></div>
 <div className="mp-slots" role="group" aria-label={c.selectTime}>{cs.agenda.slots.filter(s=>s.dayOffset===day).map(s=><button key={s.id} data-testid={'slot-'+s.id} className={'mp-slot'+(!s.offered?' mp-slot-unoffered':'')} aria-pressed={slotId===s.id} disabled={blocked} onClick={()=>setSlot(s.id)}>
 <strong>{s.timeUtc}</strong><small><span aria-hidden="true" className="mp-dot"/>{s.offered?c.offered:c.notOffered}</small></button>)}</div>
 {picked&&<div className="mp-candidate" data-testid="candidate"><div><span className="mp-index">{c.candidate}</span><strong>{fullDate(picked.date,lang)} · {picked.timeUtc} UTC</strong><small>{c.candidateNote}</small></div><span className="mp-tag">{picked.offered?c.offered:c.notOffered}</span></div>}
 {candidate&&<div className="mp-main-actions"><Button className="mp-primary" data-testid={'edge-'+candidate.id} disabled={blocked||!picked} onClick={()=>void model.next(candidate,slotId)}>{c.check}<Icon name="arrow"/></Button></div>}
 </section>;
}
function Saved({slot,service,previous=false}:{slot?:Slot;service:Service;previous?:boolean}){
 const {lang}=useLocale(),c=copy(lang);
 return <div className="mp-saved" data-testid="saved-selection"><span className="mp-index">{previous?c.old:c.saved}</span>
  {slot?<><div className="mp-saved-time"><Icon name="calendar" size={27}/><div><strong>{slot.timeUtc} <small>UTC</small></strong><p>{fullDate(slot.date,lang)}</p></div></div><div className="mp-saved-service"><ServiceIcon id={service.id}/><span>{service.name[lang]} · {service.duration_minutes} {c.minutes}</span></div></>:<p>{c.none}</p>}
 </div>;
}
function Actions({model}:{model:Model}){
 const {lang}=useLocale(),c=copy(lang),cs=model.case!;
 return <div className="mp-actions">{cs.payload.edges.filter(e=>!candidateEdge(e)).map(e=>
  cancelledEdge(e)?<Cancel key={e.id} edge={e} model={model}/>:
  expiryEdge(e)&&!selectable(e)?null:
  <div className="mp-action" key={e.id}><Button data-testid={'edge-'+e.id} className={e.to===90||e.to===91?'mp-primary':'mp-quiet'} disabled={model.locked||!selectable(e)} onClick={()=>void model.next(e)}>{e.label}{e.to===90&&<Icon name="arrow" size={18}/>}</Button>{!selectable(e)&&<small>{c.blocked}</small>}</div>)}</div>;
}
function BookingBody({model,day,setDay,slotId,setSlot}:{model:Model;day:number;setDay:(d:number)=>void;slotId:string;setSlot:(s:string)=>void}){
 const {lang}=useLocale(),c=copy(lang),cs=model.case!;
 const slot=cs.agenda.slots.find(s=>s.id===cs.state.context.slot_id);
 const ended=!cs.state.isTerminal&&expired(cs);
 return <div data-testid="current-node" data-node={cs.state.nodeId} className="mp-current">
 {cs.state.isTerminal?<section className={'mp-outcome mp-outcome-'+cs.state.nodeId} data-testid="terminal-result"><span className="mp-outcome-icon"><Icon name={cs.state.nodeId===90?'shield':cs.state.nodeId===91?'clock':'receipt'} size={36}/></span><span className="mp-index">{c.terminal}</span><h2>{cs.payload.title}</h2>{cs.payload.outputs.map((o,i)=><p key={i}>{o.content??o.label}</p>)}{slot&&<Saved slot={slot} service={cs.service}/>}<p className="mp-outcome-note">{c.notBooked}</p></section>:
 <>{ended?<section className="mp-section" data-testid="expired-window"><div className="mp-expired-banner"><Icon name="clock" size={28}/><div><h2>{c.windowEnded}</h2><p>{c.expiry}</p></div></div>{slot&&<Saved slot={slot} service={cs.service} previous={cs.state.nodeId===30}/>}</section>:
  cs.payload.edges.some(candidateEdge)?<Calendar model={model} day={day} setDay={setDay} slotId={slotId} setSlot={setSlot}/>:
  <section className="mp-section" data-testid="review"><div className="mp-section-heading"><span className="mp-index">03 / {c.step3}</span><h2>{cs.payload.title}</h2><p>{c.reviewIntro}</p></div><Saved slot={slot} service={cs.service}/></section>}
 <Actions model={model}/></>}
 </div>;
}
function Ticket({model,selected}:{model:Model;selected?:Service}){
 const {lang}=useLocale(),c=copy(lang),cs=model.case;
 const service=cs?.service??selected,slot=cs?.agenda.slots.find(s=>s.id===cs.state.context.slot_id);
 const status=cs?.state.isTerminal?cs.state.nodeId===90?c.confirmed:cs.state.nodeId===91?c.expired:c.cancelled:cs?expired(cs)?c.windowStatus:c.active:c.unstarted;
 return <aside className="mp-ticket" aria-label={c.summary}>
 <div className="mp-ticket-top"><span className="mp-ticket-no">M / {c.details}</span><Icon name="receipt" size={23}/></div>
 <h2>{c.summary}</h2><dl className="mp-ticket-facts">
 <div><dt>{c.service}</dt><dd data-testid="summary-service">{service?.name[lang]??c.selectFirst}</dd></div>
 <div><dt>{c.date}</dt><dd data-testid="summary-date">{slot?fullDate(slot.date,lang):'—'}</dd></div>
 <div><dt>{c.selectTime}</dt><dd className="mp-ticket-time" data-testid="summary-time">{slot?slot.timeUtc+' UTC':'—'}</dd></div>
 <div><dt>{c.duration}</dt><dd>{service?service.duration_minutes+' '+c.minutes:'—'}</dd></div></dl>
 <div className="mp-ticket-status"><span>{c.status}</span><strong data-testid="summary-status" role="status">{model.result?.recovery||model.intent||model.unverified?'—':status}</strong></div>
 {cs?.state.nodeId===30&&<p className="mp-small">{c.old}</p>}
 <div className="mp-ticket-dash"/>
 <h3>{c.policy}</h3><div className="mp-policy"><span><Icon name="calendar" size={17}/>{c.lead}</span><b>{model.catalog?model.catalog.policy.minimumLeadSeconds/3600:'—'} {c.hours}</b></div>
 <div className="mp-policy"><span><Icon name="clock" size={17}/>{c.windowLength}</span><b>{model.catalog?.policy.windowSeconds??'—'} {c.seconds}</b></div>
 <p className="mp-disclaimer">{c.noHold}</p>
 <div className="mp-ticket-dash"/>
 <h3>{c.history}</h3>{cs?.state.history.edges.length?<ol className="mp-history" role="list">{cs.state.history.edges.map(e=><li key={e} data-testid={'history-edge-'+e}><span className="mp-history-dot"/><span>{model.graph?edgeLabel(model.graph,e,lang)??'#'+e:'#'+e}</span><code>#{e}</code></li>)}</ol>:<p className="mp-small">{c.noHistory}</p>}
 {cs&&cs.state.history.edges.length>0&&!model.graph&&<p className="mp-small">{c.graphUnavailable}</p>}
 <BookingInspector observation={model.observationKey} disabled={model.busy||!model.result}/>
 </aside>;
}
function Booking(){
 const {lang}=useLocale(),c=copy(lang),model=useBooking(lang),cs=model.case;
 const [service,setService]=useState(''),[day,setDay]=useState(2),[slot,setSlot]=useState('');
 const mainRef=useRef<HTMLElement>(null),prevStage=useRef('');
 const stageKey=cs?cs.caseId+':'+cs.state.nodeId:'';
 const ended=!!cs&&!cs.state.isTerminal&&expired(cs),previousEnded=useRef(false);
 useEffect(()=>{if(ended&&!previousEnded.current&&document.activeElement===document.body)mainRef.current?.focus({preventScroll:true});previousEnded.current=ended;},[ended]);
 useEffect(()=>{
  if(cs){setService(cs.service.id);setSlot('');const s=cs.agenda.slots.find(s=>s.id===cs.state.context.slot_id);setDay(s?.dayOffset??2);}
  else{setSlot('');setDay(2);}
  if(prevStage.current!==stageKey){if(prevStage.current||stageKey)requestAnimationFrame(()=>mainRef.current?.focus());prevStage.current=stageKey;}
 },[stageKey]);
 useEffect(()=>{document.title='Milepost Motorworks · '+c.subbrand;},[c.subbrand]);
 const step=!cs?1:cs.state.isTerminal?4:cs.payload.edges.some(candidateEdge)?2:3;
 const picked=model.catalog?.services.find(s=>s.id===service);
 return <main className="mp-shell" data-app="booking-assistant">
  <a className="mp-skip" href="#booking-content">{c.skip}</a>
  <header className="mp-header"><div className="mp-header-inner"><a className="mp-brand" href="/booking/"><span className="mp-logo"><Icon name="wrench" size={26}/></span><span><strong>MILEPOST</strong>{' '}<small>{c.brand}</small></span></a>
  <div className="mp-header-right"><span className="mp-sim" aria-label={c.simulation}><span aria-hidden="true"/>{c.simulation}</span><a href="/" className="mp-back" aria-label={c.back}><Icon name="back" size={16}/>{c.back}</a><LanguageSwitch/></div></div></header>
  <div className="mp-content">
  <div className="mp-hero"><div><div className="mp-eyebrow"><span/> {c.subbrand}</div><h1>{c.headline}</h1><p>{c.intro}</p></div><div className="mp-hero-icon" aria-hidden="true"><Icon name="gauge" size={88}/></div></div>
  <Stage step={step}/>
  <div className="mp-toolbar"><div className="mp-service-summary">{cs&&<><span><ServiceIcon id={cs.service.id}/></span><strong>{cs.service.name[lang]}</strong><small>{cs.service.duration_minutes} {c.minutes}</small></>}</div><div className="mp-tools"><Button className="mp-quiet" data-testid="refresh" disabled={model.busy} onClick={model.refresh}><Icon name="refresh" size={16}/>{c.refresh}</Button><Reset model={model}/></div></div>
  <div className="mp-live" role="status">{model.busy?c.busy:!model.catalog?c.loading:''}</div>
  {model.unverified&&<div data-testid="unverified"><Notice error>{c.unverified}</Notice></div>}
  {(model.intent||model.result?.recovery)&&<div data-testid="booking-recovery" className="mp-recovery"><Notice error>{model.intent?.kind==='reset'?c.resetPending:recoveryText(c,model.result?.recovery??null)}</Notice><Button disabled={model.busy} onClick={model.readAgain}>{c.read}</Button></div>}
  {model.feedback&&<div data-testid="booking-feedback"><Notice error>{feedbackText(c,model.feedback.code)} {model.feedback.ekCode&&<code>{model.feedback.ekCode}</code>} {model.feedback.checked&&c.checked}</Notice></div>}
  <div className="mp-layout"><section className="mp-work" id="booking-content" ref={mainRef} tabIndex={-1} aria-label={c.details}>
  <Timer model={model}/>
  {cs?<BookingBody model={model} day={day} setDay={setDay} slotId={slot} setSlot={setSlot}/>:<ServicePicker model={model} selected={service} onSelect={setService}/>}
  <div className="mp-footnote"><Icon name="shield" size={19}/><span>{c.notice}</span></div></section>
  <Ticket model={model} selected={picked}/></div>
  <footer className="mp-footer"><span>{c.footer}</span><span>MILEPOST / 05</span></footer>
  </div>
 </main>;
}
export function App(){return <LocaleProvider><Booking/></LocaleProvider>;}
