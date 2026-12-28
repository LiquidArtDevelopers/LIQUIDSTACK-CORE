// Pequeños dibujos del taller. El grafito no hereda el blanco de las etiquetas oscuras.
const art={
  key:`<path fill="#f3bd4d" d="M22 19Q20 11 28 6C41-3 53 18 39 25Q34 28 29 25L22 32L25 36L20 41L16 37L10 44L4 39Z"/>
    <path d="M29 12C26 18 34 22 37 16C40 10 32 7 29 12Z" fill="#fffbed"/>
    <path d="M8 39L24 23M37 22L40 19" stroke="#945224" stroke-width="1.7"/><path d="M24 13Q26 8 31 7" stroke="#fff4b6"/>`,
  exit:`<path fill="#f9edc9" d="M6 40L8 6L34 5L35 40Z"/><path fill="#422e26" d="M12 39L13 11L30 10L32 39Z"/>
    <path fill="#9bccb1" d="M8 6L23 10V44L7 39Z"/><path d="M12 12L19 14V22L12 21ZM12 34V27L18 28V36Z" fill="#f8f2d9" stroke-width="1.6"/>
    <circle cx="19" cy="24" r="2.1" fill="#f6af37" stroke-width="1.5"/>
    <path fill="#f9b13f" d="M27 21L36 20L35 15L46 24L36 32L36 27L27 27Z"/>`,
  pen:`<path d="M4 44Q14 39 24 42T44 41" stroke-width="2.1"/>
    <g transform="rotate(42 24 24)"><path d="M18 6Q24 1 31 6L30 35L24 47L17 35Z" fill="#ffdb72"/>
    <path d="M18 10V5Q22 1 31 5L31 11Z" fill="#ee8469"/><path d="M18 11H31V15H18Z" fill="#a2c6c2" stroke-width="1.6"/>
    <path d="M18 35L21 33L24 35L27 33L30 35L24 47Z" fill="#ffeac1" stroke-width="1.5"/><path d="M22 42H26L24 46Z" fill="#3f3125"/>
    <path d="M26 17L26 32" stroke="#cd7524" stroke-width="3"/><path d="M21 17L21 31" stroke="#fff6c4" stroke-width="2"/></g>`,
  page:`<g transform="rotate(-6 24 24)"><path fill="#ebd6ac" d="M7 14L44 12L43 37Q43 42 39 42H6Z"/>
    <path fill="#fff9e6" d="M5 6L37 7L38 36Q37 41 41 42L7 41Q3 41 4 36Z"/>
    <path d="M9 12L32 13M10 16L32 17"/><path fill="#bddcc9" d="M10 21L21 21V30H9Z" stroke-width="1.8"/>
    <path d="M25 22H32M25 26H32M25 30H31M10 34L32 35" stroke-width="1.8"/><path d="M11 28L15 25L18 28" stroke="#518969" stroke-width="2"/></g>`,
  tick:`<path fill="#9cdb9e" d="M4 24L11 17L19 26Q33 10 40 6L45 13Q30 27 19 43Z"/>
    <path d="M10 22L18 31L31 18" stroke="#fffbd7" stroke-width="2.2"/><path d="M17 37L21 34M21 39L27 29" stroke="#326449" stroke-width="1.7"/>`,
  save:`<path fill="#f9e9c3" d="M5 12L36 10L42 38L11 43Q4 44 5 35Z"/>
    <path d="M5 36L7 10Q7 6 13 6L38 4L40 32L11 34Q7 34 5 37Z" fill="#95c7b3"/>
    <path d="M13 8L12 32M10 38L39 35" stroke-width="1.8"/>
    <path d="M19 11L33 10L34 22L19 23Z" fill="#fff9df" stroke-width="2"/>
    <path d="M22 17L25 20L31 13" stroke="#275845"/>
    <path fill="#f77554" d="M27 36L35 36L36 46L31 42L27 46Z" stroke-width="2"/>`,
  close:`<path fill="#f29671" d="M7 12L13 6L24 18L36 5L42 11L29 24Q37 33 42 36L35 42L24 30L12 43L5 36L18 24Z"/>
    <path d="M12 11L20 20M29 31L36 38M31 15L36 10" stroke="#ffe8cb" stroke-width="2"/><path d="M13 37L19 30M29 21L36 15" stroke="#a43924" stroke-width="1.5"/>`,
  plus:`<path fill="#ffce59" d="M18 5L29 4L29 18L43 17L44 28L29 29L30 44L19 43L18 29H4L5 19L19 18Z"/>
    <path d="M22 8L22 22L9 23" stroke="#fff6b8" stroke-width="2.5"/><path d="M22 39L26 36M22 35L26 32M33 25L39 24" stroke="#b86928" stroke-width="1.8"/>`,
  eye:`<path d="M3 25Q22-4 45 24Q25 51 3 25Z" fill="#fff9ec"/>
    <circle cx="24" cy="24" r="10.6" fill="#82bfac"/><circle cx="24" cy="24" r="5.4" fill="#312e28"/>
    <circle cx="27" cy="21" r="2.6" stroke="none" fill="#fff"/>
    <path d="M8 14L4 10M15 10L12 5M24 8V3M33 10L36 5M41 14L44 11" stroke-width="2.3"/>`,
  undo:`<path fill="#ffcf64" d="M5 7L12 13C33-6 55 18 39 36Q31 45 16 39L17 32Q28 35 33 28Q39 15 24 14L17 18L24 24L4 27Z"/>
    <path d="M8 21V14M19 10Q32 4 38 16" stroke="#fff8d0" stroke-width="2.5"/><path d="M23 37L26 35M30 36L34 32" stroke-width="1.6"/>`,
  send:`<g transform="rotate(-6 24 24)"><path d="M3 19L45 5L32 42L20 30L13 38L12 25Z" fill="#fff9e3"/>
    <path fill="#f8b946" d="M12 25L44 6L20 30L13 38Z"/><path d="M20 30L17 27L13 38" stroke-width="1.6"/>
    <path d="M22 30L32 37L38 20" fill="#a6cde2" stroke="none"/><path d="M3 38L7 34M7 44L10 41" stroke="#b73e24" stroke-width="2.1"/></g>`,
  help:`<path d="M6 33C-5 7 29-5 41 11C54 31 34 44 21 38L9 45L11 36Z" fill="#ffdf81"/>
    <path d="M17 17C17 8 34 8 31 17Q30 20 26 21Q23 22 23 25" stroke-width="4"/><circle cx="23" cy="31" r="1.7" fill="#302b24"/>
    <path d="M8 20Q9 12 16 9" stroke="#fff3ce" stroke-width="2.5"/>`,
  team:`<path d="M22 39Q22 25 32 24Q43 24 46 37Z" fill="#ffcb64"/>
    <circle cx="33" cy="15" r="9" fill="#f4ba82"/><path d="M26 13Q26 5 34 6Q43 6 42 16L35 11Z" fill="#815338" stroke-width="2"/>
    <path d="M2 42Q3 27 16 26Q28 27 30 42Z" fill="#92c8cb"/><circle cx="16" cy="17" r="10" fill="#ffddaa"/>
    <path d="M5 15Q4 1 19 6Q27 7 26 17L19 11L13 15L14 12Z" fill="#cc663a" stroke-width="2"/>
    <path d="M12 18V19M20 18V19M30 16V17M36 16V17M13 23Q16 25 19 22M31 20Q33 22 35 20" stroke-width="1.9"/>`,
  move:`<path fill="#ffcf58" stroke-width="2.6" d="M24 2L33 12L28 12L28 20L36 20L36 15L46 24L36 33L36 28L28 28L28 36L33 36L24 46L15 36L20 36L20 28L12 28L12 33L2 24L12 15L12 20L20 20L20 12L15 12Z"/>
    <path d="M7 24L21 23Q23 23 23 20L23 9M24 23H38" stroke="#fff5c3" stroke-width="2.2"/>
    <path d="M10 26L18 26M26 30L25 40M30 26L39 26" stroke="#c87027" stroke-width="1.8"/>`,
  printer:`<path d="M12 18V4L34 5L35 20" fill="#fffae7"/>
    <path d="M5 14L43 13L45 35L4 36Z" fill="#91bbcc"/><path d="M11 26L37 25L38 43L10 44Z" fill="#fff9df"/>
    <circle cx="37" cy="19" r="2" fill="#e6764b" stroke-width="1.6"/>
    <path d="M15 31L31 30M15 35L32 34M15 39H23M8 18V24" stroke-width="1.7"/>`,
  ink:`<path d="M5 24C5 0 43-2 43 23C43 49 6 50 5 24Z" fill="#fff9de"/>
    <path d="M24 5C2 4-4 42 24 43Z" fill="#33332f"/><path d="M10 23L20 10M9 30L20 16M11 34L20 22M14 37L20 29" stroke="#ddd3bb" stroke-width="1.5"/>`,
  down:`<path d="M16 4L31 5L30 22L43 21L24 43L5 22L17 23Z" fill="#f5ba43"/>
    <path d="M21 9L21 26L14 26" stroke="#fff9d6"/><path d="M23 36L28 30M25 39L34 28" stroke="#884521" stroke-width="1.6"/>`,
};

export function icon(name){
  if(name==='arrow'||name==='back')return sketchArrow(name);
  return `<svg class="icon sketch-${name}" viewBox="0 0 48 48" fill="none" stroke="#302a25" stroke-width="3"
    stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">${art[name]}</svg>`;
}

// Flecha de lápiz. Un único dibujo orientado en el sentido de la navegación.
function sketchArrow(direction) {
  return `<svg class="icon sketch-arrow" aria-hidden="true" focusable="false" viewBox="0 0 108 60"
      fill="none" stroke="currentColor" stroke-linejoin="round" stroke-linecap="round">
    <g${direction==='back'?' transform="translate(108 0) scale(-1 1)"':''}>
      <path d="M15 22Q39 16 66 19L65 5Q83 14 104 29Q88 41 65 55L66 41Q40 38 16 43Z"
        fill="#ffca50" stroke-width="4.3"/>
      <path d="M18 37Q37 33 70 36L69 47L99 29Q88 38 67 51L68 39Q39 36 18 41Z" fill="#dc772c" stroke="none"/>
      <path d="M21 25Q42 20 69 23L69 12L86 22" stroke="#fff1a7" stroke-width="3.6"/>
      <path d="M20 30L28 37M29 30L36 36M39 29L46 35M49 29L55 34M59 29L65 35M73 40L84 31M73 34L79 29M73 28L76 26"
        stroke="#bd5c21" stroke-width="2.1" opacity=".77"/>
      <path d="M19 19Q35 16 51 18M68 6L87 17M36 40Q48 38 61 41M79 47L101 30" stroke-width="1.35"/>
      <path d="M3 19L8 22M2 32L9 31M5 44L10 40" stroke="#bd4728" stroke-width="3"/>
    </g>
  </svg>`;
}
