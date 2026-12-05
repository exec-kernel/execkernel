import type {GraphPresentation} from '../shared/inspector/GraphView';
// Presentation only, matched by shared renderer against the actual SDK topology.
const pt=(x:number,y:number)=>({x,y});
export const basicsPresentation:GraphPresentation={
 compactLabels:true,didactic:{rootNodeId:10},
 layout:{
  nodes:{10:pt(232,0),20:pt(232,120),90:pt(232,240),91:pt(0,120)},
  edges:{
   101:{from:10,to:20,points:[pt(307,56),pt(307,120)],label:pt(307,88)},
   102:{from:10,to:91,points:[pt(232,28),pt(75,28),pt(75,120)],label:pt(75,73)},
   201:{from:20,to:90,points:[pt(307,176),pt(307,240)],label:pt(307,208)},
   202:{from:20,to:91,points:[pt(232,148),pt(150,148)],label:pt(191,148)}
  }
 }
};
