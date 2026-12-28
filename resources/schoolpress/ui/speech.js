// Coordenadas en píxeles para conservar el grosor del lápiz incluso cuando el texto ocupa varias líneas.
function outline(w,h,tail,v) {
  const x=w-2, y=h-2;
  const r=Math.min(w*.13,h*.29,34);
  const mid=Math.min(h*.5,tail*2.15);
  const t=Math.min(tail*.39,h*.14);
  return `M ${r} ${2+v}
    C ${w*.32} ${-.4-v} ${w*.65} ${5+v} ${x-r*1.35} ${2-v}
    Q ${x+v} ${1+v} ${x} ${r}
    C ${x-2+2*v} ${h*.52} ${x+3-v} ${h*.63} ${x-v} ${y-r}
    Q ${x-1} ${y+v} ${x-r*1.12} ${y}
    C ${w*.71} ${y+4-3*v} ${w*.21} ${y-4+v} ${r} ${y+v}
    Q ${1+v} ${y+1} 2 ${y-r}
    Q ${3-v} ${(y-r+mid+t)*.5} ${2+v} ${mid+t}
    Q ${-tail*.4} ${mid+t*.6+v} ${-tail+2-v} ${mid+t*.35}
    Q ${-tail*.28} ${mid-t*.19-v} ${2-v} ${mid-t}
    L ${2-v} ${r}
    Q ${3+v} ${1-v} ${r} ${2+v} Z`;
}

// Se observan únicamente los bocadillos visibles en el editor, la lectura o la impresión.
const pen=new ResizeObserver(entries=>{
  for(const {target,contentRect:{width:w,height:h}} of entries) {
    if(!w || !h)continue;
    const tail=parseFloat(getComputedStyle(target).getPropertyValue('--tip'));
    const shape=outline(w,h,tail,0);
    target.innerHTML=`<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${w} ${h}" preserveAspectRatio="none">
      <path d="${shape}" fill="var(--fill)"/>
      <g fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" filter="url(#azm-pencil)">
        <path d="${shape}" stroke-width="var(--pressure,2.4)" opacity=".87"/>
        <path d="${outline(w,h,tail,1.35)}" stroke-width="1.55" opacity=".66"/>
        <path d="${outline(w,h,tail,-1.7)}" stroke-width=".93" opacity=".62" stroke-dasharray="48 3 19 1 4 3 87 27 2 2 33 8"/>
      </g></svg>`;
  }
});
customElements.define('azm-speech',class extends HTMLElement {
  connectedCallback(){pen.observe(this);}
  disconnectedCallback(){pen.unobserve(this);}
});
