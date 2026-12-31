export const lang=document.documentElement.lang;
export const t=(eu,es)=>lang==='eu'?eu:es;
export const fx={
    scream:t('Oihua','Grito'),applause:t('Txaloak','Aplausos'),horn:t('Turuta','Bocina'),siren:t('Sirena','Sirena'),
    boo:t('Uuuu!','Abucheos'),bell:t('Kanpaia','Campana'),rim:t('Txinpun!','¡Chimpún!'),drum:t('Danborra','Redoble'),
    crash:t('Danba!','Cacharros'),birds:t('Txoriak','Pájaros'),magic:t('Magia','Magia'),camera:t('Argazkia','Cámara'),
    whistle:t('Txistua','Silbato'),train:t('Trena','Tren'),ouch:t('Ai!','¡Ay!'),
    news:t('Albisteak','Informativo'),warm:t('Maitasuna','Romántica'),mystery:t('Tentsioa','Tensión')
};
export const labels={
    draft:t('Zirriborroa','Borrador'),review:t('Berrikusteko','En revisión'),returned:t('Zuzentzeko','Para corregir'),
    published:t('Argitaratuta','Publicado'),withdrawn:t('Erretiratuta','Retirado'),
    save:t('Gorde','Guardar'),submit:t('Bidali irakasleari','Enviar a revisión'),publish:t('Argitaratu','Publicar'),
    approve:t('Onartu eta argitaratu','Aprobar y publicar'),withdraw:t('Erretiratu','Retirar'),
    delete:t('Ezabatu saioa','Eliminar episodio'),remove:t('Ezabatu zatia','Eliminar fragmento'),
    return:t('Itzuli zuzentzeko','Devolver para corregir'),discard:t('Baztertu','Descartar'),
    cancel:t('Utzi','Cancelar'),cover:t('Aukeratu azala','Elegir portada'),close:t('Itxi','Cerrar'),
    studio:t('Estudioa','Estudio'),inbox:t('Berrikusi','Revisar'),library:t('Nire saioak','Mis episodios'),
    public:t('Entzun podcastak','Escuchar episodios'),new:t('Saio berria','Nuevo episodio'),
    login:t('Sartu estudioan','Entrar al estudio'),again:t('Saiatu berriro','Reintentar'),
};
export const prompts={
    publish:t('Edonork entzun ahal izango du saioa. Prest dago?', 'Cualquier persona que visite el catálogo podrá escuchar el episodio. ¿Está listo?'),
    submit:t('Irakasleak zure saioa entzungo du. Zuzentzeko itzul diezazuke edo argitaratu.', 'El docente podrá escuchar el episodio y devolvértelo para corregirlo o publicarlo.'),
    withdraw:t('Saioa katalogo publikotik kenduko da.', 'El episodio dejará de estar disponible en el catálogo público.'),
    delete:t('Saioa eta zati guztiak betiko ezabatuko dira.', 'Se eliminarán definitivamente el episodio y todos sus fragmentos.'),
    remove:t('Zati hau bakarrik ezabatuko da. Ezin da desegin.', 'Se borrará solo este fragmento. Esta acción es permanente.'),
    return:t('Zer aldatu behar da?', '¿Qué tiene que cambiar el autor?'),
    discard:t('Gorde gabeko zatia galduko da.', 'Se perderá el fragmento sin guardar.'),
};
const messages={
    expired:t('Saioa amaitu da. Sartu berriro.', 'Ha caducado tu sesión. Vuelve a entrar.'),
    disabled:t('Irakasleak ez du estudioa ireki.', 'El profesorado tiene cerrado el estudio.'),
    forbidden:t('Ezin zara hemen sartu. Egiaztatu zure kontua.', 'Este acceso no está disponible para tu cuenta.'),
    conflict:t('Beste leiho batean aldatu da. Ireki berriro.', 'El episodio ha cambiado en otra ventana. Vuelve a abrirlo.'),
    state:t('Ezin da aldaketa egin. Ireki berriro saioa.', 'El estado ha cambiado. Vuelve a abrir el episodio.'),
    title:t('Idatzi saioaren izenburua.', 'Escribe el título del episodio.'),
    cover:t('Aukeratu beste azal bat.', 'Elige otra portada.'),
    note:t('Idatzi zuzenketarako ohar bat.', 'Escribe una indicación para corregir.'),
    empty:t('Grabatu zati bat lehenengo.', 'Graba al menos un fragmento.'),
    takes:t('Ezin da zati gehiago gorde.', 'No se admiten más fragmentos.'),
    audio:t('Ezin izan da audioa irakurri.', 'No se pudo leer el audio.'),
    limit:t('Ez dago denbora nahikorik. Aukeratu zati laburrago bat.', 'El audio supera el tiempo disponible. Elige un fragmento más corto.'),
    size:t('Gehienez 64 MB.', 'Elige un archivo de hasta 64 MB.'),
    NotFoundError:t('Ez dago mikrofonorik.', 'No se ha encontrado el micrófono.'),
    NotAllowedError:t('Eman nabigatzaileari mikrofonoa erabiltzeko baimena.', 'Permite el acceso al micrófono en el navegador para grabar.'),
    NotSupportedError:t('Saiatu beste nabigatzaile batean.', 'Este navegador no admite la grabación. Prueba con otro.'),
    NotReadableError:t('Egiaztatu mikrofonoa eta saiatu berriro.', 'Comprueba la conexión del micrófono y vuelve a intentarlo.'),
    EncodingError:t('Aukeratu beste audio fitxategi bat.', 'Usa un archivo de audio compatible con este navegador.'),
};
export const errorText=e=>messages[e.name]||messages[e.message==='duration'?'limit':e.message]||t('Zerbait gaizki joan da. Saiatu berriro.', 'No se pudo completar la operación. Vuelve a intentarlo.');
