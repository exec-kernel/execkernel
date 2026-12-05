import {useEffect,useMemo,useRef,useState} from 'react';
import {ReactFlow,ReactFlowProvider,Background,MarkerType,BaseEdge,useReactFlow,getViewportForBounds,type Node,type Edge,type EdgeProps} from '@xyflow/react';
import '@xyflow/react/dist/style.css';
import {type InspectorModel,edgeLabel} from '../contracts/inspection';
import {useLocale} from '../ui/locale';
import {Button,Notice} from '../ui/primitives';

const palette={available:'#14835e',blocked:'#be3247',pending:'#a66d13',unknown:'#8492a8',visited:'#1d4ed8'};
function ZoomTools({padding=.2,measure=false}:{padding?:number;measure?:boolean}){
  const flow=useReactFlow();const {lang}=useLocale();
  const tools=useRef<HTMLDivElement>(null);
  function fit(){
    if(measure){
      // The DOM may have resized before React Flow's ResizeObserver updates its store.
      // Fit the actual visible pane, including in a just-resized narrow split.
      const pane=tools.current?.closest('.react-flow');
      if(pane&&pane.clientWidth>0&&pane.clientHeight>0){
        const bounds=flow.getNodesBounds(flow.getNodes());
        const viewport=getViewportForBounds(bounds,pane.clientWidth,pane.clientHeight,.2,1.1,padding);
        void flow.setViewport(viewport,{duration:0});return;
      }
    }
    void flow.fitView({padding,maxZoom:1.1,duration:0});
  }
  return <div ref={tools} className="ek-graph-tools" role="group" aria-label={lang==='es'?'Controles del grafo':'Graph controls'}>
    <Button aria-label={lang==='es'?'Acercar':'Zoom in'} onClick={()=>void flow.zoomIn({duration:0})}>+</Button>
    <Button aria-label={lang==='es'?'Alejar':'Zoom out'} onClick={()=>void flow.zoomOut({duration:0})}>−</Button>
    <Button onClick={fit}>{lang==='es'?'Ajustar':'Fit'}</Button>
  </div>;
}
type Position={x:number;y:number};
/** Optional presentation-only coordinates for a known small graph. No eligibility logic. */
type Route={from:number;to:number;points:Position[];label:Position};
export type GraphPresentation={compactLabels?:boolean;didactic?:{rootNodeId:number;localized?:{lang:string;nodeTitles:Readonly<Record<number,string>>;nodeWidth:number;nodeHeight:number;edgeIdsOnly?:boolean}};layout?:{nodes:Record<number,Position>;edges:Record<number,Route>}};
type RoutedEdge=Edge<{route:Route},'routed'>;
function Routed({id,data,markerEnd,style,label,labelStyle,labelBgStyle}:EdgeProps<RoutedEdge>){
  if(!data?.route)return null;
  const r=data.route;
  const path=r.points.map((p,i)=>(i?'L':'M')+p.x+' '+p.y).join(' ');
  return <BaseEdge id={id} path={path} markerEnd={markerEnd} style={style} label={label}
    labelX={r.label.x} labelY={r.label.y} labelStyle={labelStyle} labelBgStyle={labelBgStyle} labelBgPadding={[5,3]} labelBgBorderRadius={4}/>;
}
const edgeTypes={routed:Routed};
function matchingLayout(model:InspectorModel,p?:GraphPresentation){
  const l=p?.layout,g=model.graph;
  return l&&Object.keys(l.nodes).length===g.nodes.length&&Object.keys(l.edges).length===g.edges.length&&
    g.nodes.every(n=>!!l.nodes[n.id])&&g.edges.every(e=>l.edges[e.id]?.from===e.fromNode&&l.edges[e.id]?.to===e.toNode)?l:undefined;
}
function Diagram({model,presentation}:{model:InspectorModel;presentation?:GraphPresentation}){
  const {t,lang}=useLocale();
  const [autoPositions,setPositions]=useState<Record<string,Position>|null>(null);
  const [layoutError,setLayoutError]=useState(false);
  const graph=model.graph,session=model.session,layout=matchingLayout(model,presentation),didactic=presentation?.didactic,localized=didactic?.localized;
  const positions=layout?.nodes??autoPositions;
  useEffect(()=>{
    let active=true;
    // Fixed presentation coordinates are stable across state-only observations.
    // Never unmount/remount the canvas when only the current node or payload changes.
    if(layout)return;
    setPositions(null);setLayoutError(false);
    if(graph.nodes.length>200||graph.edges.length>500){setLayoutError(true);return;}
    (async()=>{
      try{
        const {default:ELK}=await import('elkjs/lib/elk.bundled.js');
        const elk=new ELK();
        const result=await elk.layout({id:'root',layoutOptions:{
          'elk.algorithm':'layered','elk.direction':'DOWN','elk.spacing.nodeNode':'38',
          'elk.layered.spacing.nodeNodeBetweenLayers':'62'
        },children:graph.nodes.map(n=>({id:'n:'+n.id,width:150,height:56})),
        edges:graph.edges.map(e=>({id:'e:'+e.id,sources:['n:'+e.fromNode],targets:['n:'+e.toNode]}))});
        if(active){
          const layout:Record<string,Position>={};
          for(const n of result.children??[])if(typeof n.x==='number'&&typeof n.y==='number')layout[n.id.slice(2)]={x:n.x,y:n.y};
          if(Object.keys(layout).length!==graph.nodes.length)throw new Error('Incomplete layout');
          setPositions(layout);
        }
      }catch{if(active)setLayoutError(true);}
    })();
    return ()=>{active=false;};
  },[graph,layout]);
  const nodes=useMemo<Node[]>(()=>graph.nodes.map(n=>{
    const current=session?.nodeId===n.id;
    const visited=session?.history?.nodes?.includes(n.id)??false;
    const role=n.id===didactic?.rootNodeId?'root':n.isTerminal?'terminal':'node';
    const roleLabel=role==='root'?(lang==='es'?'Raíz':'Root'):role==='terminal'?t('terminal'):t('node');
    const state=current?'current':visited?'visited':session?.history?.nodes?'notVisited':'unknown';
    return {id:String(n.id),position:positions?.[n.id]??{x:0,y:0},
      data:{label:<div className="ek-graph-node-label"><strong>{didactic?roleLabel+' · #'+n.id:t('node')+' '+n.id}</strong>{localized?<span className="ek-localized-node-title">{localized.nodeTitles[n.id]}</span>:null}<span>{didactic?t(state):current?t('current'):n.isTerminal?t('terminal'):visited?t('visited'):session?.history?.nodes?t('notVisited'):t('unknown')}</span></div>},
      className:didactic?['ek-didactic-'+role,current?'ek-graph-current':visited?'ek-graph-visited':'ek-graph-plain'].join(' '):current?'ek-graph-current':visited?'ek-graph-visited':n.isTerminal?'ek-graph-terminal':'ek-graph-plain',
      style:{width:localized?.nodeWidth??150,minHeight:localized?.nodeHeight??56,...(didactic?{height:localized?.nodeHeight??56}:{})},draggable:false,connectable:false,selectable:false};
  }),[graph,session,positions,t,lang,didactic,localized]);
  const edges=useMemo<Edge[]>(()=>graph.edges.map(e=>{
    const status=session?.edges?.find(x=>x.id===e.id);
    const visited=session?.history?.edges?.includes(e.id)??false;
    const color=presentation?.compactLabels&&status?.availability?palette[status.availability]:visited?palette.visited:palette[status?.availability??'unknown'];
    const route=layout?.edges[e.id];
    const displayStatus=status?.availability??(visited?'visited':'unknown');
    const dash=didactic?(displayStatus==='blocked'?'6 4':displayStatus==='pending'?'2 4':displayStatus==='unknown'?'5 4':undefined):status?.availability==='blocked'?'6 4':undefined;
    return {id:String(e.id),source:String(e.fromNode),target:String(e.toNode),label:localized&&!localized.edgeIdsOnly?'#'+e.id+' · '+(edgeLabel(graph,e.id,localized.lang)??''):presentation?.compactLabels?'#'+e.id:edgeLabel(graph,e.id,lang)??`e${e.id}`,
      ...(route?{type:'routed',data:{route}}:{}),
      ...(didactic?{className:'ek-didactic-edge-'+displayStatus+(visited?' ek-didactic-edge-traversed':''),ariaLabel:t('edge')+' #'+e.id+(localized?' · '+(edgeLabel(graph,e.id,localized.lang)??''):'')+': '+t(displayStatus)}:{}),
      markerEnd:{type:MarkerType.ArrowClosed,color},style:{stroke:color,strokeWidth:visited?3:2,strokeDasharray:dash},labelStyle:{fontSize:localized?12:presentation?.compactLabels?13:11,fontWeight:presentation?.compactLabels?700:400,fill:'#334155'},labelBgStyle:{fill:'#fff'},selectable:false};
  }),[graph,session,lang,layout,presentation,didactic,localized,t]);
  if(layoutError&&!layout)return <Notice>{lang==='es'?'Vista gráfica no disponible. Consulta la estructura completa en la tabla.':'Graph layout unavailable. The complete structure is listed below.'}</Notice>;
  if(!positions)return <div className="ek-graph-loading" role="status">{t('loading')}</div>;
  return <div className="ek-graph-canvas" role="group" aria-label={t('graphStructure')} data-testid="graph-canvas" data-didactic={didactic?true:undefined} data-localized={localized?true:undefined}>
    <ReactFlow nodes={nodes} edges={edges} edgeTypes={edgeTypes} nodesDraggable={false} nodesConnectable={false} elementsSelectable={false} nodesFocusable={false} edgesFocusable={false} fitView fitViewOptions={{padding:didactic ? .28:.2,maxZoom:1.1}} minZoom={.2} maxZoom={2} proOptions={{hideAttribution:false}}>
      <Background color="#d5deec" gap={17} size={1}/><ZoomTools padding={didactic?.rootNodeId!==undefined ? .28:.2} measure={!!didactic}/>
    </ReactFlow>
  </div>;
}
/** Graph-only slot for the didactic shell; the legacy inspector keeps its existing layout. */
export function GraphCanvas({model,presentation}:{model:InspectorModel;presentation?:GraphPresentation}){
  return <ReactFlowProvider><Diagram model={model} presentation={presentation}/></ReactFlowProvider>;
}
/** Shared legend for the didactic view; each demo names only relevant edge states. */
export function DidacticGraphLegend({edgeStates=['available','visited','unknown']}:{edgeStates?:readonly ('available'|'visited'|'blocked'|'pending'|'unknown')[]}){
  const {t,lang}=useLocale();
  const root=lang==='es'?'Raíz':'Root';
  return <div className="ek-didactic-legend" aria-label={lang==='es'?'Leyenda del grafo':'Graph legend'}>
    <div className="ek-didactic-legend-group"><strong>{lang==='es'?'Nodos':'Nodes'}</strong>
      <span><i className="ek-legend-root"/>{root}</span><span><i className="ek-legend-node"/>{t('node')}</span><span><i className="ek-legend-terminal"/>{t('terminal')}</span>
      <span><i className="ek-legend-current"/>{t('current')}</span><span><i className="ek-legend-visited-node"/>{t('visited')}</span>
    </div>
    <div className="ek-didactic-legend-group"><strong>{lang==='es'?'Aristas':'Edges'}</strong>
      {edgeStates.map(state=><span key={state}><i className={'ek-legend-edge-'+state}/>{state==='visited'?(lang==='es'?'Recorrida':'Traversed'):t(state)}</span>)}
    </div>
  </div>;
}
export function GraphView({model,presentation}:{model:InspectorModel;presentation?:GraphPresentation}){
  const {t,lang}=useLocale();const s=model.session;
  return <div>
    <ReactFlowProvider><Diagram model={model} presentation={presentation}/></ReactFlowProvider>
    <div className="ek-graph-key"><span><i className="ek-key-current"/>{t('current')}</span><span><i className="ek-key-available"/>{t('available')}</span><span><i className="ek-key-blocked"/>{t('blocked')}</span><span><i className="ek-key-pending"/>{t('pending')}</span><span><i className="ek-key-unknown"/>{t('unknown')}</span></div>
    <h3>{t('graphStructure')}</h3>
    <div className="ek-table-scroll"><table className="ek-inspector-table"><thead><tr><th>{t('edge')}</th><th>{t('from')}</th><th>{t('to')}</th><th>{t('status')}</th></tr></thead><tbody>
      {model.graph.edges.map(e=>{
        const a=s?.edges?.find(x=>x.id===e.id);const visited=s?.history?.edges?.includes(e.id);
        const status=presentation?.compactLabels&&a?.availability?a.availability:visited?'visited':a?.availability??'unknown';
        return <tr key={e.id}><td><strong>#{e.id}</strong><small>{edgeLabel(model.graph,e.id,lang)}</small></td><td>{e.fromNode}</td><td>{e.toNode}</td><td><span className={'ek-edge-'+status}>{t(status)}</span>{presentation?.compactLabels&&visited&&status!=='visited'&&<small>{t('visited')}</small>}{a?.disabledReason&&<small>{a.disabledReason}</small>}</td></tr>;
      })}
    </tbody></table></div>
  </div>;
}
