import { renderMarketplaceAnswer } from './ask-ai-format.js';

(() => {
 const root = document.querySelector('[data-ask-ai]'); if (!root) return;
 const find = s => root.querySelector(s), messages = find('[data-messages]'), input = find('[data-question]');
 let busy=false, generation=0, controller=null, conversationId=null, resetting=false;
 const text = (parent, tag, value, cls='') => { const el=document.createElement(tag); el.className=cls; el.textContent=value; parent.append(el); return el; };
 const link = (parent, label, url) => { try { const parsed=new URL(url); if(parsed.protocol!=='https:' || parsed.username || parsed.password) return; const a=text(parent,'a',label,'d-block'); a.href=parsed.href; a.target='_blank'; a.rel='noopener noreferrer'; } catch {} };
 const setBusy=value=>{busy=value;find('[data-send]').disabled=value;find('[data-loading]').hidden=!value;};
 const clear=()=>{generation++;controller?.abort();controller=null;messages.replaceChildren();input.value='';find('[data-error]').hidden=true;setBusy(false);};
 find('[data-clear]').addEventListener('click',async()=>{
  if(resetting)return;
  const oldId=conversationId;clear();conversationId=null;
  if(!oldId)return;
  resetting=true;setBusy(true);
  try{const response=await fetch(root.dataset.resetUrl,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},body:JSON.stringify({conversation_id:oldId})});if(!response.ok)throw new Error('Unable to reset conversation. Refresh this page.');}
  catch(error){find('[data-error]').textContent=error.message;find('[data-error]').hidden=false;}
  finally{resetting=false;setBusy(false);}
 });
 window.addEventListener('pagehide',clear);
 root.querySelectorAll('[data-suggestion]').forEach(button=>button.addEventListener('click',()=>{input.value=button.textContent;input.focus();}));
 input.addEventListener('keydown',e=>{if(e.key==='Enter'&&!e.shiftKey&&!e.isComposing){e.preventDefault();find('[data-form]').requestSubmit();}});
 find('[data-form]').addEventListener('submit',async e=>{
  e.preventDefault(); const question=input.value.trim(); if(busy||resetting||!question) return;
  const current=++generation;controller=new AbortController();setBusy(true);find('[data-error]').hidden=true;
  text(messages,'p',question,'bg-primary text-white rounded p-2 ms-3');input.value='';
  try {
   const response=await fetch(root.dataset.url,{method:'POST',credentials:'same-origin',signal:controller.signal,headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},body:JSON.stringify(conversationId?{question,conversation_id:conversationId}:{question})});
   if(current!==generation)return;
   if(!response.ok)throw new Error(response.status===429?'Too many questions. Please wait.':response.status===419?'Your session expired. Refresh this page.':'Unable to process this question. Please check the property and try again.');
   const result=await response.json();if(current!==generation)return;
   if(result.conversation_id)conversationId=result.conversation_id;
   const bubble=text(messages,'div','','bg-light border rounded p-3 me-3 mb-3');
   if(result.marketplace_answer){const answer=text(bubble,'div','','ask-ai-answer');renderMarketplaceAnswer(answer,result.marketplace_answer);if(result.marketplace_sources?.length){const refs=text(bubble,'details','','ask-ai-sources small');text(refs,'summary','Supporting sources');const list=text(refs,'ul','','mb-0 mt-2');result.marketplace_sources.forEach(source=>text(list,'li',source.label));}}
   if(result.message)text(bubble,'p',result.message);
   (result.google_grounding||[]).forEach(group=>{
    const section=text(bubble,'section','','border-top mt-3 pt-3');text(section,'h3','Google Maps — '+group.category,'h6');
    const summary=text(section,'p',group.summary,'text-break'); summary.style.whiteSpace='pre-wrap';
    const sources=text(section,'div','','small');
    group.sources.forEach(source=>{const preview=text(sources,'div','','border rounded p-2 my-1');link(preview,'['+source.index+'] Google Maps source',source.place_url);link(preview,source.attribution.title,source.attribution.url);});
    text(section,'p','Location bias is not a hard distance restriction. Results are not exhaustive.','small text-secondary');
   });
   (result.errors||[]).forEach(error=>text(bubble,'p',error,'text-warning'));
   messages.scrollTop=messages.scrollHeight;
  } catch(error){if(current===generation&&error.name!=='AbortError'){find('[data-error]').textContent=error.message;find('[data-error]').hidden=false;}}
  finally{if(current===generation){controller=null;setBusy(false);}}
 });
})();
