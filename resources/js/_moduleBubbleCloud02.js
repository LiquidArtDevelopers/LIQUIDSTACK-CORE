import { createBubbleCloud } from './_bubbleCloud.js';

// Draw a narrow waist between two flared contact points, behind the SSR buttons.
// The tips retreat along each circumference as the bridge approaches rupture.
function bridge(ctx, a, b, distance, remaining) {
    const radius = Math.min(a.r, b.r);
    const tip = radius * .4 * Math.sqrt(remaining);
    const neck = radius * .16 * remaining ** 1.4;
    const start = Math.sqrt(a.r ** 2 - tip ** 2) - 1;
    const end = distance - Math.sqrt(b.r ** 2 - tip ** 2) + 1;
    const mid = (start + end) / 2;
    const dx = (end - start) * .18;
    ctx.save();
    ctx.translate(a.x, a.y);
    ctx.rotate(Math.atan2(b.y - a.y, b.x - a.x));
    const glass = ctx.createLinearGradient(start, 0, end, 0);
    glass.addColorStop(0, a.tint);
    glass.addColorStop(1, b.tint);
    ctx.fillStyle = glass;
    ctx.globalAlpha = .22 + remaining * .46;
    ctx.beginPath();
    ctx.moveTo(start, -tip);
    ctx.bezierCurveTo(start + dx, -neck, mid - dx, -neck, mid, -neck);
    ctx.bezierCurveTo(mid + dx, -neck, end - dx, -neck, end, -tip);
    ctx.lineTo(end, tip);
    ctx.bezierCurveTo(end - dx, neck, mid + dx, neck, mid, neck);
    ctx.bezierCurveTo(mid - dx, neck, start + dx, neck, start, tip);
    ctx.closePath();
    ctx.fill();
    ctx.restore();
}

function magnets(root, balls) {
    const strength = Number(root.dataset.magnetism);
    const reach = Number(root.dataset.reach);
    const capture = Math.max(16, reach * .25);
    const pairs = [];
    balls.forEach((a, index) => {
        for (let j = 0; j < index; j += 1) {
            pairs.push({ a, b: balls[j], joined: false });
        }
    });

    // Measure the space between surfaces, not centres. A broken bond has to
    // come close again before it can reattach, even when dragged with no RAF.
    function connect(seed = false) {
        for (const pair of pairs) {
            const { a, b } = pair;
            pair.distance = Math.hypot(b.x - a.x, b.y - a.y);
            pair.gap = pair.distance - a.r - b.r;
            if (pair.joined && pair.gap >= reach) {
                pair.joined = false;
                a.degree--;
                b.degree--;
            }
        }
        if (seed) pairs.sort((a, b) => a.gap - b.gap);
        for (const pair of pairs) {
            const { a, b } = pair;
            if (pair.joined || pair.gap > (seed ? reach * .89 : capture)) continue;
            // Avoid a mesh of crossed threads on mount. A deliberate collision
            // must still stick when both bubbles already have neighbours.
            if ((a.degree >= 3 || b.degree >= 3) && (seed || pair.gap > 15)) continue;
            pair.joined = true;
            a.degree++;
            b.degree++;
        }
    }

    return {
        reset() {
            for (const p of balls) {
                p.degree = 0;
                p.tint = getComputedStyle(p.node).color;
            }
            for (const pair of pairs) pair.joined = false;
            connect(true);
        },
        pull(step) {
            connect();
            for (const { a, b, distance, gap, joined } of pairs) {
                if (!joined || !distance) continue;
                const nx = (b.x - a.x) / distance;
                const ny = (b.y - a.y) / distance;
                // A held bubble retains its throw velocity for pointerup. It
                // should not keep pulling its neighbour after the hand stops.
                const speed = (b.held ? 0 : b.vx * nx + b.vy * ny)
                    - (a.held ? 0 : a.vx * nx + a.vy * ny);
                const spring = (gap - reach * .31) * 32 + speed * 4;
                const kick = Math.max(-3200, Math.min(3200, spring * strength)) * step;
                if (!a.held) {
                    a.vx += nx * kick;
                    a.vy += ny * kick;
                }
                if (!b.held) {
                    b.vx -= nx * kick;
                    b.vy -= ny * kick;
                }
            }
        },
        paint(context) {
            connect();
            for (const { a, b, distance, gap, joined } of pairs) {
                if (joined) bridge(context, a, b, distance, 1 - Math.max(0, gap) / reach);
            }
        },
    };
}

export const { init: initModuleBubbleCloud02, cleanup: cleanupModuleBubbleCloud02 }
    = createBubbleCloud('.moduleBubbleCloud02', magnets);

if (import.meta.hot) import.meta.hot.dispose(() => cleanupModuleBubbleCloud02());
