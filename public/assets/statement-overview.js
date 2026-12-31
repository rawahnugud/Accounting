(() => {
  const root = document.querySelector('#so');
  if (!root) return;
  const one = s => root.querySelector(s);
  const rows = [...one('.so-list').children];
  const search = one('.so-find input'), zero = one('.so-zero input');
  const currency = one('#so-currency'), status = one('#so-status');
  const pages = one('.so-pages'), [prev,next] = pages.querySelectorAll('button');
  const tabs = [...one('.so-tabs').children], sorts = [...one('.so-head').children];
  const size = 8, collator = new Intl.Collator(document.documentElement.lang, {numeric:true,sensitivity:'base'});
  let kind='all', page=0, sort='last', sign=-1;
  const norm = t => t.toLocaleLowerCase().trim();
  const index = new Map(rows.map(row => [row,norm([row.dataset.account,row.dataset.name,
    row.querySelector('.so-name i').textContent,row.dataset.currency].join(' '))]));
  function compare(a,b) {
    const field=sort==='balance' && currency.value ? 'native' : sort;
    const x=a.dataset[field], y=b.dataset[field];
    if (!x || !y) return Number(!x)-Number(!y);
    return sign*(sort==='balance' ? (BigInt(x)>BigInt(y)?1:BigInt(x)<BigInt(y)?-1:0) : collator.compare(x,y));
  }
  function display(reset=true) {
    if (reset) page=0;
    const term=norm(search.value);
    const filtered=rows.filter(row=>{
      const d=row.dataset;
      return (kind==='all'||d.kind===kind||(kind==='cash'&&['bank','safe'].includes(d.kind))) &&
        (!zero.checked || d.zero==='0') && (!currency.value || currency.value===d.currency) &&
        (!status.value || status.value===d.status) && index.get(row).includes(term);
    }).sort(compare);
    const start=page*size, end=Math.min(filtered.length,start+size);
    rows.forEach(row=>row.hidden=true);
    for (const row of filtered.slice(start,end)) { row.hidden=false; one('.so-list').append(row); }
    tabs.forEach(tab=>tab.setAttribute('aria-pressed',String(tab.dataset.kind===kind || (kind==='cash' && ['bank','safe'].includes(tab.dataset.kind)))));
    sorts.forEach(button=>button.querySelector('span').textContent=button.dataset.sort===sort?(sign===1?'↑':'↓'):'↕');
    pages.hidden=!filtered.length;
    one('.so-empty').hidden=!!filtered.length;
    pages.firstElementChild.textContent=(start+1)+'–'+end+' / '+filtered.length;
    prev.disabled=!page;
    next.disabled=end>=filtered.length;
    return filtered;
  }
  function choose(value) {
    kind=value; search.value=currency.value=status.value=''; zero.checked=true;
    display();
  }
  tabs.forEach(tab=>tab.onclick=()=>choose(tab.dataset.kind));
  root.querySelectorAll('[data-bucket]').forEach(card=>card.onclick=e=>{
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    e.preventDefault(); choose(card.dataset.bucket);
    one('.so-tabs [aria-pressed=true]').focus();
  });
  sorts.forEach(button=>button.onclick=()=>{
    const field=button.dataset.sort;
    sign=field===sort?-sign:(field==='last'||field==='balance'?-1:1);
    sort=field; display();
  });
  search.oninput=()=>display();
  search.onkeydown=e=>{
    if (e.key==='Enter') { const results=display(); if (results.length===1) results[0].click(); }
  };
  currency.onchange=()=>display();
  status.onchange=()=>{ if(status.value==='Zero balance') zero.checked=false; display(); };
  zero.onchange=()=>{ if(zero.checked && status.value==='Zero balance') status.value=''; display(); };
  prev.onclick=()=>{page--;display(false);};
  next.onclick=()=>{page++;display(false);};
  one('.so-empty button').onclick=()=>{ choose('all'); zero.checked=false; display(); };
  root.querySelectorAll('.so-tabs,.so-tools > [hidden]').forEach(node=>node.hidden=false);
  const period=one('.so-period');
  document.addEventListener('click',e=>{ if(!period.contains(e.target)) period.open=false; });
  document.addEventListener('keydown',e=>{ if(e.key==='Escape') period.open=false; });
  window.addEventListener('pageshow',e=>{ if(e.persisted) display(false); });
  display();
})();
