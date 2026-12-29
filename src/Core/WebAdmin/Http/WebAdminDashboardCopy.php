<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Http;

/** Only labels owned by dashboard providers. Never translate editorial titles or profile names. */
final class WebAdminDashboardCopy
{
    public static function label(string $label): string
    {
        return WebAdminUi::text($label, match ($label) {
            'Artículos' => 'Artikuluak',
            'Crear artículo' => 'Sortu artikulua',
            'Ver artículos' => 'Ikusi artikuluak',
            'Aún no hay artículos.' => 'Oraindik ez dago artikulurik.',
            'Artículos publicados en los últimos 6 meses' => 'Azken 6 hilabeteetan argitaratutako artikuluak',
            'Últimos artículos editados' => 'Editatutako azken artikuluak',
            'Cada artículo cuenta una vez, aunque tenga varios idiomas.' => 'Artikulu bakoitza behin zenbatzen da, nahiz eta hainbat hizkuntzatan egon.',
            'Calendario' => 'Egutegia',
            'Crear evento' => 'Sortu ekitaldia',
            'Ver calendario' => 'Ikusi egutegia',
            'Aún no hay eventos.' => 'Oraindik ez dago ekitaldirik.',
            'Últimos eventos editados' => 'Editatutako azken ekitaldiak',
            'Estado de los eventos' => 'Ekitaldien egoera',
            'Cada serie recurrente cuenta como un evento.' => 'Behin baino gehiagotan egiten den ekitaldia behin bakarrik zenbatzen da.',
            'Productos' => 'Produktuak',
            'Añadir producto' => 'Gehitu produktua',
            'Ver catálogo' => 'Ikusi katalogoa',
            'Aún no hay productos.' => 'Oraindik ez dago produkturik.',
            'Últimos productos editados' => 'Editatutako azken produktuak',
            'Solicitudes' => 'Eskaerak',
            'Ver solicitudes' => 'Ikusi eskaerak',
            'Aún no hay solicitudes.' => 'Oraindik ez dago eskaerarik.',
            'Publicado' => 'Argitaratua',
            'Publicados' => 'Argitaratuak',
            'Sin publicar' => 'Argitaratu gabe',
            'Borrador' => 'Zirriborroa',
            'Borradores' => 'Zirriborroak',
            'Cancelado', 'Cancelados' => 'Bertan behera',
            'Archivado' => 'Artxibatua',
            'Archivados' => 'Artxibatuak',
            'Activo' => 'Aktiboa',
            'Activos' => 'Aktiboak',
            'Inactivo' => 'Inaktiboa',
            'Inactivos' => 'Inaktiboak',
            'Producto' => 'Produktua',
            'Evento' => 'Ekitaldia',
            'Aún no hay contenido.' => 'Oraindik ez dago edukirik.',
            'Crear contenido' => 'Sortu edukia',
            default => $label,
        });
    }

    public static function month(string $label): string
    {
        $parts = explode(' ', $label, 2);
        $month = [
            'ene'=>'urt', 'feb'=>'ots', 'mar'=>'mar', 'abr'=>'api', 'may'=>'mai', 'jun'=>'eka',
            'jul'=>'uzt', 'ago'=>'abu', 'sep'=>'ira', 'oct'=>'urr', 'nov'=>'aza', 'dic'=>'abe',
        ][$parts[0]] ?? null;
        if ($month === null) return $label;
        return WebAdminUi::text($label, isset($parts[1]) ? $parts[1] . ' ' . $month : $month);
    }

    public static function help(string $block, bool $editable = false): string
    {
        $guide = match ($block) {
            'blog' => [
                WebAdminUi::text('¿Cómo se cuentan los artículos?', 'Nola zenbatzen dira artikuluak?'),
                WebAdminUi::text('Cada artículo cuenta una vez, aunque esté en varios idiomas.', 'Artikulu bakoitza behin zenbatzen da, nahiz eta hainbat hizkuntzatan egon.'),
                WebAdminUi::text('Basta con que una versión esté publicada para que cuente como publicado.', 'Hizkuntza batean argitaratuta badago, artikulua argitaratutzat hartzen da.'),
            ],
            'calendar' => [
                WebAdminUi::text('¿Qué incluye el calendario?', 'Zer jasotzen du egutegiak?'),
                WebAdminUi::text('El total incluye los eventos publicados, los borradores, los cancelados y los archivados.', 'Guztizkoak argitaratutako, bertan behera utzitako eta artxibatutako ekitaldiak eta zirriborroak biltzen ditu.'),
                WebAdminUi::text('Si un evento se repite, toda la serie cuenta una sola vez.', 'Ekitaldi bat errepikatzen bada, sail osoa behin bakarrik zenbatzen da.'),
            ],
            'products' => [
                WebAdminUi::text('¿Qué incluye el catálogo?', 'Zer jasotzen du katalogoak?'),
                WebAdminUi::text('El total reúne los productos en todos los estados.', 'Guztizkoak egoera guztietako produktuak biltzen ditu.'),
                WebAdminUi::text('Abre el catálogo para consultar la ficha de cada producto.', 'Ireki katalogoa produktu bakoitzaren fitxa ikusteko.'),
            ],
            'inquiries' => [
                WebAdminUi::text('¿Dónde veo las solicitudes?', 'Non ikus ditzaket eskaerak?'),
                WebAdminUi::text('Aquí solo se muestra el total de solicitudes recibidas.', 'Hemen jasotako eskaeren kopurua baino ez da agertzen.'),
                WebAdminUi::text('Abre «Ver solicitudes» para leer los mensajes y consultar los datos de contacto.', 'Sakatu «Ikusi eskaerak» mezuak irakurtzeko eta harremanetarako datuak ikusteko.'),
            ],
            'schoolpress' => [
                WebAdminUi::text('¿Qué hay que revisar?', 'Zer berrikusi behar da?'),
                WebAdminUi::text('El aviso reúne los textos y los números que el equipo ha enviado a revisión.', 'Oharrak taldeak berrikusteko bidalitako testuak eta zenbakiak biltzen ditu.'),
                WebAdminUi::text('Abre el periódico para leerlos y decidir si están listos o necesitan cambios.', 'Ireki egunkaria, irakurri eta erabaki prest dauden edo aldaketak behar dituzten.'),
            ],
            'blog-recent' => [
                WebAdminUi::text('¿Qué versión del artículo veo?', 'Artikuluaren zein bertsio ikusten dut?'),
                WebAdminUi::text('El título y el estado corresponden al idioma de la última edición.', 'Izenburua eta egoera azken aldiz editatutako hizkuntzari dagozkio.'),
                WebAdminUi::text('El gráfico agrupa los artículos por el mes de su primera publicación.', 'Grafikoak lehen aldiz argitaratu ziren hilabetearen arabera biltzen ditu artikuluak.'),
            ],
            'calendar-recent' => [
                WebAdminUi::text('¿Cómo se ordenan los eventos?', 'Nola ordenatzen dira ekitaldiak?'),
                WebAdminUi::text('El primer evento es el último que se ha editado.', 'Azken aldiz editatutako ekitaldia ageri da lehenengo.'),
                WebAdminUi::text('En el calendario puedes consultar las fechas de celebración.', 'Egutegian ikus dezakezu noiz izango den ekitaldi bakoitza.'),
            ],
            'products-recent' => [
                WebAdminUi::text('¿Qué productos aparecen aquí?', 'Zein produktu agertzen dira hemen?'),
                WebAdminUi::text('Aquí aparecen los últimos productos editados con su estado actual.', 'Editatutako azken produktuak agertzen dira, bakoitza bere egoerarekin.'),
            ],
            default => [],
        };
        if ($guide === []) return '';
        if ($editable && str_ends_with($block, '-recent')) {
            $guide[] = WebAdminUi::text('Selecciona una fila para abrir el editor.', 'Hautatu lerro bat editorea irekitzeko.');
        }
        $title = array_shift($guide);
        return WebAdminContextHelp::steps($title, $guide);
    }
}
