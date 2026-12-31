// Iconos lineales del estudio y portadas incluidas para todos los proyectos.
const shapes = {
 mic:'M9 5a3 3 0 0 1 6 0v7a3 3 0 0 1-6 0ZM5 11v1a7 7 0 0 0 14 0v-1M12 19v3m-4 0h8',
 back:'M20 12H4l7-7m-7 7 7 7', right:'M4 12h16l-7-7m7 7-7 7',
 up:'M12 20V4l-7 7m7-7 7 7', down:'M12 4v16l7-7m-7 7-7-7', close:'M5 5l14 14m0-14L5 19',
 check:'M4 12l5 5L20 6', plus:'M4 12h16M12 4v16', drag:'M8 5h.2M8 12h.2M8 19h.2M15 5h.2M15 12h.2M15 19h.2',
 bin:'M3 6h18M9 6V3h6v3m3 0-1 15H7L6 6m4 4v7m4-7v7',
 save:'M4 3h12l5 5v13H3V3ZM8 3v6h7V3M7 21v-8h10v8',
 upload:'M4 15v5h16v-5M12 15V3m-5 5 5-5 5 5',
 folder:'M3 5h6l2 3h10v12H3ZM3 11h18', camera:'M2 7h5l2-3h6l2 3h5v13H2ZM16 13a4 4 0 1 1-8 0 4 4 0 1 1 8 0',
 sent:'M21 3 3 10l7 3 3 8ZM10 13 21 3', play:'M7 4v16l13-8Z', stop:'M5 5h14v14H5Z',
 pause:'M7 5v14m10-14v14', sound:'M3 9h4l5-4v14l-5-4H3ZM16 8q4 4 0 8m3-11q7 7 0 14',
 tune:'M4 7h8m4 0h4M4 17h4m4 0h8M16 7a2 2 0 1 1-4 0 2 2 0 1 1 4 0M12 17a2 2 0 1 1-4 0 2 2 0 1 1 4 0',
 headphones:'M3 16v-4a9 9 0 0 1 18 0v4M3 13h4v7H4l-1-2ZM21 13h-4v7h3l1-2Z',
 rec:'M12 4a8 8 0 1 1 0 16 8 8 0 1 1 0-16',edit:'M15 5l4 4M3 21l5-1L21 7l-4-4L4 16Z',
};
export const icon = key => '<svg class="icon '+key+'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path d="'+shapes[key]+'"/></svg>';
export const h = value => String(value??'').replace(/[&<>"']/g,s=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[s]));
export const animal = {
    fox:['Azeria','Zorro'],owl:['Hontza','Búho'],badger:['Azkonarra','Tejón'],eagle:['Arranoa','Águila'],
    sheep:['Ardia','Oveja'],cow:['Behia','Vaca'],hen:['Oiloa','Gallina'],cat:['Katua','Gato'],
    bear:['Hartza','Oso'],hare:['Erbia','Liebre']
};
export const jacket = {
    wave:['Uhinak','Ondas','#203768','#9ff8ee','M-10 33Q17 5 34 32T70 34T110 26M-10 47Q17 19 34 46T70 48T110 40M-10 61Q17 33 34 60T70 62T110 54M-10 75Q17 47 34 74T70 76T110 68'],
    mic:['Ahotsa','Voz','#efcc76','#332d48','M39 28a11 11 0 1 1 22 0v20a11 11 0 1 1-22 0ZM26 42v6a24 24 0 0 0 48 0v-6M50 72v12m-13 0h26M40 33h9m-9 10h9'],
    sun:['Eguzkia','Sol','#923824','#ffdbae','M15 63a35 35 0 0 1 70 0M25 63a25 25 0 0 1 50 0M35 63a15 15 0 1 1 30 0M0 64h100M15 74h70M35 84h30'],
    forest:['Basoa','Bosque','#0d5046','#d2f3ac','M0 80L20 34l20 46M16 80l32-67 31 67M64 80l18-43 18 43M0 80h100M48 51v29'],
    night:['Gaua','Noche','#482f67','#ebc4fa','M58 14a36 36 0 1 0 26 52A36 36 0 0 1 58 14ZM74 18v18M65 27h18M36 55v10m-5-5h10'],
    city:['Hiria','Ciudad','#beddf4','#234379','M2 90V48h22v42M24 90V17h24v73m0 0V37h27v53m0 0V56h23v34M36 27v45M61 49v24'],
};
export function art(id) {
    const [,,bg,ink,path] = jacket[id] || jacket.mic;
    return '<svg class="jacket" aria-hidden="true" viewBox="0 0 100 100"><path fill="'+bg+'" d="M0 0h100v100H0Z"/><path d="'+path+'" stroke="'+ink+'" fill="none" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/></svg>';
}
