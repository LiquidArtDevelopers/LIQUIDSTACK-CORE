<?php
declare(strict_types=1);
namespace App\Core\Communications;

use App\Core\WebAdmin\Http\WebAdminUi as Ui;

/** @see DeskView::render() */
$icons = [
    'avisos'=>'M18 8a6 6 0 0 0-12 0c0 6-3 7-3 9h18c0-2-3-3-3-9ZM10 21h4',
    'noticias'=>'M5 21h14a2 2 0 0 0 2-2V7h-4M3 19V3h14v16c0 2 2 2 2 2H5a2 2 0 0 1-2-2ZM7 8h6M7 12h6M7 16h3',
    'correo'=>'M2 5h20v14H2zM2 5l10 8L22 5',
    'next'=>'M5 12h14m-6-6 6 6-6 6', 'back'=>'M19 12H5m6-6-6 6 6 6',
    'close'=>'M5 5l14 14m0-14L5 19', 'expand'=>'M9 4H4v5m11-5h5v5M4 15v5h5m11-5v5h-5',
    'clip'=>'M20 12 11 21a6 6 0 0 1-8-8L13 3a4 4 0 0 1 6 6L9 19a2 2 0 0 1-3-3l9-9',
    'config'=>'M4 7h3m4 0h9M4 17h9m4 0h3M7 7a2 2 0 1 0 4 0 2 2 0 1 0-4 0M13 17a2 2 0 1 0 4 0 2 2 0 1 0-4 0',
    'down'=>'M6 9l6 6 6-6', 'plus'=>'M12 5v14M5 12h14',
    'clock'=>'M12 3a9 9 0 1 1 0 18 9 9 0 1 1 0-18ZM12 7v5l3 2',
    'date'=>'M4 5h16v16H4zM8 3v4m8-4v4M4 10h16M8 15l3 3 5-5',
    'alert'=>'M10.3 4a2 2 0 0 1 3.4 0l8 14a2 2 0 0 1-1.7 3H4a2 2 0 0 1-1.7-3ZM12 10v4m0 3v.2',
    'info'=>'M12 3a9 9 0 1 1 0 18 9 9 0 1 1 0-18ZM12 8v.25M11 12h1v4h1',
    'image'=>'M3 4h18v16H3z M3 17l5-5 4 4 4-6 5 6 M8 8a1 1 0 1 0 2 0 1 1 0 1 0-2 0',
    'history'=>'M3 4v5h5M3 9a9 9 0 1 1 1 9M12 7v5l3 2',
    'eye'=>'M2 12Q12 -3 22 12Q12 27 2 12ZM9 12a3 3 0 1 1 6 0 3 3 0 1 1-6 0',
];
$noticeIcons = ['avisos'=>Ui::text('Aviso general','Ohar orokorra'),'clock'=>Ui::text('Horario','Ordutegia'),'date'=>Ui::text('Fecha límite','Epea'),'alert'=>Ui::text('Importante','Garrantzitsua'),'info'=>Ui::text('Información','Informazioa')];
$icon = static fn(string $id) => '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="'.$icons[$id].'"/></svg>';
$channels = [
    'avisos'=>[Ui::text('Avisos','Oharrak'),Ui::text('Destaca un mensaje breve en el área privada.','Nabarmendu mezu labur bat eremu pribatuan.')],
    'noticias'=>[Ui::text('Noticias internas','Barneko albisteak'),Ui::text('Comparte novedades solo con las personas que elijas.','Partekatu berriak hautatutako pertsonekin bakarrik.')],
    'correo'=>[Ui::text('Envío de correos','Mezuak bidali'),Ui::text('Prepara un correo por grupos o revisa los envíos anteriores.','Prestatu mezu bat taldeka edo berrikusi aurreko bidalketak.')],
];
$settings = [
    'remitente'=>[Ui::text('Cuenta remitente','Bidaltzailearen kontua'),Ui::text('Dirección de envío, respuestas y conexión.','Helbidea, erantzunak eta konexioa.')],
    'prueba'=>[Ui::text('Prueba de envío','Bidalketa-proba'),Ui::text('Comprueba la entrega con uno o dos destinatarios reales.','Egiaztatu bidalketa benetako hartzaile batekin edo birekin.')],
    'firma'=>[Ui::text('Firma de correo','Posta-sinadura'),Ui::text('Identidad y datos de contacto al pie del mensaje.','Identitatea eta harremanetarako datuak mezuaren amaieran.')],
];
$dialog = static function(string $id, string $title, string $back = '', bool $expand = false) use ($icon,$sender): void { ?>
    <dialog data-layer="<?= $id ?>" aria-labelledby="cx-<?= $id ?>">
        <div class="cx-surface" data-dialog-surface>
        <header>
            <div>
                <?php if ($back): ?><button class="cx-link" data-back><?= $icon('back').$back ?></button><?php endif ?>
                <h2 id="cx-<?= $id ?>"><?php if (in_array($id,['avisos','noticias'],true)) echo $icon($id); ?><?= $title ?></h2>
            </div>
            <?php if ($id === 'correo' && $sender): ?><button data-go="ajustes"><?= $icon('config') ?> <?= Ui::text('Configurar correo','Posta konfiguratu') ?></button><?php endif ?>
            <?php if ($expand): ?><button class="cx-tool" data-expand aria-pressed="false"><?= $icon('expand') ?><span><?= Ui::text('Ampliar','Handitu') ?></span></button><?php endif ?>
            <button class="cx-tool" data-close aria-label="<?= Ui::text('Cerrar','Itxi') ?>"><?= $icon('close') ?></button>
        </header>
<?php };
$languages = static function (): void { ?>
    <div class="cx-row" role="group" aria-label="<?= Ui::text('Versión del contenido','Edukiaren bertsioa') ?>">
        <button data-lang="eu" aria-pressed="true"><?= Ui::text('Euskera','Euskara') ?></button>
        <button data-lang="es" aria-pressed="false"><?= Ui::text('Castellano','Gaztelania') ?></button>
    </div>
<?php };
$richEditor = static function (string $label): void { ?>
    <textarea hidden></textarea>
    <div class="compose-editor">
        <div class="compose-tools" role="group" aria-label="<?= Ui::text('Formato '.$label,'Testu-formatua') ?>"></div>
        <div class="compose-document"></div>
    </div>
<?php };
$recipients = static fn(int $total): string => $total === 1
    ? Ui::text('1 destinatario','Hartzaile bat')
    : $total . ' ' . Ui::text('destinatarios','hartzaile');
$latest = $history[0] ?? null;
$pending = array_filter($history,static fn(array $item): bool => $item['pending']>0);
?>
<div class="cx" data-proposal data-default="<?= self::escape($default) ?>" data-ui="<?= Ui::language() ?>" data-posts="<?= self::escape(json_encode($posts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) ?>">
    <noscript><a href="?view=history"><?= Ui::text('Comunicados sin JavaScript','Jakinarazpenak JavaScript gabe') ?></a></noscript>
    <section data-screen="inicio">
        <h1 tabindex="-1"><?= Ui::text('Comunicaciones','Komunikazioak') ?></h1>
        <div class="cx-preview-link"><p><?= Ui::text('Elige dónde quieres que reciban el mensaje.','Aukeratu non jasoko duten mezua.') ?></p>

        </div>
        <div class="cx-grid">
            <?php foreach ($channels as $id=>[$name,$info]): ?>
                <button class="cx-tile" data-go="<?= $id ?>" aria-haspopup="dialog">
                    <span class="cx-tile-title"><span class="cx-symbol"><?= $icon($id) ?></span><strong><?= $name ?></strong><?= $icon('next') ?></span>
                    <span><?= $info ?></span>
                </button>
            <?php endforeach ?>
        </div>
    </section>
    <?php $dialog('correo',Ui::text('Envío de correos','Mezuak bidali'),Ui::text('Volver a Comunicaciones','Itzuli komunikazioetara')); ?>
    <div class="cx-body">
        <div class="cx-summary">
            <button class="cx-primary" data-go="redactor"><?= $icon('plus') ?> <?= Ui::text('Nuevo comunicado','Jakinarazpen berria') ?></button>
            <?php if ($latest): ?>
            <button class="cx-tile" data-go="detalle" data-campaign="<?= (int)$latest['id'] ?>"><span><?= Ui::text('Último envío','Azken bidalketa') ?></span>
                <strong><?= self::escape($latest['subject']) ?></strong>
                <span><?= $recipients((int)$latest['total']) ?> · <?= CommunicationsView::badge($latest['status']) ?></span></button>
            <?php endif ?>
        </div>
        <?php if ($worker && $worker['state']!=='ready'): ?>
            <p class="cx-error"><?= Ui::text('Comprueba el estado del proceso automático de envíos.', 'Egiaztatu bidalketa automatikoen egoera.') ?></p>
        <?php endif ?>
        <?php if ($pending): ?>
        <div class="cx-fold">
            <button data-fold aria-expanded="true" aria-controls="cx-pending"><?= $icon('clock') ?> <?= Ui::text('Cola de envíos','Bidalketa-ilara') ?>
                <span class="cx-badge"><?= count($pending) ?></span><?= $icon('down') ?></button>
            <div id="cx-pending">
            <?php foreach ($pending as $item): ?>
                <button class="cx-history" data-go="detalle" data-campaign="<?= (int)$item['id'] ?>">
                    <?= self::escape($item['subject']) ?><span><?= (int)$item['pending'] ?> <?= Ui::text('pendientes','zain') ?> <?= CommunicationsView::badge($item['status']) ?></span>
                </button>
            <?php endforeach ?>
            </div>
        </div>
        <?php endif ?>
        <div class="cx-fold" data-library="<?= self::escape(json_encode($drafts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) ?>">
            <button data-fold aria-expanded="false" aria-controls="cx-drafts"><?= $icon('noticias') ?> <?= Ui::text('Borradores','Zirriborroak') ?> <span class="cx-badge" data-draft-count>0</span><?= $icon('down') ?></button>
            <div id="cx-drafts" hidden>
                <input type="search" data-draft-filter placeholder="<?= Ui::text('Buscar por asunto','Bilatu gaiaren arabera') ?>" aria-label="<?= Ui::text('Buscar borrador','Bilatu zirriborroa') ?>">
                <div data-draft-list></div>
            </div>
        </div>
        <p data-library-error role="alert" hidden></p>
        <div class="cx-fold">
            <button data-fold data-history aria-expanded="false" aria-controls="cx-list"><?= $icon('history') ?> <?= Ui::text('Histórico de envíos','Bidalketen historia') ?> <span class="cx-badge"><?= count($history) ?></span><?= $icon('down') ?></button>
            <div id="cx-list" hidden>
                <input type="search" data-history-filter placeholder="<?= Ui::text('Buscar por asunto o fecha','Bilatu gaiaren edo dataren arabera') ?>" aria-label="<?= Ui::text('Buscar envío','Bilatu bidalketa') ?>">
                <?php foreach ($history as $item): ?>
                    <button class="cx-history" data-go="detalle" data-campaign="<?= (int)$item['id'] ?>">
                        <?= self::escape($item['subject']) ?><span><?= gmdate('d/m/Y',strtotime($item['createdAt'])) ?>
                        · <?= $recipients((int)$item['total']) ?> <?= CommunicationsView::badge($item['status']) ?> <?= $icon('next') ?></span>
                    </button>
                <?php endforeach ?>
                <button class="cx-report" data-go="registro" aria-haspopup="dialog"><?= Ui::text('Revisar el registro de entregas e incidencias','Begiratu bidalketen eta gorabeheren erregistroa') ?></button>
            </div>
        </div>
    </div>
        </div>
    </dialog>
    <?php $dialog('registro',Ui::text('Entregas e incidencias','Bidalketak eta gorabeherak'),Ui::text('Volver a correos','Itzuli posta-atalera')); ?>
        <div class="cx-body">
            <input type="search" data-event-filter placeholder="<?= Ui::text('Buscar por tipo, fecha o resultado','Bilatu motaren, dataren edo emaitzaren arabera') ?>" aria-label="<?= Ui::text('Buscar en el registro','Bilatu erregistroan') ?>">
            <p data-events-status role="status"></p>
            <ul data-events></ul>
        </div></div>
    </dialog>
    <?php $dialog('ajustes',Ui::text('Configurar correo','Posta konfiguratu'),Ui::text('Volver a correos','Itzuli posta-atalera')); ?>
        <div class="cx-body cx-grid">
            <?php foreach ($settings as $id=>[$name,$info]): ?>
                <button class="cx-tile" data-go="<?= $id ?>" aria-haspopup="dialog">
                    <span class="cx-tile-title"><strong><?= $name ?></strong><?= $icon('next') ?></span>
                    <span><?= $info ?></span>
                </button>
            <?php endforeach ?>
        </div>
        </div>
    </dialog>
    <?php $dialog('remitente',Ui::text('Cuenta remitente','Bidaltzailearen kontua'),Ui::text('Volver a configuración','Itzuli ezarpenetara')); ?>
        <div class="cx-body">
            <div class="waComms" data-sender><?= $sender ? SenderView::render(self::escape($path),$csrf,$sender) : '' ?></div>
            <p role="status" data-sender-result></p>
        </div>
        </div>
    </dialog>
    <?php $dialog('firma',Ui::text('Firma de correo','Posta-sinadura'),Ui::text('Volver a configuración','Itzuli ezarpenetara'),true); ?>
        <div class="cx-body compose-panel">
            <label><input type="checkbox" data-use-signature <?= !empty($signature['enabled'])?'checked':'' ?>> <?= Ui::text('Usar firma gráfica','Erabili sinadura grafikoa') ?></label>
            <div data-signature data-revision="<?= (int)($signature['revision'] ?? 0) ?>" data-editor="<?= $default ?>"
                data-value="<?= self::escape($signature['html'] ?? '') ?>">
                <?php $richEditor('de la firma'); ?>
                <div class="signature-picture"></div>
            </div>
            <div class="cx-row"><button data-contact="tel"><?= Ui::text('Teléfono','Telefonoa') ?></button><button data-contact="email"><?= Ui::text('Correo','Posta') ?></button></div>
        </div>
        <footer><span data-signature-copy role="status"></span><button class="cx-primary" data-save-signature><?= Ui::text('Guardar firma','Gorde sinadura') ?></button></footer>
        </div>
    </dialog>
    <?php $dialog('detalle',Ui::text('Detalle del envío','Bidalketaren xehetasunak'),Ui::text('Volver a correos','Itzuli posta-atalera'),true); ?>
        <div class="cx-body">
            <div class="cx-detail-tools">
                <?php $languages(); ?>
                <span data-record-state></span>
            </div>
            <details class="cx-original"><summary data-detail-count></summary><div data-original-list></div></details>
            <div class="waComms" data-record-controls></div>
            <div data-record-files class="cx-row"></div>
            <div data-detail-content></div>
        </div>
        <footer><small><?= Ui::text('La copia conserva los destinatarios disponibles y permite editarlos.','Kopiak eskuragarri dauden hartzaileak gordetzen ditu. Aldatu egin ditzakezu.') ?></small><button data-reuse class="cx-primary"><?= $icon('plus') ?> <?= Ui::text('Reutilizar como borrador','Berrerabili zirriborro gisa') ?></button></footer>
        </div>
    </dialog>
    <?php $dialog('redactor',Ui::text('Nuevo comunicado','Jakinarazpen berria'),'',true); ?>
        <nav class="cx-steps" aria-label="<?= Ui::text('Pasos del comunicado','Jakinarazpenaren urratsak') ?>">
            <?php foreach ([Ui::text('Destinatarios','Hartzaileak'),Ui::text('Redactar','Idatzi'),Ui::text('Revisar y enviar','Berrikusi eta bidali')] as $n=>$label): ?>
                <button data-step="<?= $n ?>"><b><?= 'ABC'[$n] ?></b> <?= $label ?></button>
            <?php endforeach ?>
        </nav>
        <div class="cx-body">
            <section data-part="0">
                <p data-copied hidden></p>
                <?php require __DIR__.'/audience.php'; ?>
            </section>
            <section data-part="1" hidden>
                <?php $languages(); ?>
                <form data-files-form class="compose-panel">
                    <input type="hidden" name="csrf" value="<?= self::escape($csrf) ?>">
                    <?php foreach (['envio','prueba'] as $index=>$mode): ?>
                    <div data-mode="<?= $index ?>" hidden>
                        <?php foreach (['eu'=>'euskera','es'=>'castellano'] as $lang=>$name): ?>
                            <div data-version="<?= $lang ?>" data-editor="<?= $lang ?>" <?= $lang==='es'?'hidden':'' ?>>
                                <label><?= Ui::text('Asunto','Gaia') ?><input type="text" maxlength="150" lang="<?= $lang ?>" placeholder="<?= Ui::text('Asunto en '.$name,$lang==='eu'?'Gaia euskaraz':'Gaia gaztelaniaz') ?>"></label>
                                <?php $richEditor('del mensaje en '.$name); ?>
                            </div>
                        <?php endforeach ?>
                    </div>
                    <?php endforeach ?>
                    <div class="compose-files">
                        <input type="file" id="cx-files" hidden multiple accept=".pdf,.jpg,.jpeg,.png">
                        <button type="button" data-attach><?= $icon('clip') ?> <?= Ui::text('Adjuntar archivos','Erantsi fitxategiak') ?></button>
                        <span><?= Ui::text('PDF, JPG o PNG · 5 MiB por archivo · Comunes a ambas versiones','PDF, JPG edo PNG · 5 MiB fitxategiko · Bi bertsioetan berdinak') ?></span>
                        <ul aria-label="<?= Ui::text('Archivos adjuntos','Eranskinak') ?>"></ul>
                    </div>
                    <p class="compose-upload" role="status"></p>
                    <p role="alert" data-upload-error hidden></p>
                </form>
                <p data-needed role="status" hidden><?= Ui::text('Completa el asunto y el mensaje de cada idioma necesario.','Idatzi gaia eta mezua behar den hizkuntza bakoitzean.') ?></p>
            </section>
            <section data-part="2" hidden>
                <h3><?= Ui::text('Revisa antes de confirmar','Berrikusi berretsi aurretik') ?></h3>
                <p data-addressing></p>
                <div data-address-list></div>
                <div data-file-summary hidden></div>
                <div data-review></div>
                <p data-check-status role="status"></p>
                <label class="cx-consent"><input type="checkbox" data-accept>
                    <?= Ui::text('He revisado el contenido y los destinatarios. Confirmo el envío.','Edukia eta hartzaileak berrikusi ditut. Bidalketa berresten dut.') ?></label>
            </section>
        </div>
        <footer>
            <button data-previous></button>
            <div class="cx-store">
                <span data-save-status role="status"></span>
                <button data-save><?= Ui::text('Guardar borrador','Gorde zirriborroa') ?></button>
            </div>
            <button class="cx-primary" data-continue></button>
        </footer>
        </div>
    </dialog>
    <?php foreach (['avisos'=>Ui::text('Nuevo aviso','Ohar berria'),'noticias'=>Ui::text('Nueva noticia','Albiste berria')] as $id=>$new):
        $notice=$id==='avisos';
        $dialog($id,$channels[$id][0],'',!$notice); ?>
        <div class="cx-body cx-editor">
            <div class="cx-side">
                <button class="cx-primary" data-entry="new" aria-pressed="true"><?= $icon('plus').' '.$new ?></button>
                <h3><?= $icon('history') ?> <?= $notice ? Ui::text('Histórico de avisos','Oharren historia') : Ui::text('Histórico de noticias','Albisteen historia') ?></h3>
                <select data-choose-entry aria-label="<?= Ui::text('Histórico','Historia') ?>"></select>
            </div>
            <div class="cx-draft">
                <div class="cx-options">
                    <label><?= Ui::text('Quién puede verlo','Nork ikus dezake') ?><select data-audience>
                        <option value=""><?= Ui::text('Todas las cuentas con acceso','Sarbidea duten kontu guztiek') ?></option>
                        <?php foreach ($audienceData['categories'] as $category): ?>
                            <option value="<?= self::escape($category['id']) ?>"><?= self::escape($category['name']) ?></option>
                        <?php endforeach ?>
                    </select></label>
                    <?php if ($notice): ?>
                    <div class="cx-icons" role="group" aria-label="<?= Ui::text('Icono del aviso','Oharraren ikonoa') ?>">
                        <span><?= Ui::text('Icono','Ikonoa') ?> · <span data-icon-name></span></span>
                        <div>
                            <?php foreach ($noticeIcons as $key=>$name): ?>
                                <button data-notice-icon="<?= $key ?>" title="<?= $name ?>" aria-label="<?= $name ?>" aria-pressed="false"><?= $icon($key) ?></button>
                            <?php endforeach ?>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="cx-cover">
                        <span><?= Ui::text('Imagen destacada','Irudi nagusia') ?></span>
                        <div>
                            <button data-cover aria-haspopup="dialog"><?= $icon('image') ?><img hidden alt=""><span><?= Ui::text('Elegir imagen','Aukeratu irudia') ?></span></button>
                            <button class="cx-tool" data-no-cover hidden title="<?= Ui::text('Quitar imagen destacada','Kendu irudi nagusia') ?>" aria-label="<?= Ui::text('Quitar imagen destacada','Kendu irudi nagusia') ?>"><?= $icon('close') ?></button>
                        </div>
                    </div>
                    <?php endif ?>
                </div>
                <?php if (!$notice): ?>
                    <p class="compose-upload" role="status"></p>
                    <p role="alert" data-news-error hidden></p>
                <?php endif ?>
                <?php $languages(); ?>
                <?php foreach (['eu','es'] as $lang): ?>
                    <div data-version="<?= $lang ?>" <?= $lang==='es'?'hidden':'' ?>>
                        <label><?= Ui::text('Título','Izenburua') ?><input maxlength="150" lang="<?= $lang ?>" placeholder="<?= $notice?Ui::text('Título del aviso','Oharraren izenburua'):Ui::text('Título de la noticia','Albistearen izenburua') ?>"></label>
                        <?php if ($notice): ?>
                            <label><?= Ui::text('Texto breve','Testu laburra') ?><textarea rows="3" maxlength="1000" lang="<?= $lang ?>"></textarea></label>
                        <?php else: ?>
                            <label hidden data-cover-description><?= Ui::text('Texto alternativo de la imagen destacada','Irudi nagusiaren ordezko testua') ?><input maxlength="250" lang="<?= $lang ?>" placeholder="<?= Ui::text('Describe la imagen en '.($lang==='eu'?'euskera':'castellano'),$lang==='eu'?'Deskribatu irudia euskaraz':'Deskribatu irudia gaztelaniaz') ?>"></label>
                            <div class="compose-panel" data-news-body></div>
                        <?php endif ?>
                    </div>
                <?php endforeach ?>
                <?php if (!$notice): ?>
                    <template data-rich-news><div><?php $richEditor('de la noticia'); ?></div></template>
                <?php endif ?>
            </div>
        </div>
        <footer class="cx-post-footer">
            <button data-back aria-label="<?= Ui::text('Volver a Comunicaciones','Itzuli komunikazioetara') ?>"><?= $icon('back') ?> <span><?= Ui::text('Volver','Itzuli') ?></span></button>
            <span data-post-status role="status" aria-live="polite"></span>
            <button data-go="lectura" aria-haspopup="dialog"><?= $icon('eye') ?> <?= Ui::text('Vista previa','Aurrebista') ?></button>
            <button data-remove-post hidden><?= Ui::text('Retirar','Kendu') ?></button>
            <button data-save-post class="cx-primary"><?= $notice ? Ui::text('Guardar aviso','Gorde oharra') : Ui::text('Guardar noticia','Gorde albistea') ?></button>
        </footer>
        </div>
    </dialog>
    <?php endforeach ?>
    <?php $dialog('lectura',Ui::text('Vista previa','Aurrebista'),Ui::text('Volver a editar','Itzuli editorera')); ?>
        <div class="cx-body">
            <label><?= Ui::text('Ver como','Ikusi honela') ?><select data-reader>
                <?php $groupNames = array_column($audienceData['categories'],'name','id');
                foreach ($audienceData['accounts'] as $account):
                    $names = array_map(static fn($id) => $groupNames[$id] ?? '', $account['categories']); ?>
                    <option data-tags="<?= self::escape(json_encode($account['categories'], JSON_THROW_ON_ERROR)) ?>"><?= self::escape($account['name'].' · '.(implode(', ', $names) ?: Ui::text('Sin categoría','Kategoriarik gabe'))) ?></option>
                <?php endforeach ?>
                <option data-denied-user><?= Ui::text('Cuenta sin permiso','Baimenik gabeko kontua') ?></option>
            </select></label>
            <button class="cx-tile" data-go="pieza" aria-haspopup="dialog"><strong data-reading-title></strong><span><?= Ui::text('Leer en esta página','Irakurri orri honetan') ?> <?= $icon('next') ?></span></button>
            <p data-denied hidden><?= Ui::text('Esta cuenta no vería la publicación.','Kontu honek ez luke argitalpena ikusiko.') ?></p>
            <p><?= Ui::text('Comprueba qué vería cada cuenta. Vuelve al editor para guardar los cambios.','Egiaztatu kontu bakoitzak zer ikusiko lukeen. Itzuli editorera aldaketak gordetzeko.') ?></p>
        </div>
        </div>
    </dialog>
    <?php $dialog('pieza',Ui::text('Área privada','Eremu pribatua'),Ui::text('Volver a la lista','Itzuli zerrendara')); ?>
        <div class="cx-body">
            <article class="cx-sheet" data-private><small></small><h3></h3><div data-private-content></div></article>
        </div>
        </div>
    </dialog>
</div>
<div class="compose-panel"><?= self::editorDialog() ?></div>
