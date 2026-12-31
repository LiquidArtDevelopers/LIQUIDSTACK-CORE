<?php
declare(strict_types=1);
namespace App\Core\Communications;

use App\Core\WebAdmin\Http\WebAdminUi as Ui;

$catalog = $audienceData ?? ['categories'=>[], 'accounts'=>[]];
?>
<div class="cx-audience" data-recipients="<?= self::escape(json_encode($catalog, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) ?>">
    <div class="cx-address-summary">
        <h3 id="cx-scope"><?= Ui::text('¿Quién recibirá el correo?','Nork jasoko du mezua?') ?></h3>
        <div data-audience-summary role="status" aria-atomic="true">
            <strong data-total></strong>
            <span data-locales></span>
        </div>
    </div>
    <div class="cx-pick" role="radiogroup" aria-labelledby="cx-scope">
        <?php foreach ([Ui::text('Todas las cuentas','Kontu guztiak'),Ui::text('Por categorías','Kategoriaka'),Ui::text('Cuentas individuales','Banakako kontuak'),Ui::text('Otras direcciones','Beste helbide batzuk')] as $i=>$text): ?>
            <label><input type="radio" name="cx-audience" value="<?= $i ?>" <?= $i===0?'checked':'' ?>><?= $text ?></label>
        <?php endforeach ?>
    </div>
    <p data-audience-warning hidden role="status"></p>
    <div data-category-mode hidden>
        <div class="cx-address-filters">
            <input data-tag-search type="search" aria-label="<?= Ui::text('Buscar categoría','Bilatu kategoria') ?>" placeholder="<?= Ui::text('Buscar categoría','Bilatu kategoria') ?>">
            <select data-match aria-label="<?= Ui::text('Cómo combinar las categorías','Nola konbinatu kategoriak') ?>">
                <option value="any"><?= Ui::text('Cualquiera de las elegidas','Hautatutako edozein') ?></option>
                <option value="every"><?= Ui::text('Todas las elegidas a la vez','Hautatutako guztiak batera') ?></option>
            </select>
        </div>
        <div class="cx-address-list" data-tags role="group" aria-label="<?= Ui::text('Categorías de usuarios web','Webguneko erabiltzaileen kategoriak') ?>"></div>
        <p data-no-tags hidden></p>
        <div class="cx-selection">
            <span data-picked-tags></span>
            <button type="button" class="cx-link" data-clear-tags hidden><?= Ui::text('Quitar selección','Garbitu hautaketa') ?></button>
        </div>
    </div>
    <details data-individuals hidden>
        <summary><?= Ui::text('Añadir cuentas individuales','Gehitu banakako kontuak') ?> <span class="cx-badge" data-extra-count>0</span></summary>
    </details>
    <div data-people-panel hidden>
        <input data-account-search type="search" aria-label="<?= Ui::text('Buscar cuenta','Bilatu kontua') ?>" placeholder="<?= Ui::text('Buscar por cuenta o categoría','Bilatu kontuaren edo kategoriaren arabera') ?>">
        <div class="cx-address-list" data-accounts role="group" aria-label="<?= Ui::text('Cuentas individuales','Banakako kontuak') ?>"></div>
        <p data-no-accounts hidden><?= Ui::text('No hay cuentas que coincidan.','Ez dago bat datorren konturik.') ?></p>
        <div class="cx-selection">
            <span data-picked-accounts></span>
            <button type="button" class="cx-link" data-clear-accounts hidden><?= Ui::text('Quitar selección','Garbitu hautaketa') ?></button>
        </div>
    </div>
    <details data-extra-panel>
        <summary><?= Ui::text('Añadir direcciones externas','Gehitu kanpoko helbideak') ?> <span class="cx-badge" data-others-count>0</span></summary>
    </details>
    <div data-other-panel hidden>
        <p id="cx-address-help"><?= Ui::text('Pega una lista o pulsa Intro tras cada dirección. Separa los correos con espacios, comas, punto y coma o saltos de línea.','Itsatsi zerrenda bat edo sakatu Sartu helbide bakoitzaren ondoren. Bereizi helbideak zuriune, koma, puntu eta koma edo lerro-jauziekin.') ?></p>
        <div class="cx-address-external">
            <textarea rows="1" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" inputmode="email" enterkeyhint="done" aria-label="<?= Ui::text('Direcciones externas','Kanpoko helbideak') ?>" aria-describedby="cx-address-help" title="<?= Ui::text('Separa las direcciones con espacios, comas, punto y coma o saltos de línea','Bereizi helbideak zuriune, koma, puntu eta koma edo lerro-jauziekin') ?>" data-other-email placeholder="nombre@dominio.eus"></textarea>
            <select data-other-language aria-label="<?= Ui::text('Idioma del correo externo','Kanpoko mezuaren hizkuntza') ?>">
                <option value="eu"><?= Ui::text('Euskera','Euskara') ?></option>
                <option value="es"><?= Ui::text('Castellano','Gaztelania') ?></option>
            </select>
            <button type="button" data-add-external><?= $icon('plus') ?> <span><?= Ui::text('Añadir','Gehitu') ?></span></button>
        </div>
        <div class="cx-selection" data-editing-panel hidden>
            <span><?= Ui::text('Corrige la dirección o cambia su idioma.','Zuzendu helbidea edo aldatu hizkuntza.') ?></span>
            <button type="button" class="cx-link" data-cancel-external><?= Ui::text('Cancelar','Utzi') ?></button>
        </div>
        <div class="cx-selection" data-missing-panel hidden>
            <span data-missing-text></span>
            <button type="button" data-dismiss-missing><?= Ui::text('Entendido','Ulertuta') ?></button>
        </div>
        <div data-duplicates role="status"></div>
        <div data-others role="group" aria-label="<?= Ui::text('Direcciones añadidas','Gehitutako helbideak') ?>"></div>
    </div>
    <details data-exclusions>
        <summary><?= Ui::text('Revisar la lista y excluir cuentas','Berrikusi zerrenda eta baztertu kontuak') ?> <span class="cx-badge" data-excluded-count hidden></span></summary>
        <input data-person-search type="search" placeholder="<?= Ui::text('Buscar en la lista','Bilatu zerrendan') ?>" aria-label="<?= Ui::text('Buscar en la lista de destinatarios','Bilatu hartzaileen zerrendan') ?>">
        <div data-resolved class="cx-address-list"></div>
        <p data-no-resolved hidden><?= Ui::text('No hay coincidencias.','Ez dago emaitzarik.') ?></p>
    </details>
    <p data-audience-problem role="status"></p>
</div>
