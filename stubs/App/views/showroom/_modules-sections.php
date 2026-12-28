<?php
/**
 * Átomos reutilizables y composiciones de sección.
 */

?>
<section id="showroom-button-modules">
    <?php echo controller('moduleH2Type01', 9); ?>
    <div class="showroom-buttonModules">
        <?php
        echo controller('moduleButtonType01', 0);
        echo controller('moduleButtonType02', 0);
        echo controller('moduleButtonType03', 0);
        echo controller('moduleButtonType04', 0);
        ?>
    </div>
</section>
<section>
    <?php
    echo controller('moduleH2Type02', 0);
    echo controller('moduleTable01', 0, [
        'items' => 3,
        'list_items' => 3,
    ]);
    ?>
</section>
<?php

$section01Header = controller('moduleH2Type01', 0);
$section01ButtonA = controller('moduleButtonType01', 0);
$section01ButtonD = controller('moduleButtonType01', 0);
echo controller('sect01', 0, [
    '{header-primary}' => $section01Header,
    '{a-button-secondary}' => $section01ButtonA,
    '{d-button-secondary}' => $section01ButtonD,
    'items' => 4,
]);

$section02Header = controller('moduleH2Type01', 1);
$section02ButtonA = controller('moduleButtonType02', 0);
$section02ButtonB = controller('moduleButtonType02', 0);
$section02ButtonC = controller('moduleButtonType02', 0);
echo controller('sect02', 0, [
    '{header-primary}' => $section02Header,
    '{a-button-secondary}' => $section02ButtonA,
    '{b-button-secondary}' => $section02ButtonB,
    '{c-button-secondary}' => $section02ButtonC,
    'items' => 3,
]);
?>
<section>
    <?php
    echo controller('moduleH2Type01', 3);
    echo controller('moduleTest', 0);
    ?>
</section>

<?php
echo controller('sectionEditorial01', 67, [
    'id' => 'showroom-fixtures',
    '{content}' => controller('moduleSportsFixtures01', 0, ['items' => 3]),
]);
echo controller('sectionEventAgenda01', 0, [
    'items' => 3,
    'header_level' => 2,
]);
echo controller('sectionEditorial01', 0, [
    '{content}' => controller('moduleEditorialBody01', 0),
    '{aside}' => controller('moduleContacts01', 0, ['items' => 2]),
]);
echo controller('sectionEditorial01', 24, [
    'width' => 'site',
    '{content}' => controller('moduleImageGrid01', 0, [
        'items' => 3,
        'presentation' => 'teaser',
        'link_mode' => 'destination',
    ]),
    '{after}' => controller('moduleImageGrid01', 1, ['items' => 3]),
]);
echo controller('sectionEditorial01', 66, [
    '{content}' => controller('moduleMap01', 10),
]);
echo controller('sectionEditorial01', 68, [
    '{content}' => controller('moduleEditorialTable01', 0),
]);
echo controller('sectionDocumentLibrary01', 0, [
    'groups' => [
        ['title' => 'Matrix ipsum', 'inline' => ['key' => 'sectionDocumentLibrary01_00_demo_group_a'], 'periods' => [
            ['label' => 'Trinity · Zion', 'inline' => ['key' => 'sectionDocumentLibrary01_00_demo_period_a'], 'entries' => [
                ['date' => '10/11/2026', 'inline' => ['key' => 'sectionDocumentLibrary01_00_demo_date_a'], 'documents' => [
                    ['title' => 'Matrix ipsum', 'href' => '/showroom/modules-sections/', 'inline' => ['key' => 'sectionDocumentLibrary01_00_demo_doc_a']],
                    ['title' => 'Trinity', 'href' => '/showroom/modules-sections/', 'inline' => ['key' => 'sectionDocumentLibrary01_00_demo_doc_b']],
                ]],
            ]],
        ]],
        ['title' => 'Neo', 'inline' => ['key' => 'sectionDocumentLibrary01_00_demo_group_b'], 'periods' => [
            ['label' => 'Morpheus', 'inline' => ['key' => 'sectionDocumentLibrary01_00_demo_period_b'], 'entries' => [
                ['date' => '--', 'inline' => ['key' => 'sectionDocumentLibrary01_00_demo_date_b'], 'documents' => [
                    ['title' => 'Zion', 'href' => '/showroom/modules-sections/', 'inline' => ['key' => 'sectionDocumentLibrary01_00_demo_doc_c']],
                ]],
            ]],
        ]],
    ],
]);
?>

<?php
if (isset($showroomCalendar)) {
    /**
     * Dynamic keys for update-languages.php, including the synthetic event records.
     * data-lang="sectionCalendarSlider01_86_title"
     * data-lang="sectionCalendar01_86_title"
     * data-lang="sectionCalendar01_86_intro"
     * data-lang="sectionCalendar01_86_all"
     * data-lang="moduleCalendarGrid01_86_empty"
     * data-lang="sectionCalendarEvent01_86_workshop"
     * data-lang="sectionCalendarEvent01_86_walk"
     * data-lang="sectionCalendarEvent01_86_hall"
     * data-lang="sectionCalendarEvent01_86_park"
     * data-lang="sectionCalendarEvent01_86_organizer"
     * data-lang="sectionCalendarEvent01_86_a_title"
     * data-lang="sectionCalendarEvent01_86_a_body"
     * data-lang="sectionCalendarEvent01_86_b_title"
     * data-lang="sectionCalendarEvent01_86_b_body"
     * data-lang="sectionCalendarEvent01_86_c_title"
     * data-lang="sectionCalendarEvent01_86_c_body"
     * data-lang="sectionCalendarEvent01_86_d_title"
     * data-lang="sectionCalendarEvent01_86_d_body"
     * data-lang="sectionCalendarEvent01_86_e_title"
     * data-lang="sectionCalendarEvent01_86_e_body"
     * data-lang="sectionCalendarEvent01_86_f_title"
     * data-lang="sectionCalendarEvent01_86_f_body"
     */
    $demoCalendarData = $showroomCalendar['calendar'];
    echo controller('sectionCalendarSlider01', 86, [
        'items_data' => $showroomCalendar['cards'],
        'labels' => $demoCalendarData['labels'],
        'collection' => $demoCalendarData['collection'],
    ]);
    echo controller('sectionCalendar01', 86, [
        'calendar' => $demoCalendarData,
        '{grid}' => controller('moduleCalendarGrid01', 86, ['calendar' => $demoCalendarData]),
    ]);
    echo controller('sectionCalendarEvent01', 86, [
        'event' => $showroomCalendar['event'],
        'labels' => array_replace($demoCalendarData['labels'], [
            'details' => 'sectionCalendarEvent01 · ' . $showroomCalendar['event']['title'],
        ]),
        'index_url' => $showroomCalendar['back'],
    ]);
    unset($demoCalendarData);
}
?>
