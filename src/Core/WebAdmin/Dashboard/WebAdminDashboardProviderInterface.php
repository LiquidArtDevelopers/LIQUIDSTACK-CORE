<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Dashboard;

use DateTimeImmutable;
use DateTimeZone;

/** Read-only contribution. Authorization happens before snapshot is called. */
interface WebAdminDashboardProviderInterface
{
    /** @return array{id:string,label:string,path:string,create_path:?string,view:string,write:list<string>,editor_dialog?:bool,create_label?:string,open_label?:string,empty_label?:string,thumbnails?:bool} */
    public function definition(): array;
    /** Counts represent editorial entities, never a sum of their language variants. */
    public function snapshot(DateTimeImmutable $now, DateTimeZone $zone): array;
}
