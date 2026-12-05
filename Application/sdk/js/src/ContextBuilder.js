'use strict';
const W=require('./utils/wire');
class ContextBuilder {
  constructor(values={}) {
    const data=W.context(values);
    for(const [key,value] of Object.entries(data)){
      if(!W.unicode(key))W.invalid('context');
      if(ContextBuilder._isScalar(value))continue;
      if(!Array.isArray(value)||!value.every(ContextBuilder._isScalar))W.invalid('context');
    }
    this.values=W.freeze(data);
    Object.freeze(this);
  }
  static from(values={}) {return new ContextBuilder(values);}
  with(key,value) {
    if(typeof key!=='string')W.invalid('context');
    return new ContextBuilder({...this.values,[key]:value});
  }
  remove(key) {
    if(typeof key!=='string')W.invalid('context');
    const copy=this.toObject();delete copy[key];return new ContextBuilder(copy);
  }
  merge(values) {return new ContextBuilder({...this.values,...new ContextBuilder(values).toObject()});}
  toObject() {return W.copy(this.values);}
  toJSON() {return this.toObject();}
  static _isScalar(value) {
    return value===null||typeof value==='boolean'||(typeof value==='string'&&W.unicode(value))
      ||(typeof value==='number'&&Number.isFinite(value)&&(!Number.isInteger(value)||Number.isSafeInteger(value)));
  }
}
module.exports=ContextBuilder;
