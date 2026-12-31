// Diálogos y subidas del editor de mensajes y del editor de firma.
export function createMailTools(contactHref,form,warn,track=()=>{}) {
    const dialog = document.querySelector('.compose-dialog');
    const detail = dialog.querySelector('[name=detail]');
    let busy = false;
    detail.addEventListener('input',()=>detail.setCustomValidity(''));
    dialog.querySelector('form').addEventListener('submit',event=>{
        const type = dialog.dataset.mode;
        const value = detail.value.trim();
        if ((!value && detail.required) || (value && ['tel','email'].includes(type) && !contactHref(type,value))) {
            event.preventDefault();
            detail.setCustomValidity(!value?commText('Completa el campo.','Bete eremua.'):type==='tel'?commText('Revisa el teléfono.','Egiaztatu telefonoa.'):commText('Revisa el correo electrónico.','Egiaztatu helbide elektronikoa.'));
            detail.reportValidity();
        }
    });
    function ask(type,current='') {
        return new Promise(resolve => {
            const image = type==='image';
            const picker = dialog.querySelector('[name=image]');
            const [title,label,inputType,placeholder,maxLength] = {
                image:[commText('Insertar imagen','Txertatu irudia'),commText('Texto alternativo','Ordezko testua'),'text',commText('Describe la imagen','Deskribatu irudia'),250],
                link:[commText('Enlace web','Web-esteka'),commText('Dirección web','Web-helbidea'),'url','https://',2048],
                tel:[commText('Teléfono','Telefonoa'),commText('Número de teléfono','Telefono-zenbakia'),'tel','943 000 000',32],
                email:[commText('Correo electrónico','Posta elektronikoa'),commText('Dirección de correo','Posta-helbidea'),'email','nombre@example.org',254],
            }[type];
            dialog.dataset.mode = type;
            dialog.querySelector('form').reset();
            dialog.querySelector('h2').textContent = title;
            dialog.querySelector('[data-file-picker]').hidden = !image;
            picker.required = image;
            detail.setCustomValidity('');
            detail.type = inputType;
            detail.value = current;
            detail.maxLength = maxLength;
            detail.required = image || !current;
            detail.placeholder = placeholder;
            if (type==='link') detail.pattern='https?://.+';
            else detail.removeAttribute('pattern');
            dialog.querySelector('[data-dialog-label]').textContent = label+(current?' · Vacía el campo para quitar el enlace':'');
            dialog.querySelector('[type=submit]').textContent = current?commText('Aplicar','Aplikatu'):commText('Insertar','Txertatu');
            dialog.returnValue='';
            dialog.addEventListener('close',()=>resolve(dialog.returnValue==='apply' ?
                {detail:detail.value.trim(),file:picker.files[0]} : null), {once:true});
            dialog.showModal();
            (image ? picker : detail).focus();
        });
    }
    dialog.querySelector('[data-cancel]').addEventListener('click',()=>dialog.close('cancel'));
    async function upload(file,kind) {
        if (!file || busy) return;
        if (file.size>5242880) return warn(commText('El archivo supera el límite de 5 MiB.','Fitxategiak 5 MiB-ko muga gainditzen du.'));
        warn();
        busy = true;
        const data = new FormData();
        data.append('csrf',form.elements.csrf.value);
        data.append('kind',kind);
        data.append('action','upload');
        data.append('filename',file.name);
        data.append('file',file);
        const status = form.querySelector('.compose-upload');
        status.textContent = 'Subiendo '+file.name+'…';
        try {
            const response = await fetch(location.pathname,{method:'POST',body:data});
            const result = await response.json();
            if (!response.ok) return warn(result.error || commText('No se pudo subir el archivo.','Ezin izan da fitxategia igo.'));
            if (kind==='image') track?.(result);
            return result;
        } catch {
            return warn(commText('No se pudo subir el archivo. Comprueba tu conexión y que la sesión esté abierta.','Ezin izan da fitxategia igo. Egiaztatu konexioa eta saioa hasita dagoela.'));
        } finally {
            busy = false;
            status.textContent='';
        }
    }
    return {ask,upload,busy:()=>busy};
}
