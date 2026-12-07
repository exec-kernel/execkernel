// Canonical source inventory is flat; the sidebar groups it for readers.
export function documentationSidebar(groups) {
  const links = pages => pages.map(({slug})=>({slug}));
  const single = (label,collapsed) => {
    const group=groups.find(g=>g.label===label);
    if(!group)throw new Error('Missing navigation group: '+label);
    return {label,translations:group.translations,collapsed,items:links(group.pages)};
  };
  const nested = (label,prefix,es) => ({
    label, translations:{es}, collapsed:true,
    items:groups.filter(g=>g.label.startsWith(prefix)).map(g=>({
      label:g.label.slice(prefix.length),translations:g.translations,
      collapsed:true,items:links(g.pages),
    })),
  });
  const result=[
    single('Getting started',false),
    nested('Usage guides','Guides · ','Guías de uso'),
    single('Production',true),
    single('Extending ExecKernel',true),
    {
      ...nested('Reference','Reference · ','Referencia'),
      items:[
        ...links(groups.find(g=>g.label==='Reference entry').pages),
        ...nested('Reference','Reference · ','Referencia').items,
      ],
    },
  ];
  const slugs=items=>items.flatMap(i=>i.slug?[i.slug]:slugs(i.items));
  const expected=groups.flatMap(g=>g.pages.map(p=>p.slug));
  const actual=slugs(result);
  if(actual.length!==expected.length||actual.some((s,i)=>s!==expected[i]))
    throw new Error('Sidebar changed canonical page coverage or order');
  return result;
}
