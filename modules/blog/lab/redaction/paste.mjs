/**
 * Split clipboard text into blocks. Values are plain text, including any
 * literal angle brackets. Render them with textContent or a form field.
 *
 * @param {string} text
 * @returns {Array<{type: 'p'|'h2'|'h3'|'h4'|'h5'|'h6'|'ul'|'ol', value: string}>}
 */
export function parsePaste(text) {
    const blocks = [];
    let listType = null;
    let items = [];

    function finishList() {
        if (listType) {
            blocks.push({ type: listType, value: items.join('\n') });
            listType = null;
            items = [];
        }
    }

    for (const raw of text.split(/\r\n|[\r\n\u2028\u2029]/u)) {
        const line = raw.trim();
        const item = /^(?:([-+*•◦▪‣])|\d+[.)])\s+(.+)$/u.exec(line);
        if (item) {
            const type = item[1] ? 'ul' : 'ol';
            if (type !== listType) {
                finishList();
                listType = type;
            }
            items.push(item[2]);
            continue;
        }

        finishList();
        if (!line) continue;

        const heading = /^(#{1,6})\s+(.+)$/u.exec(line);
        if (heading) {
            blocks.push({ type: 'h' + Math.max(2, heading[1].length), value: heading[2] });
        } else {
            blocks.push({ type: 'p', value: line });
        }
    }
    finishList();
    return blocks;
}
