import {mediaPath,t} from './ui.js';
const shapes={
video:'M4 5h10a2 2 0 012 2v10a2 2 0 01-2 2H4a2 2 0 01-2-2V7a2 2 0 012-2ZM16 10l6-4v12l-6-4Z',
play:'M22 12a10 10 0 11-20 0 10 10 0 1120 0ZM10 8l6 4-6 4Z',
pencil:'M15 5l4 4M4 20l5-1L21 7a2.8 2.8 0 00-4-4L5 15z',eye:'M2 12Q12 -4 22 12Q12 28 2 12ZM15 12a3 3 0 11-6 0 3 3 0 116 0Z',
undo:'M9 5L4 10l5 5M4 10h10a6 6 0 016 6v2',redo:'M15 5l5 5-5 5m5-5H10a6 6 0 00-6 6v2',reset:'M4 5v6h6M4 11a8 8 0 118 9 8 8 0 01-7-4',
help:'M22 12a10 10 0 11-20 0 10 10 0 1120 0ZM9 9a3 3 0 116 0c0 2.8-3 2-3 5m0 3v.1',
sliders:'M3 7h3m5 0h10M3 17h10m5 0h3M11 7a2.5 2.5 0 11-5 0 2.5 2.5 0 115 0ZM18 17a2.5 2.5 0 11-5 0 2.5 2.5 0 115 0Z',
plus:'M4 12h16M12 4v16', x:'M5 5l14 14M19 5L5 19',check:'M4 12l5 5 11-11',down:'M5 9l7 7 7-7',trash:'M3 6h18M6 6l1 15h10l1-15M10 10v7m4-7v7M9 6V3h6v3',
desktop:'M2 4h20v13H2ZM12 17v4M7 21h10',tablet:'M4 2h16v20H4zM11 19h2',phone:'M6 2h12v20H6ZM11 19h2',
drag:'M8 5h.1M8 12h.1M8 19h.1M16 5h.1M16 12h.1M16 19h.1',
split:'M8 8l-4 4 4 4m8-8 4 4-4 4M12 4v16',
text:'M4 7V4h16v3M12 4v16m-4 0h8',photo:'M3 3h18v18H3zM3 18l6-6 4 4 3-3 5 5M16 8a1 1 0 11-2 0 1 1 0 112 0Z',
start:'M3 5h18M3 10h10M3 15h18M3 20h13',center:'M3 5h18M7 10h10M3 15h18M6 20h12',end:'M3 5h18M11 10h10M3 15h18M8 20h13',
move:'M3 12h18M12 3v18M6 9l-3 3 3 3m12-6 3 3-3 3M9 6l3-3 3 3M9 18l3 3 3-3'
};
export const icon=(name)=>`<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="${name==='drag'?3.5:1.75}" stroke-linecap="round" stroke-linejoin="round"><path d="${shapes[name]}"/></svg>`;
// Resolve the host's mount point only in the browser. Document validation also runs in Node.
export function mediaRoot(){
 if(typeof document==='undefined')return '/admin/media';
 const raw=mediaPath;
 if(!raw || !/^(?:\/(?!\/)|https?:\/\/)/i.test(raw)
    || /[\\?#%\s]/.test(raw) || /(?:^|\/)\.{1,2}(?:\/|$)/.test(raw))return '';
 try{
  const url=new URL(raw,location.href);
  if(!['http:','https:'].includes(url.protocol)||url.origin!==location.origin||url.username||url.password)return '';
  if(!/^\/[a-z0-9][a-z0-9_-]*(?:\/[a-z0-9][a-z0-9_-]*)*\/?$/i.test(url.pathname))return '';
  return url.origin+url.pathname.replace(/\/$/,'');
 }catch{return ''}
}

// A document stores one library reference and this occurrence's accessible text only.
const uuid=/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/;
const fields=['kind','id','width','title','alt','caption'];
const encoder=new TextEncoder();
const singleLine=(text,limit)=>typeof text==='string' && !/[\p{Cc}\p{Zl}\p{Zp}]/u.test(text)
 && text.length<=limit && encoder.encode(text).length<=limit;
export function isPhoto(k){
 return !!k && typeof k==='object' && !Array.isArray(k)
  && Object.keys(k).length===fields.length && fields.every(field=>Object.hasOwn(k,field))
  && k.kind==='media' && typeof k.id==='string' && uuid.test(k.id)
  && Number.isInteger(k.width) && k.width>=1 && k.width<=2560
  && singleLine(k.title,500) && singleLine(k.alt,500) && singleLine(k.caption,2000)
  && k.alt.trim()!=='' && !/[<>]/.test(k.title+k.alt);
}
export function photoData(k){
 if(!isPhoto(k))throw Error(t('Imagen desconocida','Irudi ezezaguna'));
 return k;
}
export function photo(k){
 const ref=photoData(k),root=mediaRoot();
 return root ? root+'/file?asset='+ref.id+'&width='+ref.width : '';
}
export function photoDOM(k){
 const {id,title,alt,caption}=photoData(k);
 const figure=['figure',{'data-photo':id},['img',{src:photo(k)||null,alt,title:title||null,draggable:'false'}]];
 if(caption)figure.push(['figcaption',caption]);
 return figure;
}
