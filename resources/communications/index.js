window.commText = (es,eu) => document.querySelector('[data-proposal]')?.dataset.ui === 'eu' ? eu : es;
import {gsap} from 'gsap';
window.gsap = gsap;
import {createMailTools} from './controls.js';
import {Editor, getMarkRange} from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import Image from '@tiptap/extension-image';
import TextAlign from '@tiptap/extension-text-align';

// La imagen pertenece al administrador de esta sesión. El servidor reconstruye el CID para cada entrega.
const LocalImage = Image.extend({
    addAttributes: () => ({'data-id': {default: null}, alt: {default: ''}}),
    parseHTML: () => [{
        tag: 'img[data-id]',
        getAttrs: node => /^[0-9a-f]{32}$/.test(node.dataset.id) ? {} : false,
    }],
    renderHTML({HTMLAttributes: attrs}) {
        return ['img', {...attrs, src: '?view=file&id=' + encodeURIComponent(attrs['data-id'])}];
    },
    addInputRules: () => [],
}).configure({allowBase64: false});

const pictureWidth = value => Math.max(32, Math.min(464, Math.round(Number(value) || 120)));
const SignatureImage = LocalImage.extend({
    addAttributes() {
        return {
            ...this.parent(),
            'data-align': {
                default: 'center',
                parseHTML: node => ['left','center','right'].includes(node.dataset.align) ? node.dataset.align : 'center',
            },
            'data-width': {
                default: 120,
                parseHTML: node => pictureWidth(node.dataset.width),
                renderHTML: attrs => ({'data-width': attrs['data-width'], width: attrs['data-width']}),
            },
        };
    },
});

function contactHref(type, value) {
    if (type === 'tel' && /^\+?[0-9 ().-]+$/.test(value)) {
        const number = value.replace(/[ ().-]/g, '');
        return /^\+?[0-9]{3,15}$/.test(number) ? 'tel:' + number : '';
    }
    if (type === 'email' && value.length <= 254
        && /^[a-z0-9_+-]+(?:\.[a-z0-9_+-]+)*@[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/i.test(value)) {
        return 'mailto:' + value;
    }
    return '';
}

function allowedLink(href) {
    if (/^https?:\/\//i.test(href)) return true;
    if (/^tel:/i.test(href)) return Boolean(contactHref('tel', href.slice(4)));
    if (/^mailto:/i.test(href)) return Boolean(contactHref('email', href.slice(7)));
    return false;
}

// Usamos el mismo atributo que admite el HTML de correo, sin estilos inyectados.
const Alignment = TextAlign.extend({
    addGlobalAttributes() {
        return [{
            types: this.options.types,
            attributes: {textAlign: {
                default: null,
                parseHTML: node => this.options.alignments.includes(node.getAttribute('align')) ? node.getAttribute('align') : null,
                renderHTML: attrs => attrs.textAlign ? {align: attrs.textAlign} : {},
            }},
        }];
    },
}).configure({types: ['heading', 'paragraph'], alignments: ['left','center','right']});

const icons = {
    link: 'M10 13a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-2 2 M14 11a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l2-2',
    image: 'M3 4h18v16H3z M3 17l5-5 4 4 4-6 5 6 M8 8a1 1 0 1 0 2 0 1 1 0 1 0-2 0',
    bulletList:'M8 6h13 M8 12h13 M8 18h13 M3 6h.4 M3 12h.4 M3 18h.4',
    orderedList:'M10 6h11 M10 12h11 M10 18h11 M3 5l2-1v6 M3 15c2-3 5 0 2 2l-2 3h4',
    left:'M4 5h16 M4 10h10 M4 15h16 M4 20h10',
    center:'M4 5h16 M7 10h10 M4 15h16 M7 20h10',
    right:'M4 5h16 M10 10h10 M4 15h16 M10 20h10',
    undo:'M3 11l5-5 M3 11l5 5 M4 11h10q7 0 7 8',
    redo:'M21 11l-5-5 M21 11l-5 5 M20 11H10q-7 0-7 8',
};

window.createMailEditor = (box, ask, upload, options = {}) => {
    const field = box.querySelector('textarea');
    const bar = box.querySelector('.compose-tools');
    const picture = options.signature && box.querySelector('.signature-picture');
    const selectedImage = () => options.signature && editor.state.selection.node?.type.name === 'image';
    const width = picture && document.createElement('input');
    const buttons = [];
    function render() {
        if (picture) {
            picture.hidden = !selectedImage();
            if (!picture.hidden && document.activeElement !== width) {
                width.value = editor.state.selection.node.attrs['data-width'];
            }
        }
        for (const [button, active] of buttons) {
            if (active) button.setAttribute('aria-pressed',String(active()));
        }
    }
    const editor = new Editor({
        element: box.querySelector('.compose-document'),
        extensions: [
            StarterKit.configure({
                code: false, codeBlock: false, horizontalRule: false, strike: false, heading: {levels: [2,3]},
                link: {openOnClick: false, autolink: false, linkOnPaste: false, isAllowedUri: allowedLink},
            }), options.signature ? SignatureImage : LocalImage, Alignment,
        ],
        content: field.value, injectCSS: false,
        editorProps: {
            attributes: {role: 'textbox', 'aria-multiline':'true',
                ...(options.signature ? {'aria-label':commText('Firma de correo','Posta-sinadura')} : {
                    lang: box.dataset.editor, 'aria-label':'Mensaje en '+ (box.dataset.editor==='eu'?commText('euskera','euskara'):commText('castellano','gaztelania')),
                })},
            handleDrop: (view,event) => { event.preventDefault(); return true; },
            // El portapapeles no importa imágenes ni formatos ajenos al correo.
            handlePaste: (view,event) => {
                const text = event.clipboardData?.getData('text/plain');
                if (text) {
                    const content = text.split(/\r?\n/).map(line => ({
                        type:'paragraph', content:line ? [{type:'text',text:line}] : [],
                    }));
                    editor.commands.insertContent(content);
                }
                return true;
            },
        },
    });
    function updateImage(attrs) {
        if (!selectedImage()) return;
        const position = editor.state.selection.from;
        editor.chain().updateAttributes('image', attrs).setNodeSelection(position).run();
    }
    if (picture) {
        const label = document.createElement('label');
        Object.assign(width, {type:'number', min:'32', max:'464', step:'1', inputMode:'numeric'});
        label.append('Ancho de imagen ', width, ' px');
        picture.append(label);
        width.addEventListener('input', () => {
            if (width.value && width.validity.valid) updateImage({'data-width': width.valueAsNumber});
        });
        width.addEventListener('change', () => {
            if (!selectedImage()) return;
            const previous = editor.state.selection.node.attrs['data-width'];
            const size = width.value ? pictureWidth(width.value) : previous;
            width.value = size;
            if (size !== previous) updateImage({'data-width':size});
        });
        width.addEventListener('keydown', event => {
            if (event.key === 'Enter') {
                event.preventDefault();
                editor.commands.focus();
            }
        });
    }
    function insertLogo(id, alt) {
        if (!/^[0-9a-f]{32}$/.test(id)) return false;
        const {from} = editor.state.selection;
        const inserted = editor.chain().focus().insertContent({type:'image', attrs:{'data-id':id, alt}}).run();
        if (inserted && options.signature) {
            // Una imagen en bloque puede dividir el párrafo en dos.
            let nearest;
            editor.state.doc.descendants((node, pos) => {
                if (node.type.name === 'image' && node.attrs['data-id'] === id
                    && (nearest === undefined || Math.abs(pos-from) < Math.abs(nearest-from))) nearest = pos;
            });
            if (nearest !== undefined) editor.commands.setNodeSelection(nearest);
        }
        return inserted;
    }
    async function addContact(type) {
        if (!['tel','email'].includes(type)) return false;
        const href = editor.getAttributes('link').href || '';
        const prefix = type === 'tel' ? 'tel:' : 'mailto:';
        const {from, to, empty, $from} = editor.state.selection;
        const selected = editor.state.doc.textBetween(from, to, ' ').trim();
        const range = empty && href.startsWith(prefix) && getMarkRange($from, editor.schema.marks.link);
        const label = range && editor.state.doc.textBetween(range.from, range.to);
        const natural = label && contactHref(type, label) === href;
        const current = natural ? label : href.startsWith(prefix) ? href.slice(prefix.length)
            : contactHref(type, selected) ? selected : '';
        const result = await ask(type, current);
        if (!result) return false;
        const detail = result.detail.trim();
        const chain = editor.chain().focus();
        if (empty && href) chain.extendMarkRange('link');
        if (!detail) return href ? chain.unsetLink().run() : false;
        const url = contactHref(type, detail);
        if (!url) return false;
        const link = {type:'text',text:detail,marks:[{type:'link',attrs:{href:url}}]};
        if (selectedImage()) {
            const next = editor.state.doc.nodeAt(to);
            if (next?.type.name === 'paragraph' && !next.content.size) {
                return chain.setTextSelection(to + 1).insertContent(link).run();
            }
            return chain.insertContentAt(to, {type:'paragraph',content:[link]}).run();
        }
        if (natural) return chain.insertContent(link).run();
        if (empty && !href) {
            const adjacent = $from.nodeBefore?.marks.some(mark => mark.type.name === 'link');
            return chain.insertContent(adjacent ? [{type:'text',text:' '}, link] : link).run();
        }
        return chain.setLink({href:url}).run();
    }
    function tool(key, label, action, active, text) {
        const button = document.createElement('button');
        button.type = 'button';
        button.title = label;
        button.setAttribute('aria-label', label);
        button.dataset.tool = key;
        if (text) button.textContent = text;
        else button.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="'+icons[key]+'"/></svg>';
        button.addEventListener('mousedown', e => e.preventDefault());
        button.addEventListener('click',action);
        bar.append(button);
        buttons.push([button,active]);
    }
    const act = method => () => editor.chain().focus()[method]().run();
    const is = key => () => editor.isActive(key);
    tool('bold',commText('Negrita','Lodia'),act('toggleBold'),is('bold'),'N');
    tool('italic',commText('Cursiva','Etzana'),act('toggleItalic'),is('italic'),'C');
    tool('underline',commText('Subrayado','Azpimarratua'),act('toggleUnderline'),is('underline'),'S');
    tool('heading',commText('Título','Izenburua'),() => editor.chain().focus().toggleHeading({level:2}).run(),is('heading'),'T');
    tool('bulletList',commText('Lista con viñetas','Buletdun zerrenda'),act('toggleBulletList'),is('bulletList'));
    tool('orderedList',commText('Lista numerada','Zenbakitutako zerrenda'),act('toggleOrderedList'),is('orderedList'));
    for (const [key,label] of [['left',commText('Alinear a la izquierda','Lerrokatu ezkerrean')],['center',commText('Centrar','Erdiratu')],['right',commText('Alinear a la derecha','Lerrokatu eskuinean')]]) {
        tool(key,label,() => {
            if (selectedImage()) updateImage({'data-align':key});
            else editor.chain().focus().setTextAlign(key).run();
        },() => selectedImage() ? editor.state.selection.node.attrs['data-align'] === key : editor.isActive({textAlign:key}));
    }
    tool('link',commText('Enlace','Esteka'),async () => {
        const current = editor.getAttributes('link').href || '';
        if (options.signature && current.startsWith('tel:')) return addContact('tel');
        if (options.signature && current.startsWith('mailto:')) return addContact('email');
        const result = await ask('link',current);
        if (!result) return;
        const href = result.detail;
        const chain = editor.chain().focus().extendMarkRange('link');
        if (!href) chain.unsetLink().run();
        else if (editor.state.selection.empty && !current) {
            chain.insertContent({type:'text',text:href,marks:[{type:'link',attrs:{href}}]}).run();
        } else chain.setLink({href}).run();
    },is('link'));
    tool('image',commText('Insertar imagen','Txertatu irudia'),async () => {
        const result = await ask('image');
        if (!result) return;
        const file = await upload(result.file,'image');
        if (!file) return;
        insertLogo(file.id, result.detail);
    });
    tool('undo',commText('Deshacer','Desegin'),act('undo'));
    tool('redo',commText('Rehacer','Berregin'),act('redo'));
    editor.on('transaction', render);
    if (options.onChange) editor.on('update', () => options.onChange());
    render();
    return {
        insertLogo, addContact,
        setHtml(html) {
            editor.commands.setContent(html);
            editor.commands.focus('end');
        },
        empty: () => editor.isEmpty || (!editor.getText().trim() && !editor.getHTML().includes('<img ')),
        focus: () => editor.commands.focus(),
        sync: () => {field.value = editor.getHTML();},
    };
};

window.mailEditorTools = (form,warn,track) => createMailTools(contactHref,form,warn,track);
