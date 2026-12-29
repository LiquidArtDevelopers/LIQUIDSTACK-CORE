<?php
declare(strict_types=1);
namespace App\Core\Blog\Dashboard;

use App\Core\Blog\Admin\BlogArticleThumbnails;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\WebAdmin\Dashboard\DashboardPeriod;
use App\Core\WebAdmin\Dashboard\WebAdminDashboardMediaProviderInterface;
use App\Core\WebAdmin\Media\MediaCatalogRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** Bounded entity-level projection: translations do not inflate article counts. */
final class PdoBlogDashboardProvider implements WebAdminDashboardMediaProviderInterface
{
    public const DEFINITION = ['id'=>'blog','label'=>'Artículos','path'=>'/blog','create_path'=>'/blog/posts/new',
        'create_label'=>'Crear artículo','open_label'=>'Ver artículos','empty_label'=>'Aún no hay artículos.',
        'view'=>'blog.articles.view','write'=>['blog.articles.edit','webadmin.media.view'],'thumbnails'=>true];
    public function __construct(private readonly PDO $pdo, private readonly MigrationScope $scope, private readonly bool $tombstonesEnabled = false) {}
    public function definition(): array
    {
        return self::DEFINITION;
    }
    public function snapshot(DateTimeImmutable $now, DateTimeZone $zone, ?MediaCatalogRepositoryInterface $media = null): array
    {
        $driver = (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $posts = $this->scope->quotedTable('posts', $driver);
        $locales = $this->scope->quotedTable('post_localizations', $driver);
        $active = $this->tombstonesEnabled ? ' AND NOT EXISTS(SELECT 1 FROM '.$this->scope->quotedTable('post_tombstones',$driver).' trash WHERE trash.post_localization_id=l.id)' : '';
        $aggregate = 'SELECT p.id, MAX(CASE WHEN l.status=\'published\' THEN 1 ELSE 0 END) AS live, MIN(l.published_at) AS first_published '
            . 'FROM '.$posts.' p JOIN '.$locales.' l ON l.post_id=p.id'.$active.' GROUP BY p.id';
        $totals = $this->pdo->query('SELECT COUNT(*) AS total, COALESCE(SUM(live),0) AS published FROM ('.$aggregate.') dashboard_posts')->fetch(PDO::FETCH_ASSOC);
        $total = (int)$totals['total']; $published = (int)$totals['published'];
        $months = DashboardPeriod::months($now, $zone); $columns = []; $bindings = [];
        foreach ($months as $i=>$month) {
            $columns[] = 'COALESCE(SUM(CASE WHEN first_published>=:f'.$i.' AND first_published<:t'.$i.' THEN 1 ELSE 0 END),0) AS m'.$i;
            $bindings['f'.$i] = $month['from']; $bindings['t'.$i] = $month['to'];
        }
        $statement = $this->pdo->prepare('SELECT '.implode(',',$columns).' FROM ('.$aggregate.') dashboard_activity');
        $statement->execute($bindings); $counts = $statement->fetch(PDO::FETCH_ASSOC);
        foreach ($months as $i=>&$month) $month['value'] = (int)$counts['m'.$i]; unset($month);
        $imageKey = $media === null ? '' : ',l.public_id AS localization_id';
        $rows = $this->pdo->query('SELECT p.public_id,l.locale,l.h1,l.status,l.updated_at'.$imageKey.' FROM '.$posts.' p JOIN '.$locales.' l ON l.post_id=p.id'.$active.' ORDER BY l.updated_at DESC,p.public_id,l.locale LIMIT 24')->fetchAll(PDO::FETCH_ASSOC);
        $recent = []; $seen = []; $localizations = [];
        foreach ($rows as $row) {
            if (isset($seen[$row['public_id']])) continue;
            $seen[$row['public_id']] = true;
            if ($media !== null) $localizations[] = $row['localization_id'];
            $recent[] = ['title'=>$row['h1'],'path'=>'/blog/editor?'.http_build_query(['post'=>$row['public_id'],'locale'=>$row['locale']]),
                'status'=>$row['status'],'meta'=>$row['status']==='published'?'Publicado':'Borrador'];
            if (count($recent) === 4) break;
        }
        if ($media !== null && $localizations !== []) {
            $thumbnails = (new BlogArticleThumbnails($this->pdo, $this->scope, $media))->forLocalizations($localizations);
            foreach ($localizations as $index => $id) {
                if (isset($thumbnails[$id])) $recent[$index]['thumbnail'] = $thumbnails[$id];
            }
        }
        return ['total'=>$total,'unit'=>'artículos','states'=>[
            ['label'=>'Publicados','value'=>$published,'tone'=>'blue'],['label'=>'Sin publicar','value'=>$total-$published,'tone'=>'muted']],
            'chart'=>['kind'=>'bars','label'=>'Artículos publicados en los últimos 6 meses','values'=>$months],
            'recent_label'=>'Últimos artículos editados','recent'=>$recent,
            'hint'=>'Cada artículo cuenta una vez, aunque tenga varios idiomas.'];
    }
}
