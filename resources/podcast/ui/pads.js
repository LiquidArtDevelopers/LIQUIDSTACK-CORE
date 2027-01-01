// Pequeños dibujos del estudio infantil. El texto accesible pertenece al botón.
const tinta = '#243e39', papel = '#fff8dc', luz = '#fffcef';
const menta = '#8ed4b4', verde = '#308b78', azul = '#78b9d8', mar = '#377998';
const ocre = '#ffc659', cobre = '#ce8042', barro = '#e87757';
let serial = 0;

const line = (d, stroke = tinta, width = 1.35) =>
    `<path d="${d}" stroke="${stroke}" stroke-width="${width}" fill="none"/>`;
const spot = (cx, cy, r, color = tinta) =>
    `<circle cx="${cx}" cy="${cy}" r="${r}" fill="${color}" stroke="none"/>`;
const turn = (angle, x, y, image) => `<g transform="rotate(${angle} ${x} ${y})">${image}</g>`;
const sparkle = (x, y, size, fill = ocre) =>
    `<g transform="translate(${x} ${y}) scale(${size})"><path d="M0-8Q1-1 6 0Q1 1 0 8Q-1 1-6 0Q-1-1 0-8Z" fill="${fill}" stroke-width="1.7"/></g>`;

const drawings = {
    paper: p => turn(-7,32,32,
        p('#d7ba8a','M11 19L59 17L58 49Q58 55 52 54L11 55Z')+
        p(papel,'M6 9L49 10L50 49Q50 54 54 54L11 55Q5 55 6 49Z')+
        line('M54 23L54 49',cobre,1.8)+
        line('M12 16L42 17',verde,4.2)+line('M11 22L43 22',tinta,1.8)+
        p(menta,'M12 27L29 27L28 42L11 41Z',1.8)+
        line('M12 39L18 33L22 37L26 34L28 37',verde,2.4)+spot(23,31,2,ocre)+
        line('M34 28L44 28M34 34L43 34M34 40L42 40M12 47L42 47',tinta,2.2)),
    panel: p => turn(4,32,32,
        p(verde,'M7 12L55 10Q59 10 59 14L58 52Q58 56 54 56L9 56Q6 56 6 52Z')+
        p(papel,'M5 10Q5 7 9 7L52 7Q56 7 56 11L55 49Q55 52 52 52L8 53Q5 53 5 49Z')+
        line('M6 18L54 18',tinta,2)+spot(12,13,2,verde)+spot(19,13,2,cobre)+
        p(menta,'M11 23L27 23L27 32L11 32Z',1.8)+
        p(azul,'M33 23L49 23L49 32L33 32Z',1.8)+
        p(azul,'M11 37L27 37L27 46L11 46Z',1.8)+
        p(menta,'M33 37L49 37L49 46L33 46Z',1.8)),
    horn: p => turn(-29, 30, 34,
        p(barro, 'M23 30C18 22 5 24 4 34C4 44 16 48 23 39L27 38L27 31Z') +
        line('M8 32Q12 26 17 29', papel, 2.4) +
        line('M11 41Q17 44 22 36M17 40L20 36M14 40L15 38', '#ab482e') +
        p(menta, 'M24 29L30 30L30 39L24 40Z', 1.8) +
        p(ocre, 'M29 30Q40 29 49 17L49 51Q41 41 29 39Z') +
        line('M32 33Q39 33 44 28', luz, 2.6) +
        line('M33 37L43 41M39 37L43 39M41 35L44 36', cobre) +
        p(cobre, 'M49 17C40 18 42 51 49 51C57 51 57 16 49 17Z') +
        p(tinta, 'M50 22C46 24 46 43 50 46Q56 35 50 22Z', 1.1) +
        line('M47 22Q45 26 46 33', papel, 1.9)
    ) + line('M52 11L55 6M55 17L61 15M58 22L61 23', verde, 2.5) + spot(44, 5, 1.2, cobre),

    applause: p =>
        p('#d69761', 'M36 50Q26 42 23 32L19 19Q18 15 21 15Q23 15 27 24L24 14Q23 10 26 10Q29 10 33 21L31 12Q31 9 34 9Q36 9 40 22L40 17Q40 14 43 15L48 31Q51 22 55 25Q57 26 55 32L51 44L51 51Z') +
        line('M38 42Q37 33 44 27M48 30L46 35', '#99512c') +
        p(azul, 'M36 48L52 43L57 53L40 59Z') + spot(50, 49, 1.4) +
        p('#f5be83', 'M11 46Q8 38 7 28Q7 24 10 24Q12 24 14 31L16 32L22 18Q24 15 26 17Q27 18 23 28L31 14Q33 11 35 14Q36 16 28 30L37 19Q40 16 41 19Q42 21 33 33L41 26Q44 24 45 27Q46 30 35 42Q30 47 23 50L20 53Z') +
        line('M15 31Q21 33 20 40M30 37L24 42M32 39L28 42', '#b86b43') +
        line('M12 38L14 42M19 30L22 24M30 23L33 17', papel, 1.9) +
        p(menta, 'M10 41L25 50L19 60L4 51Z') + spot(13, 49, 1.5) +
        line('M6 17L12 20M12 8L16 14M21 5L22 9M46 9L49 5', cobre, 2.3),

    crash: p =>
        turn(-22, 32, 15,
            p(barro, 'M27 11Q27 4 32 5Q38 5 37 11Z') +
            p(azul, 'M12 19Q15 9 31 10Q49 9 52 18L52 21L12 22Z') +
            line('M18 16L26 13M34 12L37 13', luz, 2.1) +
            line('M16 19L48 18M41 14L44 16M38 14L41 17')
        ) +
        turn(18, 30, 40,
            p(barro, 'M16 35L7 35Q2 35 3 39Q4 42 15 42M46 35L56 35Q61 35 60 39Q59 42 46 42') +
            p(azul, 'M12 32L50 31L49 49Q49 54 43 54L18 55Q13 55 13 51Z') +
            p(mar, 'M11 31C10 24 52 24 51 30C52 37 11 38 11 31Z') +
            line('M15 31Q28 27 45 30M19 39L19 49', luz, 2.6) +
            line('M25 51L42 51M40 43L46 39M40 47L46 43M41 50L46 47', mar)
        ) + line('M4 23L8 27M5 15L10 22M50 53L57 50M48 58L55 59', cobre, 2.2) + spot(59, 45, 1.6, barro),

    bell: p => turn(13, 32, 32,
        p(cobre, 'M28 15Q24 5 31 4Q40 3 36 15Z') +
        p(barro, 'M25 46Q24 57 32 58Q41 57 39 46Z') +
        p(ocre, 'M10 46Q17 39 17 26Q19 11 31 11Q46 10 47 26Q47 39 54 45L53 49Q31 52 10 49Z') +
        line('M22 30Q22 18 30 16M20 36L21 34M14 46L28 46', luz, 3) +
        line('M40 24Q41 35 44 39M35 41L43 34M40 41L45 37M43 43L47 40', cobre, 1.7) +
        line('M14 43Q29 45 49 42M28 54L32 55')
    ) + line('M8 24Q6 18 11 13M13 21L15 18M49 15Q56 18 57 25M49 10Q59 14 61 20', verde, 2.1),

    birds: p =>
        line('M9 55Q31 55 57 46', tinta, 3.8) + line('M9 54L29 52', cobre, 1.6) +
        p(menta, 'M48 48Q50 38 61 37Q59 46 48 48Z', 1.6) +
        p(verde, 'M24 53Q14 61 8 59Q14 52 24 53Z', 1.6) +
        line('M29 45L29 53M38 44L40 50', tinta, 2.3) +
        p(ocre, 'M49 20L61 24L48 30Z') +
        p(azul, 'M16 36L5 29L6 40L12 41L8 45Q14 48 20 42C31 54 49 45 51 30C58 12 38 6 30 19Z') +
        p(papel, 'M22 41Q36 41 39 27Q42 23 51 28C50 45 32 52 22 41Z', 1.4) +
        p(mar, 'M34 30Q28 21 10 26Q14 40 27 39Q34 38 34 30Z', 1.8) +
        line('M17 29L25 34M20 28L28 31M34 20Q37 15 41 16', luz, 1.6) +
        spot(44, 21, 2.7) + spot(43.2, 20.2, 0.9, luz) + spot(41, 28, 2.35, barro) +
        line('M30 17Q24 15 25 11M33 15L32 9', tinta, 1.8) + sparkle(14, 14, 0.9),

    magic: p =>
        p(verde, 'M7 52L35 25L40 30L13 59Q6 60 7 52Z') +
        p(papel, 'M26 34L34 26L39 31L31 39Z', 1.6) +
        line('M12 51L23 40', menta, 2.3) +
        p(ocre, 'M38 5L45 15L57 15L50 25L53 37L41 32L30 39L31 26L20 19L34 17Z') +
        line('M37 18L39 13L43 19M30 21L34 20', luz, 2.35) +
        line('M45 29L48 26M40 29L47 22M35 30L39 26', cobre) +
        sparkle(13, 27, 1, menta) + sparkle(45, 49, 1.15, barro) + sparkle(57, 41, 0.59) +
        spot(27, 9, 1.6, azul) + spot(56, 8, 1.2) + spot(31, 51, 1.8, ocre),

    camera: p => turn(-7, 32, 33,
        p(barro, 'M10 22L10 16L19 16L19 22Z', 1.8) +
        p(menta, 'M7 20L23 20L27 13L40 13L44 20L56 20Q60 20 59 26L59 49Q59 53 53 53L10 53Q4 53 5 47L5 25Q5 20 7 20Z') +
        p(verde, 'M5 30L59 29L59 43L5 44Z', 1.7) +
        p(papel, 'M46 23L55 23L55 27L46 27Z', 1.4) +
        p(papel, 'M16 36C16 18 45 15 46 35C47 55 17 56 16 36Z') +
        p(mar, 'M21 36C20 23 40 22 41 35C42 49 21 49 21 36Z', 1.8) +
        spot(31, 36, 6) + spot(28, 32, 2.6, luz) + spot(34, 39, 1.3, papel) +
        line('M9 24L15 24M31 17L36 17M10 48L13 48', luz, 2) +
        line('M49 40L55 34M49 36L52 33M53 41L56 38', menta)
    ) + sparkle(49, 10, 0.92) + spot(57, 7, 1.1, cobre),

    whistle: p =>
        turn(-19, 32, 32,
            p(menta, 'M12 36Q5 29 4 37Q3 45 12 44Z', 2) +
            p(barro, 'M11 33Q11 19 25 18L57 19L57 32L41 34Q38 51 25 51C15 51 9 43 11 33Z') +
            p('#ffb575', 'M11 33Q14 17 29 18L57 19L57 24L31 25L27 31Z', 1.6) +
            p(tinta, 'M31 20L42 20L40 24L30 24Z', 1) +
            p(papel, 'M15 37C14 23 36 22 36 36C36 51 15 51 15 37Z', 1.8) +
            p(ocre, 'M19 37C18 28 31 28 31 36C31 45 19 46 19 37Z', 1.4) +
            line('M22 35L24 33M46 27L54 27', luz, 2.3)
        ) + line('M22 15L19 9M30 12L32 5M37 13L42 8', verde, 2.5) + spot(48, 36, 1.5, barro),

    drum: p => turn(7, 32, 39,
        p(barro, 'M10 30L54 29L53 51Q41 63 12 54Z') +
        line('M13 35L21 55L29 36L40 56L48 35L52 47', papel, 2.2) +
        p(ocre, 'M11 49Q33 57 54 47L54 52Q34 63 11 54Z', 1.7) +
        p(ocre, 'M9 26L55 25L55 31C54 39 10 41 9 32Z', 1.8) +
        p(papel, 'M9 27C8 17 54 16 55 25C55 36 10 37 9 27Z') +
        line('M14 27Q22 32 41 30M18 52L24 54', cobre, 1.3)
    ) + line('M5 7L29 25M59 8L40 25', tinta, 5.2) +
        line('M5 7L29 25M59 8L40 25', ocre, 2.1) +
        spot(29, 25, 4) + spot(40, 25, 4) + spot(29, 25, 2.2, cobre) + spot(40, 25, 2.2, cobre) +
        line('M30 12L28 6M37 13L40 8', azul, 2.3),

    train: p =>
        p(papel, 'M46 15Q41 14 40 10Q37 13 33 10Q28 12 26 7Q28 2 34 5Q37 2 41 6Q49 4 46 15Z', 1.6) +
        p(menta, 'M9 23L29 23L29 46L9 46Z') +
        p(verde, 'M5 24L6 19Q17 15 31 18L33 23Z') +
        p(papel, 'M14 27L24 27L24 36L14 36Z', 1.6) +
        p(barro, 'M42 33L38 19L50 19L48 33Z') +
        p(verde, 'M28 28L48 28C57 28 56 43 52 44L28 44Z') +
        line('M33 32L45 32M34 35L37 35', menta, 2.4) +
        p(ocre, 'M6 43L55 42L60 51L8 51Z', 1.8) +
        [18, 34, 48].map(x => spot(x, 51, 7.1) + spot(x, 51, 4.7, barro) + spot(x, 51, 2)).join('') +
        line('M18 51L34 51', papel, 1.8) + line('M5 60L58 59', tinta, 1.6) + spot(55, 37, 3) + spot(55, 37, 1.5, ocre),

    scream: p =>
        line('M8 5L12 16M14 4L17 11M29 5L30 9M6 26L9 33', mar, 2.15) +
        turn(-17, 33, 35,
            line('M26 48L19 55M40 48L48 54', tinta, 6) +
            line('M26 48L19 55M40 48L48 54', azul, 2.6) +
            p(barro, 'M19 51Q15 45 12 49Q10 52 17 58Q19 60 23 55Z', 1.8) +
            p(barro, 'M45 52Q49 45 53 48Q56 52 48 58L43 55Z', 1.8) +
            p('#ffcb8f', 'M11 36Q5 33 6 29Q7 27 9 29Q8 23 11 23Q13 23 13 29Q17 27 16 31L15 35Z', 1.9) +
            p('#ffcb8f', 'M50 30Q46 23 50 23L52 24Q52 17 55 18L56 22Q60 18 60 23Q60 27 55 31Z', 1.9) +
            p(menta, 'M34 33Q45 33 50 27L57 31Q53 41 43 41L44 50Q33 54 22 50L23 43Q14 44 8 36L15 31Q18 36 34 33Z') +
            line('M26 48Q32 50 40 47M37 44L40 42M27 44L25 42', verde, 1.6) +
            p(ocre, 'M16 26C14 9 44 3 48 23C52 44 19 50 16 26Z', 2.4) +
            line('M22 18Q24 15 28 15M36 15L39 16', luz, 2) +
            line('M21 21L26 23L22 25M42 20L37 22L42 24', tinta, 2.35) +
            p(tinta, 'M25 35C23 24 37 19 40 33C41 40 27 42 25 35Z', 1.65) +
            p(barro, 'M27 36Q31 31 38 35Q34 40 27 36Z', 0.6)
        ) + line('M47 6L46 10M57 9L52 13', cobre, 2.35),

    boo: p => turn(9, 32, 32,
        p('#ffca8d', 'M46 15L38 15Q30 9 15 13Q10 14 12 20Q7 22 10 28Q5 32 10 36Q6 42 13 44L25 43Q26 47 26 54C27 61 34 61 36 55Q37 47 41 42L47 39Z', 2.45) +
        line('M12 20L23 20M10 28L22 28M10 36L22 36', tinta, 1.95) +
        line('M26 43Q33 38 28 29Q26 26 29 24Q33 21 37 22M36 36L41 31M37 39L42 34', cobre, 1.5) +
        line('M16 16L26 15M13 24L16 24M30 54L30 50', luz, 2.4) +
        p(menta, 'M43 11L58 11L57 43L44 42Z') +
        p(verde, 'M44 34L57 35L57 43L44 42Z', 1.5) +
        spot(50, 18, 2.25) + spot(49.6, 17.4, 0.8, luz)
    ) + line('M8 46L4 51M15 49L14 56M44 48L48 53M51 47L57 49', barro, 2.4),

    siren: p => turn(-5, 32, 36,
        p(barro, 'M12 47L15 26C16 9 47 7 49 25L52 47Z', 2.5) +
        p(ocre, 'M22 44L23 34Q25 23 32 24Q42 24 43 44Z', 1.6) +
        line('M20 30Q20 20 28 18M20 36L20 35M28 34Q29 29 33 29', luz, 2.8) +
        line('M43 22Q46 26 46 32M45 39L48 36M45 42L48 39', '#a13f2a', 1.65) +
        p(verde, 'M8 45Q27 42 55 44L59 53Q59 55 54 55L9 56Q5 56 5 53Z', 2.4) +
        line('M12 49L31 48M34 48L37 48', menta, 2.45) +
        spot(50, 50, 1.8, papel)
    ) + line('M8 31L3 29M12 20L5 16M22 11L19 5M33 8L34 3M43 11L48 5M53 19L59 15M55 29L61 28', cobre, 2.6),

    rim: p =>
        line('M31 31L31 50L16 59M31 50L34 59M31 50L48 57', tinta, 4.3) +
        line('M31 34L31 48M20 56L30 50L44 55', azul, 1.8) +
        turn(-11, 32, 31,
            p(cobre, 'M6 32Q28 24 58 31C63 42 4 43 6 32Z') +
            p(ocre, 'M5 31Q21 27 25 22Q31 15 39 22Q43 27 58 30Q61 34 34 35Q9 35 5 31Z', 2) +
            line('M11 31L25 27M27 24L29 23', luz, 2.2) +
            line('M28 31Q38 32 43 30M34 28L38 26M38 29L41 27', cobre, 1.6) +
            p(verde, 'M28 20L28 16L35 16L35 20Z', 1.8)
        ) +
        line('M5 45Q9 48 14 48M52 39Q57 38 60 33M54 43L58 41', mar, 1.9) +
        line('M6 6L24 25', tinta, 5.2) + line('M6 6L24 25', barro, 2.4) +
        spot(24, 25, 3.4) + spot(24, 25, 1.65, barro) +
        sparkle(47, 13, 1.25, ocre) + sparkle(56, 20, 0.65, menta) + spot(37, 8, 1.6, barro),

    ouch: p =>
        p(barro, 'M8 22L18 22L15 6L30 17L39 4L41 19L56 13L50 28L61 34L49 39L55 53L38 47L33 60L25 47L10 54L15 39L3 35L14 29Z', 2.3) +
        p(ocre, 'M11 35L21 31L20 16L31 24L36 14L37 24L48 22L44 33L52 35L42 38L46 45L35 42L32 51L27 41L18 45L22 37Z', 1.4) +
        turn(-32, 31, 33,
            p(papel, 'M15 25L47 25C58 25 58 41 47 41L15 41C5 41 5 26 15 25Z') +
            p(menta, 'M24 25L39 25L39 41L24 41Z', 1.6) +
            line('M28 33L35 33M31.5 29.5L31.5 36.5', tinta, 2.85) +
            [15, 20, 43, 48].map(x => spot(x, 31, 1) + spot(x, 35, 1)).join('')
        ) + spot(7, 13, 1.6, verde) + spot(57, 45, 1.8, azul) + line('M43 53L46 58M23 7L25 11', verde, 1.9),

    news: p =>
        p(verde, 'M30 39L35 39L36 53L46 55L46 58L19 59L19 55L30 53Z') +
        line('M14 25Q12 46 32 46Q51 46 50 24', tinta, 5.5) +
        line('M14 25Q12 46 32 46Q51 46 50 24', ocre, 2.2) +
        p(menta, 'M20 17C19 1 45 1 44 17L44 30C44 45 19 42 20 29Z') +
        p(papel, 'M20 24L44 24L44 30C44 45 19 42 20 29Z', 1.9) +
        line('M21 15L28 15M20 20L28 20M43 15L36 15M43 20L36 20', tinta, 2.2) +
        line('M26 11L32 9M32 34L37 29M36 35L40 31', verde, 1.7) +
        line('M8 13L13 17M55 12L51 17M4 23L9 24M55 23L60 22', barro, 2.4),

    warm: p =>
        p(barro, 'M32 56C19 48 6 37 6 23C7 8 23 7 31 21C37 6 55 6 57 21C59 34 44 48 32 56Z', 2.6) +
        line('M12 26Q10 19 16 17M20 16L22 17M38 20Q42 14 46 15', papel, 3) +
        line('M20 39Q25 44 32 48Q48 37 51 28', '#bf523a', 2.5) +
        line('M27 47L31 42M31 49L37 42M39 44L49 33', '#9c4c30', 1.25) +
        sparkle(10, 46, 0.82, menta) + sparkle(55, 44, 0.72) + sparkle(30, 9, 0.76) +
        spot(44, 51, 1.45, verde) + spot(20, 54, 1.2, tinta),

    mystery: p =>
        p(ocre, 'M34 6C17 23 32 47 57 37C53 57 31 63 16 51C-2 36 8 8 34 6Z', 2.45) +
        line('M12 29Q14 18 24 13M12 35L13 38', luz, 2.8) +
        p(luz, 'M15 28C15 21 24 21 24 28C24 35 15 36 15 28Z', 1.6) +
        spot(21, 28, 2.8) + spot(20.3, 26.9, 0.9, luz) + spot(27, 42, 2.6) +
        spot(17, 37, 2.45, barro) + line('M16 21L21 19', tinta, 1.8) +
        line('M33 54Q46 52 52 42M34 50L36 47M38 50L43 44M44 47L48 43', cobre, 1.65) +
        sparkle(45, 15, 1.2, azul) + sparkle(36, 28, 0.85, menta) + sparkle(56, 26, 0.62, ocre) +
        spot(53, 9, 1, tinta) + spot(48, 30, 1.5, verde),

    studio: p =>
        line('M16 25L39 6', tinta, 3.6) + line('M16 25L39 6', papel, 1.2) +
        spot(39, 6, 3.5) + spot(39, 6, 1.8, barro) +
        line('M48 7Q53 9 54 15M52 3Q60 7 60 15', verde, 2.45) +
        line('M14 54L14 59M50 54L50 59', tinta, 5) +
        p(verde, 'M6 25Q6 20 12 20L53 19Q61 19 61 26L60 50Q60 56 53 56L10 57Q5 57 5 51Z') +
        p(menta, 'M4 26Q4 21 10 21L51 20Q57 20 57 26L57 48Q57 54 51 54L10 55Q4 55 4 50Z') +
        p(papel, 'M10 27L51 26L51 33L10 34Z', 1.7) +
        line('M14 28L14 31M18 28L18 30M22 28L22 31M26 28L26 30M36 28L36 31M40 28L40 30M44 28L44 31M48 28L48 30', tinta, 1.2) +
        line('M31 27L30 33', barro, 2.8) +
        line('M11 40L30 39M11 44L30 43M11 48L30 47', tinta, 2.2) +
        spot(44, 43, 7.6) + spot(44, 43, 5.4, ocre) + line('M44 43L47 39', tinta, 1.9) +
        line('M8 24L21 23M37 51L43 51', luz, 1.8)
};

export function padArt(key) {
    if (!Object.hasOwn(drawings, key)) return '';
    const id = 'pad-grain-' + (++serial);
    const paint = (color, d, width = 2.2) =>
        `<path d="${d}" fill="${color}" stroke-width="${width}"/><path d="${d}" fill="url(#${id})" stroke="none"/>`;
    return `<svg xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false" viewBox="0 0 64 64" fill="none">
        <defs>
            <pattern id="${id}" patternUnits="userSpaceOnUse" width="9" height="13" patternTransform="rotate(32)">
                <path d="M2 0L1.7 8M7 5L7 13" stroke="#674229" stroke-width=".75" opacity=".22"/>
                <path d="M3 4L3.2 12M6 0L6 5" stroke="#fffef2" stroke-width="1.6" opacity=".21"/>
                <circle cx="7" cy="8" r=".65" fill="#573516" opacity=".24"/>
            </pattern>
        </defs>
        <g stroke="${tinta}" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">${drawings[key](paint)}</g>
    </svg>`;
}
