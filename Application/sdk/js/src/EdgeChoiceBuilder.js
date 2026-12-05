'use strict';
const ContextBuilder=require('./ContextBuilder');
const W=require('./utils/wire');
class EdgeChoiceBuilder {
  constructor(args={}) {
    if(!W.record(args)||Object.getOwnPropertySymbols(args).length)W.invalid('edge_choice');
    const values={};
    for(const key of Object.getOwnPropertyNames(args)){
      const d=Object.getOwnPropertyDescriptor(args,key);
      if(!['edgeId','context','lang'].includes(key)||!d.enumerable||!W.own(d,'value'))W.invalid('edge_choice');
      values[key]=d.value;
    }
    const {edgeId=null,context={},lang=null}=values;
    this.edgeId=edgeId===null?null:W.id(edgeId,'edge_id');
    this.context=W.freeze(new ContextBuilder(context instanceof ContextBuilder?context.toObject():context).toObject());
    this.lang=W.optionalToken(lang,'lang');
    Object.freeze(this);
  }
  withEdgeId(edgeId){return new EdgeChoiceBuilder({edgeId:W.id(edgeId,'edge_id'),context:this.context,lang:this.lang});}
  withContext(context){return new EdgeChoiceBuilder({edgeId:this.edgeId,context,lang:this.lang});}
  withLang(lang){return new EdgeChoiceBuilder({edgeId:this.edgeId,context:this.context,lang});}
  toObject(){
    const payload={edge_id:W.id(this.edgeId,'edge_id')};
    if(Object.keys(this.context).length>0)payload.context=W.copy(this.context);
    if(this.lang!==null)payload.lang=this.lang;
    return payload;
  }
  toJSON(){return this.toObject();}
  toJson(){return JSON.stringify(this.toObject());}
}
module.exports=EdgeChoiceBuilder;
