import type {Category} from './api';
export function HardwareArt({kind,variant='',className=''}:{kind:Category|'bundle';variant?:string;className?:string}){
 const accent=variant.includes('a5')||variant.includes('d5')||variant.includes('16')||variant.includes('850')?'#ad8cf6':'#7b94c9';
 return <svg viewBox="0 0 240 150" className={'hardware-art '+className} aria-hidden="true" fill="none">
  <path d="M15 122 120 145 225 122M25 28 120 7 215 28" stroke="#b3a6dc" strokeOpacity=".12" strokeDasharray="4 5"/>
  {kind==='cpu'&&<g>
   <rect x="62" y="17" width="116" height="116" rx="9" fill="#263c42" stroke={accent} strokeWidth="1.5"/>
   {Array.from({length:13},(_,i)=><g key={i}><path d={`M${69+i*8} 12v8m0 111v8M57 ${24+i*8}h8m110 0h8`} stroke="#b1a17a" strokeWidth="2"/></g>)}
   <rect x="73" y="28" width="94" height="94" rx="5" fill="#818c9e" stroke="#d1d7e1" strokeWidth="2"/>
   <path d="M81 36h78v78H81Z" fill="#626f82" stroke="#a0acbf"/>
   <path d="M92 47h15l13 26 13-26h15l-21 47h-14Z" fill={accent} opacity=".9"/>
   <text x="120" y="108" textAnchor="middle" fontFamily="monospace" fontSize="11" fill="#e1e5ee">{variant.includes('a5')?'CORE A5':'CORE L4'}</text>
  </g>}
  {kind==='board'&&<g><rect x="52" y="12" width="136" height="126" rx="5" fill="#25323d" stroke={accent} strokeWidth="1.5"/>
   {Array.from({length:8},(_,i)=><path key={i} d={`M62 ${26+i*13}h${24+i*4}l12 8h32`} stroke="#668478" opacity=".5"/>)}
   <rect x="83" y="26" width="57" height="54" rx="3" fill="#9199a8" stroke="#d5d8e4"/><rect x="89" y="32" width="45" height="42" fill="#485568" stroke="#a7b0c3"/>
   {[150,158,166,174].map(x=><rect key={x} x={x} y="21" width="5" height="65" rx="1" fill={accent}/>)}
   {[94,108,122].map(y=><rect key={y} x="75" y={y} width="81" height="5" rx="1" fill="#8e96ab"/>)}
   <rect x="58" y="21" width="16" height="63" rx="3" fill="#6a7587"/><rect x="161" y="99" width="20" height="26" rx="2" fill="#535e77"/><circle cx="60" cy="130" r="2.5" fill="#c6c7d3"/><circle cx="181" cy="19" r="2.5" fill="#c6c7d3"/>
  </g>}
  {kind==='ram'&&<g>
   {[48,85].map((y,i)=><g key={y} transform={`translate(${i*10-5} 0)`}><rect x="29" y={y} width="182" height="32" rx="4" fill="#33384a" stroke={accent} strokeWidth="1.4"/><path d={`M37 ${y+8}H202L191 ${y+22}H48Z`} fill="#555973"/>{[43,68,93,118,143,168].map(x=><rect key={x} x={x} y={y+8} width="18" height="14" rx="2" fill="#20232d"/>)}<path d={`M34 ${y+32}h77v5H34m85-5h87v5h-87`} fill="#c2aa76"/><path d={`M34 ${y+3}h172`} stroke={accent} strokeWidth="2.5"/></g>)}
  </g>}
  {kind==='gpu'&&<g>
   <rect x="20" y="43" width="200" height="72" rx="9" fill="#353849" stroke={accent} strokeWidth="1.5"/><path d="M24 47 60 47 34 110H24ZM216 47h-40l31 63h9Z" fill="#6b607e"/>
   {(variant.includes('16')?[59,120,181]:[78,162]).map(x=><g key={x}><circle cx={x} cy="79" r="29" fill="#1c1f2b" stroke="#9296a9" strokeWidth="1.3"/>{Array.from({length:7},(_,i)=><path key={i} d={`M${x} 79q-20-23-5-25l12 18Z`} transform={`rotate(${i*360/7} ${x} 79)`} fill="#62687e"/>)}<circle cx={x} cy="79" r="6" fill={accent}/></g>)}
   <rect x="33" y="115" width="86" height="7" fill="#bca572"/><rect x="12" y="36" width="9" height="86" rx="2" fill="#838b9a"/><path d="M15 48v12m0 9v12m0 9v12" stroke="#252934" strokeWidth="4"/><path d="M28 39h182" stroke={accent} strokeWidth="3"/>
  </g>}
  {kind==='psu'&&<g>
   <rect x="53" y="26" width="135" height="102" rx="6" fill="#35394a" stroke={accent} strokeWidth="1.5"/>
   <circle cx="107" cy="77" r="40" fill="#1e222d" stroke="#747a8c"/>{[12,20,28,36].map(r=><circle key={r} cx="107" cy="77" r={r} stroke="#9299aa" strokeWidth="1.3"/>)}{[0,45,90,135].map(a=><path key={a} d="M70 77h74" transform={`rotate(${a} 107 77)`} stroke="#9299aa"/>)}
   <rect x="152" y="41" width="28" height="73" rx="2" fill="#222635"/><text x="166" y="76" textAnchor="middle" transform="rotate(-90 166 76)" fontFamily="monospace" fontSize="14" fill={accent}>{variant.includes('850')?'850 W':'650 W'}</text>
  </g>}
  {kind==='bundle'&&<g>
   <rect x="80" y="11" width="90" height="127" rx="5" fill="#282e40" stroke="#818aa7" strokeWidth="1.6"/><rect x="88" y="19" width="51" height="111" rx="3" fill="#151c2b" stroke="#565e77"/>
   {[42,76,110].map(y=><g key={y}><circle cx="153" cy={y} r="12" stroke="#ad8cf6" strokeWidth="3"/><circle cx="153" cy={y} r="3" fill="#8c75b3"/></g>)}<rect x="95" y="30" width="36" height="35" rx="3" fill="#4a546b"/><rect x="95" y="80" width="36" height="7" fill="#777da0"/><path d="M91 16h68" stroke="#ad8cf6" strokeWidth="2"/>
  </g>}
 </svg>;
}
