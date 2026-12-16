import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';
const source=readFileSync(new URL('../../public/js/admin-workspace.js',import.meta.url),'utf8');
function mount(desktop=true){
    const classes=new Set(), handlers={}, attrs={};
    const toggle={setAttribute:(k,v)=>attrs[k]=v,addEventListener:(k,fn)=>handlers[k]=fn};
    const sidebar={}; let hides=0;
    const media={matches:desktop,addEventListener:(_,fn)=>handlers.resize=fn};
    const root={querySelector:s=>s==='[data-admin-collapse]'?toggle:sidebar,classList:{contains:s=>classes.has(s),toggle:s=>classes.has(s)?classes.delete(s):classes.add(s)}};
    vm.runInNewContext(source,{document:{querySelector:()=>root},window:{matchMedia:()=>media,bootstrap:{Offcanvas:{getInstance:()=>({hide:()=>hides++})}}}});
    return {classes,handlers,attrs,media,toggle,hides:()=>hides};
}
test('desktop collapse and expand keep accessible state synchronized without reload',()=>{
    const f=mount();assert.equal(f.attrs['aria-expanded'],'true');f.handlers.click();assert.ok(f.classes.has('admin-sidebar-collapsed'));assert.equal(f.attrs['aria-expanded'],'false');assert.equal(f.toggle.title,'Expand sidebar');f.handlers.click();assert.equal(f.attrs['aria-expanded'],'true');
});
test('mobile ignores desktop collapse and resizing dismisses the mobile drawer',()=>{
    const f=mount(false);f.handlers.click();assert.equal(f.classes.size,0);assert.equal(f.hides(),0);f.media.matches=true;f.handlers.resize();assert.equal(f.hides(),1);f.handlers.click();f.media.matches=false;f.handlers.resize();assert.equal(f.attrs['aria-expanded'],'true');f.media.matches=true;f.handlers.resize();assert.equal(f.attrs['aria-expanded'],'false');
});
