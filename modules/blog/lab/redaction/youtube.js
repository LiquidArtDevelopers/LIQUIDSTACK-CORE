// Same video_id contract as CORE's BlogDocumentValidator.
const validId = id => typeof id === 'string' && /^[A-Za-z0-9_-]{11}$/u.test(id);

// Read one literal iframe as text. Never create a document or load pasted resources.
function iframeSource(text) {
    const frame = /^<iframe(\s[^<>]*)>\s*<\/iframe\s*>$/iu.exec(text);
    if (!frame) return null;
    const attrs = frame[1].trimEnd();
    const attribute = /\s+([a-z_:][\w.:-]*)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>\x60]+)))?/iyu;
    let src = null;
    while (attribute.lastIndex < attrs.length) {
        const match = attribute.exec(attrs);
        if (!match) return null;
        const name = match[1].toLowerCase();
        if (name === 'srcdoc') return null;
        if (name !== 'src') continue;
        if (src !== null) return null;
        src = match[2] ?? match[3] ?? match[4] ?? '';
    }
    return src?.replace(/&(?:amp|#38|#x26);/giu, '&') ?? null;
}

/** Extract only the video ID. No player options, tracking parameters or markup are kept. */
export function youtubeId(input) {
    if (typeof input !== 'string') return null;
    const text = input.trim();
    const source = text.startsWith('<') ? iframeSource(text) : text;
    if (!source || /[\s\x00-\x1f\x7f\\<>"'\x60]/u.test(source)) return null;
    const match = /^(?:(?:https?:)?\/\/)?([^/?#]+)(\/[^?#]*)(?:\?([^#]*))?(?:#.*)?$/iu.exec(source);
    if (!match) return null;
    const host = match[1].toLowerCase();
    const path = match[2].replace(/\/$/u, '');
    let id;
    if (host === 'youtu.be') {
        id = path.slice(1);
    } else if (host === 'youtube-nocookie.com' || host === 'www.youtube-nocookie.com') {
        if (!path.startsWith('/embed/')) return null;
        id = path.slice('/embed/'.length);
    } else if (['youtube.com', 'www.youtube.com', 'm.youtube.com'].includes(host)) {
        if (path === '/watch') {
            const values = new URLSearchParams(match[3]).getAll('v');
            if (values.length !== 1) return null;
            id = values[0];
        } else {
            id = /^\/(?:shorts|embed|live)\/([^/]+)$/u.exec(path)?.[1];
        }
    }
    return validId(id) ? id : null;
}

export function youtubeSrc(id) {
    return validId(id) ? 'https://www.youtube-nocookie.com/embed/' + id : null;
}
