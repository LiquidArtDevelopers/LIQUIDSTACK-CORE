<?php

declare(strict_types=1);

namespace App\Core\Podcast;

use App\Core\Modules\ModuleRuntimeContext;
use App\Core\SchoolPress\SchoolPress;
use App\Core\WebAdmin\Media\MediaPickerQuery;
use App\Core\WebAdmin\Media\MediaService;
use Closure;
use DomainException;
use Throwable;

/**
 * Classroom grants are not public URLs. Each reselection creates a different cover key.
 * In independent mode only an editor with Media access may add a catalogue reference.
 */
final class CoverAlbum
{
    private const ILLUSTRATIONS = ['wave', 'mic', 'sun', 'forest', 'night', 'city'];
    private bool $hasNext = false;
    /** @var array<string,array{uuid:string,title:string}> */
    private array $images = [];

    public function __construct(
        private readonly ?Closure $media,
        ModuleRuntimeContext $context,
        EpisodeStore $store,
        array $actor,
        int $page = 1,
        ?string $requested = null,
        bool $fileOnly = false
    ) {
        if (!$media) return;
        $public = $actor['role'] === 'public';
        $used = $store->referencedCovers($public);
        if ($public && !$used) return;
        try {
            if ($actor['school']) {
                // A public projection cannot be used to enumerate the classroom album.
                $photos = $actor['photos'] ?? SchoolPress::selectedPhotos($context, $media);
                foreach ($photos as $photo) {
                    $grant = $photo['grantId'] ?? '';
                    $key = $photo['key'] ?? '';
                    if (!is_string($grant) || !preg_match('/\A[0-9a-f]{32}\z/', $grant)
                        || !is_string($key) || !preg_match('/\Amedia:[0-9a-f-]{36}\z/', $key)) continue;
                    $handle = 'school:' . hash('sha256', $key . ':' . $grant);
                    if ($public && !in_array($handle, $used, true)) continue;
                    $this->images[$handle] = ['uuid'=>substr($key, 6), 'title'=>(string) ($photo['title'] ?? $photo['alt'] ?? '')];
                }
                return;
            }
            if (!$public && !($actor['media'] ?? false)) return;
            $uuids = [];
            // A selection may come from any page. Revalidate it with the Media catalogue.
            if (!$public && $requested !== null) $used[] = $requested;
            foreach (array_unique($used) as $id) {
                if (preg_match('/\Amedia:[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $id)) {
                    $uuids[] = substr($id, 6);
                }
            }
            if (!$uuids && $public) return;
            /** @var MediaService $catalog */
            $catalog = $media();
            if (!$public && !$fileOnly) {
                $selection = $catalog->picker(new MediaPickerQuery(page:$page));
                $this->hasNext = $selection->hasNext();
                foreach ($selection->items() as $item) {
                    $this->images['media:' . $item->publicId()] = [
                        'uuid'=>$item->publicId(), 'title'=>$item->label(),
                    ];
                }
            }
            foreach (array_chunk($uuids, 100) as $ids) {
                foreach ($catalog->catalogAssets($ids) as $id=>$asset) {
                    $this->images['media:' . $id] = ['uuid'=>$id, 'title'=>$asset->label()];
                }
            }
        } catch (Throwable) {
            // Missing Media or album temporarily unavailable. Never substitute unapproved photos.
            $this->images = [];
            $this->hasNext = false;
        }
    }

    public function hasNext(): bool
    {
        return $this->hasNext;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_merge(array_keys($this->images), self::ILLUSTRATIONS);
    }

    /** @return array<string,string> */
    public function titles(): array
    {
        return array_map(static fn(array $image): string => $image['title'], $this->images);
    }

    public function image(string $key): string
    {
        $uuid = $this->images[$key]['uuid'] ?? null;
        if (!$uuid || !$this->media) throw new DomainException('missing', 404);
        $catalog = ($this->media)();
        $asset = $catalog->catalogAsset($uuid);
        $payload = $asset ? $catalog->file($uuid, $asset->thumbnailWidth()) : null;
        if (!$payload) throw new DomainException('missing', 404);
        return $payload->contents();
    }
}
