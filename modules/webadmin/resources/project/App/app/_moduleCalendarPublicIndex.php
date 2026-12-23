<?php
declare(strict_types=1);
require __DIR__.'/_moduleCalendarPublicShell.php';
if($calendarPage->kind!=='index')throw new RuntimeException('calendar.public.page_kind_invalid');
