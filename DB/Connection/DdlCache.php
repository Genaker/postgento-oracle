<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Connection;

use Magento\Framework\Cache\FrontendInterface;
use Magento\Framework\Serialize\SerializerInterface;

/**
 * Remembers the descriptions of tables, for the request and in the cache of Magento
 */
class DdlCache
{
    public const TAG = 'DB_PDO_OCI_DDL';

    private array $data = [];
    private bool $isAllowed = true;
    private ?FrontendInterface $cache = null;

    public function __construct(private readonly SerializerInterface $serializer)
    {
    }

    /**
     * Set the cache that outlives the request
     */
    public function setCache(FrontendInterface $cache): void
    {
        $this->cache = $cache;
    }

    /**
     * Switch the cache on or off
     */
    public function allow(bool $isAllowed): void
    {
        $this->isAllowed = $isAllowed;
    }

    /**
     * Load a description, false if there is none
     */
    public function load(string $table, int $type): mixed
    {
        if (!$this->isAllowed) {
            return false;
        }
        if (!isset($this->data[$table][$type]) && $this->cache) {
            $saved = $this->cache->load($this->id($table, $type));
            if ($saved !== false) {
                $this->data[$table][$type] = $this->serializer->unserialize($saved);
            }
        }
        return $this->data[$table][$type] ?? false;
    }

    /**
     * Save a description
     */
    public function save(string $table, int $type, mixed $data): void
    {
        if (!$this->isAllowed) {
            return;
        }
        $this->data[$table][$type] = $data;
        $this->cache?->save($this->serializer->serialize($data), $this->id($table, $type), [self::TAG]);
    }

    /**
     * Forget one table, or all of them
     */
    public function reset(?string $table, array $types): void
    {
        if ($table === null) {
            $this->data = [];
            $this->cache?->clean(\Zend_Cache::CLEANING_MODE_MATCHING_TAG, [self::TAG]);
            return;
        }
        unset($this->data[$table]);
        foreach ($types as $type) {
            $this->cache?->remove($this->id($table, $type));
        }
    }

    /**
     * Get the id in the cache
     */
    private function id(string $table, int $type): string
    {
        return self::TAG . '_' . $table . '_' . $type;
    }
}
