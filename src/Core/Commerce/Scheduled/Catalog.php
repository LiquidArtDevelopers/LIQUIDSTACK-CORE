<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use App\Core\Commerce\{CommerceCatalogService,CommerceConflictException,Money,ProductLocalizationDraft,ProductEditorialStatus,ProductAvailabilityStatus};
use App\Core\Commerce\Configuration\CommerceConfigLoader;
use App\Core\Commerce\Persistence\{CommerceTableNames,PdoCommerceCatalogRepository};
use DomainException;
use PDO;

final class Catalog
{
    private CommerceCatalogService $catalog;
    private array $langs;
    private CommerceTableNames $tables;
    public function __construct(private readonly PDO $db,string $root,#[\SensitiveParameter] array $env) {
        $this->langs=require $root.'/App/config/langs.php';
        $config=(new CommerceConfigLoader())->load($root,$this->langs,$env);
        $this->tables=CommerceTableNames::fromPdo($db,$config->tablePrefix());
        $this->catalog=new CommerceCatalogService(new PdoCommerceCatalogRepository($db,$this->tables),$this->langs[0],$this->langs);
    }

    /** One read for the whole plan. Group prices and paid receipts stay independent. */
    public function titles(array $groups): array
    {
        if (!$groups) return [];
        $products=$this->tables->table('products');
        $names=$this->tables->table('product_localizations');
        $sql="SELECT p.public_id,n.locale,n.title FROM $products p
              JOIN $names n ON n.product_id=p.id
              WHERE p.sku LIKE 'scheduled-%'";
        $byProduct=[];
        foreach ($this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byProduct[$row['public_id']][$row['locale']]=$row['title'];
        }
        foreach ($groups as &$group) {
            $titles=$byProduct[$group['product_id']]??[];
            if (!empty($titles[$this->langs[0]])) {
                $group['title']=$titles[$this->langs[0]];
                $group['title_alt']=isset($this->langs[1])?($titles[$this->langs[1]]??''):'';
            }
        }
        return $groups;
    }

    private function findDraftId(string $sku): ?string
    {
        $query = $this->db->prepare('SELECT public_id FROM ' . $this->tables->table('products') . ' WHERE sku=?');
        $query->execute([$sku]);
        return $query->fetchColumn() ?: null;
    }

    /** Commerce owns catalogue identity. A private draft is not an inquiry product. */
    public function product(array $input, string $nonce): array
    {
        $id = $input['product_id'] ?? '';
        $new = $id === '';
        if ($new) {
            // Validate before asking Commerce to persist its own draft in a separate transaction.
            if (Schedule::number($input['id'] ?? 0, PHP_INT_MAX, 0) || ($input['state'] ?? '') === 'standby') {
                throw new DomainException('product');
            }
            if (!preg_match('/^[a-zA-Z0-9_-]{8,80}$/D', $nonce)) throw new DomainException('request');
            $sku = 'scheduled-' . substr(hash('sha256', $nonce), 0, 24);
            $source = ProductLocalizationDraft::source($this->langs[0], trim($input['title']), $sku);
            $alt = trim($input['title_alt'] ?? '');
            $translation = $alt !== '' && isset($this->langs[1])
                ? ProductLocalizationDraft::translated($this->langs[1], $alt, $sku) : null;
            $money = new Money((int) $input['amount'], 'EUR');
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $id = $this->findDraftId($sku);
            if (!$id) {
                try {
                    $id = $this->catalog->createProduct($source, $sku, $money, $now)->publicId();
                } catch (CommerceConflictException $e) {
                    if ($e->kind() !== CommerceConflictException::DUPLICATE || !($id = $this->findDraftId($sku))) {
                        throw new DomainException('changed');
                    }
                }
            }
        }

        $product = $this->catalog->product($id, $this->langs[0]);
        if (!$product || !preg_match('/^scheduled-[a-f0-9]{24}$/D', (string) $product->sku())
            || $product->editorialStatus() !== ProductEditorialStatus::DRAFT
            || $product->availabilityStatus() !== ProductAvailabilityStatus::AVAILABLE) throw new DomainException('product');
        $alternate = isset($this->langs[1]) ? $this->catalog->product($id, $this->langs[1]) : null;
        if ($new) {
            if ($product->title() !== $source->title() || $product->price()?->toArray() !== $money->toArray()) {
                throw new DomainException('changed');
            }
            // A prior request can have stopped between creating the draft and saving its translation.
            if ($translation && $alternate?->isFallback()) {
                try {
                    $alternate = $this->catalog->saveProductLocalization($id, $translation, $product->lockVersion(), $now);
                } catch (CommerceConflictException $e) {
                    if ($e->kind() !== CommerceConflictException::STALE) throw new DomainException('changed');
                    $alternate = $this->catalog->product($id, $this->langs[1]);
                }
            }
            if (($alternate?->isFallback() ? null : $alternate?->title()) !== $translation?->title()) {
                throw new DomainException('changed');
            }
        }
        $input['title'] = $product->title();
        $input['title_alt'] = $alternate?->title() ?? '';
        $input['product_id'] = $id;
        return $input;
    }
}
