(() => {
  const board=document.querySelector('.bank-board');
  if (!board) return;
  const add=document.querySelector('[data-add-bank]');
  const form=document.querySelector('#workspace .quick-add');
  if(add && form){
    form.id='bank-create';
    form.classList.add('bank-create');
    add.hidden=false;
    add.setAttribute('aria-controls',form.id);
    const sync=()=>add.setAttribute('aria-expanded',String(form.open));
    form.addEventListener('toggle',sync);
    sync();
    add.onclick=()=>{
      form.open=!form.open;
      if(form.open)form.querySelector('input[name=name]')?.focus();
    };
  }
  const filters=board.querySelector('.bank-filters');
  if(!filters)return;
  const search=filters.querySelector('input'), currency=filters.querySelector('select');
  const items=[...board.querySelectorAll('.bank-item')];
  const filter=()=>{
    const term=search.value.trim().toLowerCase();
    let shown=0;
    for(const card of items){
      card.hidden=(currency.value && card.dataset.unit!==currency.value) ||
        !card.querySelector('.bank-name').textContent.toLowerCase().includes(term);
      if(!card.hidden)shown++;
    }
    board.querySelector('.bank-empty').hidden=shown!==0;
  };
  filters.hidden=false;
  search.addEventListener('input',filter);
  currency.addEventListener('change',filter);
  window.addEventListener('pageshow',filter);
  filter();
})();
