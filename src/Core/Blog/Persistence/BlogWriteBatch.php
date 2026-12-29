<?php

declare(strict_types=1);

namespace App\Core\Blog\Persistence;

use App\Core\Blog\Sitemap\Cache\BlogSitemapCacheLease;
use PDO;

/** One explicit editor submission. Only repositories wired to this same instance can join it. */
final class BlogWriteBatch
{
    private bool $active = false;
    private bool $inStep = false;
    private ?BlogSitemapCacheLease $lease = null;

    public function __construct(private readonly PDO $pdo) {}

    public function owns(PDO $connection): bool
    {
        return $this->active && $connection === $this->pdo && $connection->inTransaction();
    }

    public function step(callable $operation): mixed
    {
        if ($this->inStep || !$this->owns($this->pdo)) throw new BlogPersistenceException();
        $this->inStep = true;
        try {
            return $operation($this->pdo);
        } finally {
            $this->inStep = false;
        }
    }

    /** A publication may be the last step. Its sitemap fence still belongs to the outer commit. */
    public function retain(BlogSitemapCacheLease $lease): bool
    {
        if (!$this->active) return false;
        if ($this->lease !== null) throw new BlogPersistenceException();
        $this->lease = $lease;
        return true;
    }

    public function run(callable $operation): mixed
    {
        if ($this->active || $this->pdo->inTransaction() || !$this->pdo->beginTransaction()) {
            throw new BlogPersistenceException();
        }
        $this->active = true;
        try {
            $result = $operation($this->pdo);
            if (!$this->pdo->commit()) throw new BlogPersistenceException();
            return $result;
        } finally {
            try {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            } finally {
                $this->active = false;
                $this->lease?->release();
                $this->lease = null;
            }
        }
    }
}
