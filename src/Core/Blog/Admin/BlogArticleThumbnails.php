<?php

declare(strict_types=1);

namespace App\Core\Blog\Admin;

use App\Core\Blog\BlogInput;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\WebAdmin\Media\MediaCatalogRepositoryInterface;
use InvalidArgumentException;
use PDO;

/** Private, bounded cover lookup shared by the article list and dashboard. Call only with media.view. */
final class BlogArticleThumbnails
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly MigrationScope $scope,
        private readonly MediaCatalogRepositoryInterface $media
    ) {
        if ($scope->moduleId() !== 'blog') {
            throw new InvalidArgumentException('Invalid Blog scope.');
        }
    }

    /**
     * @param list<string> $ids
     * @return array<string,array{asset:string,width:int}>
     */
    public function forLocalizations(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        if (!array_is_list($ids) || count($ids) > MediaCatalogRepositoryInterface::MAX_LOOKUP_ITEMS) {
            throw new InvalidArgumentException('Invalid Blog thumbnail selection.');
        }
        $ids = array_values(array_unique(array_map([BlogInput::class, 'publicId'], $ids)));
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $localizations = $this->scope->quotedTable('post_localizations', $driver);
        $documents = $this->scope->quotedTable('content_docs', $driver);
        $references = $this->scope->quotedTable('content_media', $driver);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        // A cover takes precedence. Without one, use a stable image from the
        // current document, without loading body JSON, revisions or posters.
        $query = $this->pdo->prepare(
            "SELECT l.public_id, (
                 SELECT m.media_asset_public_id FROM $references m
                 WHERE m.document_id = d.id AND m.role IN ('cover', 'image')
                 ORDER BY CASE WHEN m.role = 'cover' THEN 0 ELSE 1 END, m.created_at, m.block_public_id LIMIT 1
             ) AS asset FROM $localizations l JOIN $documents d ON d.localization_id = l.id
             WHERE l.public_id IN ($placeholders)"
        );
        $query->execute($ids);
        $covers = array_filter($query->fetchAll(PDO::FETCH_KEY_PAIR));
        if (!$covers) {
            return [];
        }

        $available = [];
        foreach ($this->media->catalogAssetsByPublicIds(array_values(array_unique($covers))) as $asset) {
            $available[$asset->publicId()] = ['asset' => $asset->publicId(), 'width' => $asset->thumbnailWidth()];
        }
        $result = [];
        foreach ($covers as $id => $assetId) {
            if (isset($available[$assetId])) {
                $result[$id] = $available[$assetId];
            }
        }
        return $result;
    }
}
