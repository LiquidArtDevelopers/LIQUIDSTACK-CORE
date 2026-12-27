import { createBubbleCloud } from './_bubbleCloud.js';

// Older snippets can still opt into faint proximity traces. They exert no force.
function proximity(root, balls) {
    if (root.dataset.links === '0') return null;
    return {
        paint(context) {
            balls.forEach((p, index) => {
                for (let j = 0; j < index; j += 1) {
                    const other = balls[j];
                    const gap = Math.hypot(other.x - p.x, other.y - p.y) - p.r - other.r;
                    if (gap >= 150) continue;
                    context.globalAlpha = Math.min((150 - gap) / 380, .4);
                    context.beginPath();
                    context.moveTo(p.x, p.y);
                    context.lineTo(other.x, other.y);
                    context.stroke();
                }
            });
        },
    };
}

export const { init: initModuleBubbleCloud01, cleanup: cleanupModuleBubbleCloud01 }
    = createBubbleCloud('.moduleBubbleCloud01', proximity);

if (import.meta.hot) import.meta.hot.dispose(() => cleanupModuleBubbleCloud01());
