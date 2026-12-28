import {L} from './text.js';

// Un tipo de imprenta, el cuaderno o el micro, la cámara y la lupa de corrección.
const headline=`<g transform="rotate(-8 38 32)">
  <path d="M17 7 59 6 67 13 66 57 23 58 16 51Z" fill="#cd8143"/>
  <path d="M58 6 67 13 66 57 58 50Z" fill="#ad5735"/>
  <path d="M15 7Q41 6 59 6L58 51 15 52Z" fill="#ffda86"/>
  <path d="M18 45 18 10 54 9M24 55l5-1m6 1 11-1m17-38-1 20m1 11v4" stroke="#fff1bc" stroke-width="2"/>
  <path d="M20 46 20 42 24 41 35 13 41 12 51 41 55 42 55 46 39 46 39 42 43 41 41 35 31 35 29 41 33 42 33 46Z
    M33 31 40 31 37 21Z" fill="#d94828" fill-rule="evenodd" stroke-width="2"/>
  <path d="M40 17 45 31M44 44h7" stroke="#ff965e" stroke-width="1.7"/>
  </g>
  <path d="M9 10 5 5m5 13-7-2m66 17 5-4m-5 10 6 1" stroke="#c64b2a"/>`;

const notebook=`<g transform="rotate(6 35 32)">
  <path d="M12 9 54 8 53 57 13 59Z" fill="#5a9c7d"/>
  <path d="M15 6Q37 5 50 6L49 52 16 54Z" fill="#fffdf3"/>
  <path d="M18 16 13 16c-7 0-7 8-1 8h6M18 31h-6c-7 0-6 7 0 7h6M18 46h-5c-6 0-7 7-1 7h6" stroke-width="3.3"/>
  <path d="M24 15h18" stroke="#ce4a29" stroke-width="4"/>
  <path d="M24 23q5-4 5 0l6-2 6 1M24 29l6-1 4 2 6-1M24 37q5-4 6 0l4-1" stroke-width="2.1"/>
  </g>
  <path d="M36 47 39 32 63 4Q68-1 76 9L50 40Z" fill="#ffcc57"/>
  <path d="M61 7 65 3Q72 1 76 9L72 14Z" fill="#e77159"/>
  <path d="M39 32 46 32 50 40 36 47Z" fill="#ffe5aa"/>
  <path d="m36 47 2-7 4 4Z" fill="#382e2a"/>
  <path d="m58 11 11 8-4 4-10-8Z" fill="#aac6c1" stroke-width="2"/>
  <path d="M46 31 56 19" stroke="#fff9bd" stroke-width="2"/>
  <path d="m49 35 11-13" stroke="#c55c29" stroke-width="2"/>`;

const questions=`<path d="M47 36 58 39 40 61Q33 62 29 56Z" fill="#4a4640"/>
  <path d="M37 48 45 39M33 53l2-2" stroke="#fcf1d0" stroke-width="2"/>
  <path d="M47 34C39 23 54 5 67 12 83 21 70 40 59 41Z" fill="#e35432"/>
  <path d="M56 36Q72 30 68 15 81 27 59 39Z" fill="#ac3726" stroke="none"/>
  <path d="M49 25q3-10 13-10" stroke="#ffdda5" stroke-width="3.4"/>
  <path d="m43 27 20 13-8 9-19-13Z" fill="#ffcd5c"/>
  <path d="M42 34 54 43" stroke="#fff3ba"/>
  <path d="M6 17C7 3 35-2 40 12Q46 25 29 30L33 38 19 32Q4 32 6 17Z" fill="#fdfcf3"/>
  <path d="M18 13C20 3 36 11 27 17Q23 19 23 21M23 26h.3" stroke="#245d4b" stroke-width="4"/>`;

const camera=`<g transform="rotate(-6 38 35)">
  <path d="M16 21 16 14 26 14 26 20M32 20 35 11 52 11 55 20" fill="#668e84"/>
  <path d="M10 19 63 18Q69 18 69 24L69 50Q69 56 62 56L13 57Q8 57 8 51L7 25Q7 19 10 19Z" fill="#f5bc48"/>
  <path d="M8 29 69 28 69 48 8 49Z" fill="#478775"/>
  <path d="M39 54C19 49 24 20 42 22 65 23 65 55 39 54Z" fill="#fff0bf"/>
  <path d="M37 48C23 41 36 20 48 30 59 38 48 55 37 48Z" fill="#374b4c"/>
  <path d="M38 43Q47 47 50 36 52 50 38 43Z" fill="#78a8ac" stroke="none"/>
  <path d="M35 37Q36 32 41 32M13 24l9-.4" stroke="#fffce8" stroke-width="3.7"/>
  <path d="M14 34v9m5-9v9m39-20h5" stroke-width="2.2"/>
  </g>
  <path d="M62 10 65 3m3 11 7-3M55 8 53 3" stroke="#c64123" stroke-width="3.8"/>`;

const review=`<g transform="rotate(-7 35 31)">
  <path d="M12 7 46 6 57 17 56 54 12 55Z" fill="#fffdf2"/>
  <path d="M46 6 45 18 57 17Z" fill="#ffd47c"/>
  <path d="m19 15 14-.2" stroke="#d15433" stroke-width="4"/>
  <path d="M19 23h18M19 31 31 30M19 39h14M21 47l17-1" stroke-width="2.3"/>
  </g>
  <path d="M53 39 60 33 75 50Q76 56 68 59Z" fill="#d7492b"/>
  <path d="m56 41 6-5 4 4-7 5Z" fill="#ffd066"/>
  <path d="M41 45C15 38 28 1 50 5 77 9 68 51 41 45Z" fill="#ebaf43"/>
  <path d="M42 40C23 35 33 5 50 10 69 16 60 45 42 40Z" fill="#d7ece6" stroke-width="2.2"/>
  <path d="M36 22Q38 15 45 14" stroke="#fffef5" stroke-width="4"/>
  <path d="m39 26 5 6 11-14" stroke="#245d4b" stroke-width="5"/>`;

export function storySteps(interview,current) {
  const steps=[
    [L('Izenburua','Titular'),headline],
    interview?[L('Galderak','Preguntas'),questions]:[L('Testua','Texto'),notebook],
    [L('Irudia','Imagen'),camera],
    [L('Berrikusi','Revisar'),review]
  ];
  return `<div class="steps">${steps.map(([name,art],i)=>`
    <button data-step="${i}" ${i===current?'aria-current="step"':''}>
      <span class="step-drawing">
        <svg viewBox="0 0 78 64" aria-hidden="true" focusable="false" fill="none" stroke="#352e26"
             stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round">${art}</svg>
        <b>${i+1}</b>
      </span>
      <span class="step-label">${name}</span>
    </button>`).join('')}</div>`;
}
