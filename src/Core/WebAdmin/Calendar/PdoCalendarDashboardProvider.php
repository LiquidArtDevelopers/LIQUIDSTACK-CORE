<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar;

use App\Core\WebAdmin\Dashboard\WebAdminDashboardMediaProviderInterface;
use App\Core\WebAdmin\Media\MediaCatalogRepositoryInterface;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class PdoCalendarDashboardProvider implements WebAdminDashboardMediaProviderInterface
{
    public function __construct(private readonly PDO $pdo, private readonly WebAdminTableNames $tables) {}
    public function definition(): array
    {
        return ['id'=>'calendar','label'=>'Calendario','path'=>'/calendar','create_path'=>'/calendar/events/new',
            'create_label'=>'Crear evento','open_label'=>'Ver calendario','empty_label'=>'Aún no hay eventos.',
            'view'=>'webadmin.calendar.view','write'=>['webadmin.calendar.manage'],'thumbnails'=>true];
    }
    public function snapshot(DateTimeImmutable $now, DateTimeZone $zone, ?MediaCatalogRepositoryInterface $media = null): array
    {
        $events = $this->tables->table('calendar_events');
        $locales = $this->tables->table('calendar_locales');
        $rows = $this->pdo->query('SELECT status,COUNT(*) AS total FROM '.$events.' GROUP BY status')->fetchAll(PDO::FETCH_ASSOC);
        $counts = array_fill_keys(['published','draft','cancelled','archived'],0);
        foreach ($rows as $row) if (array_key_exists($row['status'],$counts)) $counts[$row['status']] = (int)$row['total'];
        $states = [];
        foreach (['published'=>['Publicados','blue'],'draft'=>['Borradores','muted'],'cancelled'=>['Cancelados','amber'],'archived'=>['Archivados','slate']] as $key=>$display)
            $states[] = ['label'=>$display[0],'value'=>$counts[$key],'tone'=>$display[1]];
        $imageKey = $media === null ? '' : ',e.featured_media_id';
        $rows = $this->pdo->query('SELECT e.public_id,l.title,e.status,e.updated_at'.$imageKey.' FROM '.$events.' e JOIN '.$locales.' l ON l.event_public_id=e.public_id ORDER BY e.updated_at DESC,e.public_id,l.locale LIMIT 24')->fetchAll(PDO::FETCH_ASSOC);
        $recent = []; $seen = []; $images = [];
        foreach ($rows as $row) {
            if (isset($seen[$row['public_id']])) continue;
            $seen[$row['public_id']] = true;
            if (isset($row['featured_media_id'])) $images[count($recent)] = $row['featured_media_id'];
            $recent[] = ['title'=>$row['title'],'status'=>$row['status'],'path'=>'/calendar/events/edit?'.http_build_query(['id'=>$row['public_id']]),
                'meta'=>['published'=>'Publicado','draft'=>'Borrador','cancelled'=>'Cancelado','archived'=>'Archivado'][$row['status']]??'Evento'];
            if (count($recent) === 4) break;
        }
        if ($media !== null && $images !== []) {
            $thumbnails = [];
            foreach ($media->catalogAssetsByPublicIds(array_values(array_unique($images))) as $asset) {
                $thumbnails[$asset->publicId()] = ['asset'=>$asset->publicId(), 'width'=>$asset->thumbnailWidth()];
            }
            foreach ($images as $index => $id) {
                if (isset($thumbnails[$id])) $recent[$index]['thumbnail'] = $thumbnails[$id];
            }
        }
        return ['total'=>array_sum($counts),'unit'=>'eventos','states'=>$states,
            'chart'=>['kind'=>'donut','label'=>'Estado de los eventos','values'=>$states],
            'recent_label'=>'Últimos eventos editados','recent'=>$recent,
            'hint'=>'Cada serie recurrente cuenta como un evento.'];
    }
}
