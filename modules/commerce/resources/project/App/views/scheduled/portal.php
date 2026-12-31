<?php
/** @var array $client */
$h=static fn(string $text):string=>htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$eu=$locale==='eu';
$practice=($client['simulation']??false)===true;
$publicPractice=($client['publicPractice']??false)===true;
$stripeTest=($client['stripeTest']??false)===true;
$trialPath=null;
if ($admin && $stripeTest) $trialPath=$config['paths']['es'];
elseif ($admin && $practice) $trialPath=$config['simulation']['public_paths']['es']??null;
$title=$admin?'Gestión de cursos':($eu?'Ikastaroak':'Cursos y actividades');
$home=$admin?$config['admin_home']:($config['home'][$locale]??'/');
$alternates=$admin?[]:array_diff_key($config['paths'],[$locale=>true]);
?>
<!doctype html>
<html lang="<?=$h($locale)?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?=$stripeTest?'Stripe TEST · ':($practice?($eu?'Proba · ':'Prueba · '):'')?><?=$h($title.' · '.$config['brand'])?></title>
    <?php if (!empty($config['favicon'])): ?><link rel="icon" href="<?=$h($config['favicon'])?>"><?php endif ?>
    <?php foreach ($css as $file): ?><link rel="stylesheet" href="/<?=$h($file)?>"><?php endforeach ?>
    <script type="module" src="<?=$h($src)?>"></script>
</head>
<body class="scheduled<?=$stripeTest?' scheduled--stripe-test':''?>">
<a class="sc-skip" href="#content"><?=$eu?'Edukira joan':'Saltar al contenido'?></a>
<header class="sc-top">
    <div class="sc-box">
        <?php if ($stripeTest && !$admin): ?>
        <span class="sc-brand">
        <?php else: ?>
        <a href="<?=$h($home)?>" class="sc-brand">
        <?php endif ?>
            <?php if (!empty($config['logo'])): ?><img src="<?=$h($config['logo'])?>" width="42" height="42" alt=""><?php endif ?>
            <span><?=$h($config['brand'])?></span>
        <?php if ($stripeTest && !$admin): ?></span><?php else: ?></a><?php endif ?>
        <?php if ($admin): ?><a class="sc-btn sc-btn--outline" href="<?=$h($home)?>"><?=$stripeTest?'Volver al simulador':'Volver a WebAdmin'?></a><?php endif ?>
        <?php foreach ($alternates as $lang=>$path): ?>
            <a class="sc-btn sc-btn--outline" data-language href="<?=$h($path)?>" hreflang="<?=$h($lang)?>" lang="<?=$h($lang)?>"><?=$lang==='es'?'Castellano':'Euskara'?></a>
        <?php endforeach ?>
    </div>
</header>
<main id="content" class="sc-box" data-scheduled="<?=$h(json_encode($client,JSON_THROW_ON_ERROR))?>">
    <?php if ($stripeTest): ?>
    <aside class="sc-practice" aria-label="Stripe TEST">
        <div>
            <strong><?=$eu?'Stripe · Probako ingurunea':'Stripe · Entorno de pruebas'?></strong>
            <?php if ($admin): ?>
                <p>Usa solo datos de prueba en Stripe. Este catálogo es independiente del simulador y de las ventas reales.</p>
            <?php else: ?>
                <p><?=$eu?'Ez sartu benetako daturik. Erreserbak bost minutu irauten du. Ez da dirurik kobratuko.':
                    'Usa solo datos ficticios. La reserva dura cinco minutos. No se realizará ningún cobro.'?></p>
                <p data-test-payments hidden></p>
                <span data-practice-name hidden></span>
            <?php endif ?>
        </div>
    </aside>
    <?php elseif ($practice): ?>
    <aside class="sc-practice" aria-label="<?=$eu?'Simulazioa':'Simulación'?>">
        <div>
            <?php if ($publicPractice): ?>
                <strong><?=$eu?'Izen-emateen simulazioa':'Prueba de inscripción'?></strong>
                <p><?=$eu?'Gehitu ikastaroak saskira. Lehenengo lekua gordetzen duzunetik bost minutu dituzu ordainketa simulatzeko. Ez dago benetako izen-ematerik edo kobrantzarik.':
                    'Añade uno o varios cursos al carrito. Tienes cinco minutos desde la primera reserva para simular el pago. No se realizará ningún cobro ni inscripción real.'?></p>
                <span data-practice-name hidden></span>
            <?php else: ?>
                <strong><?=$eu?'Simulazio pribatua':($admin?'Simulación privada · Gestión':'Simulación privada · Alumno')?></strong>
                <p><?=$eu?'Erabili fikziozko datuak. Ez dago benetako ordainketarik, mezurik edo erreserbarik.':
                    'Usa datos ficticios. Las plazas son de prueba, los pagos se simulan y los correos se quedan aquí.'?></p>
            <?php endif ?>
        </div>
        <?php if ($admin): ?>
            <a class="sc-btn" href="<?=$h($config['paths']['es'])?>" target="_blank" rel="noopener">Abrir vista de alumno ↗</a>
            <?php if (!empty($config['stripe_test_admin'])): ?>
                <a class="sc-btn" href="<?=$h($config['stripe_test_admin'])?>">Gestionar Stripe TEST</a>
            <?php endif ?>
        <?php elseif (!$publicPractice): ?>
            <a class="sc-btn" href="<?=$h($config['admin'])?>" target="_blank" rel="noopener"><?=$eu?'Ireki kudeaketa':'Abrir gestión'?> ↗</a>
        <?php endif ?>
    </aside>
    <?php elseif ($admin && !empty($env['SCHEDULED_SIMULATION_DIR']) && isset($config['simulation']['admin'])): ?>
        <aside class="sc-practice">
            <div><strong>Probar inscripciones</strong><p>Ensaya la gestión de grupos, los pagos y las devoluciones con plazas independientes.</p></div>
            <a class="sc-btn" href="<?=$h($config['simulation']['admin'])?>">Abrir simulador</a>
        </aside>
    <?php endif ?>
    <?php if ($trialPath): ?>
    <section class="sc-share" aria-label="Prueba en varios dispositivos" data-practice-share hidden>
        <div>
            <strong>Prueba en varios dispositivos</strong>
            <span data-access-label role="status"></span>
            <?php if ($stripeTest): ?>
                <p data-test-status></p>
            <?php else: ?>
                <p>Comparte el enlace para reservar sin entrar en WebAdmin. Cada navegador usa un perfil ficticio y todos ven las mismas plazas.</p>
            <?php endif ?>
        </div>
        <div class="sc-share__actions">
            <?php if ($stripeTest): ?>
                <a class="sc-btn sc-btn--outline" data-test-setup href="#stripe" hidden>Revisar Stripe</a>
                <button type="button" class="sc-btn" data-activate-test-payments hidden>Activar pagos de prueba</button>
            <?php endif ?>
            <a class="sc-btn sc-btn--outline" data-trial-link href="<?=$h($trialPath)?>" target="_blank" rel="noopener">Ver cursos ↗</a>
            <button type="button" class="sc-btn" data-copy-trial>Copiar enlace</button>
            <button type="button" class="sc-btn sc-btn--outline" data-toggle-trial hidden></button>
        </div>
        <output hidden></output>
    </section>
    <?php endif ?>
    <div class="sc-heading">
        <h1><?=$h($title)?></h1>
        <?php if (!$admin && !$practice && !$stripeTest): ?>
            <a class="sc-btn sc-btn--outline" data-member-home hidden><?=$eu?'Bazkide-gunea':'Área del socio'?></a>
        <?php endif ?>
        <span data-live></span>
    </div>
    <?php if ($admin): ?>
    <details class="sc-infrastructure">
        <summary>Conexión y requisitos de las reservas</summary>
        <p>El indicador «En directo» confirma la conexión al servicio de plazas. Si se interrumpe, se desactivan las nuevas reservas hasta actualizar el aforo.</p>
        <p>WebSocket configurado · <code><?=empty($socket)?'Pendiente de configurar':$h($socket.'/scheduled/ws')?></code></p>
        <p>Para instalar el módulo, prepara un subdominio con certificado TLS y un proxy inverso que admita WebSocket. Reutiliza el mismo subdominio y puerto para otros módulos en tiempo real. Las webs que no usen estas funciones no lo necesitan.</p>
    </details>
    <?php endif ?>
    <div role="alert" data-alert hidden></div>
    <section data-hold hidden></section>
    <nav class="sc-tabs" data-nav aria-label="<?=$h($title)?>"></nav>
    <?php if ($admin): ?>
        <section data-panel aria-label="<?=$h($title)?>"><p role="status">Cargando horarios…</p></section>
    <?php else: ?>
        <?=controller('moduleCourseCatalog01',0,[
            'portal'=>true,'locale'=>$locale,'label'=>$title,'view'=>$client['catalogView']??'week',
        ])?>
    <?php endif ?>
    <noscript><?=$eu?'Gaitu JavaScript ordutegiak ikusteko.':'Activa JavaScript para consultar las plazas.'?></noscript>
</main>
<footer class="sc-box sc-bottom">
    <?php if (!$stripeTest): ?>
        <a class="sc-btn sc-btn--outline" href="<?=$h($client['privacy'])?>"><?=$eu?'Pribatutasun politika':'Política de privacidad'?></a>
    <?php endif ?>
    <span><?=$h($config['brand'])?></span>
</footer>
</body>
</html>
