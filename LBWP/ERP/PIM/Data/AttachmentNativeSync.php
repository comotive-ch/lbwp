<?php

namespace LBWP\ERP\PIM\Data;

use LBWP\Theme\Base\Component;
use mysqli;

/**
 * Sync Attachments from PIM to multiple shops
 *
 * - runSync() — hourly: syncs the SKUs with an attachment modified in the last 60 minutes
 * - syncSince() — syncs the SKUs with an attachment modified since a date, in batches (catch-up of new destinations)
 * - Attachments are named "{sku}-{index}". For every changed SKU all its source attachments are synced (post row
 *   matched by post_name, meta diffed, file meta the source doesn't have is deleted), index 0 becomes the product's
 *   _thumbnail_id, all others its _product_image_gallery, in index order.
 *
 * @package LBWP\ERP\PIM\Data
 * @author Michael Sebel <michael@comotive.ch>
 */
class AttachmentNativeSync extends Component
{
  /**
   * Meta describing the file of an attachment: deleted in the destination if the source doesn't have it, otherwise
   * a stale _wp_attachment_metadata of an older file (same post_name) produces size urls that don't exist
   */
  const array FILE_META_KEYS = ['_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes'];
  /**
   * The source DB and destination DB(s) configuration
   */
  protected array $config = LBWP_PIM_NATIVE_DB_SYNC_SETTINGS;

  /**
   * Registers the hourly sync
   * @return void
   */
  public function init(): void
  {
    add_action('cron_hourly', [$this, 'runSync']);
  }

  /**
   * Sync recently modified attachments from PIM source to all destination shops
   * @return void
   */
  public function runSync(): void
  {
    $this->syncSince(date('Y-m-d H:i:s', strtotime('-60 minutes')));
  }

  /**
   * Keys of the configured destinations
   * @return string[]
   */
  public function getDestinationKeys(): array
  {
    return array_keys($this->config['destinations'] ?? []);
  }

  /**
   * Syncs all SKUs that have an attachment modified since the given date, optionally one batch only
   * @param string $since modified date (Y-m-d H:i:s, local time like post_modified)
   * @param string[] $destinationKeys keys of the destinations to sync to, empty for all
   * @param string $afterName only attachments with a post_name after this (cursor of the previous batch)
   * @param int $limit max number of changed attachments to read, 0 for all
   * @return array stats: attachments, skus, products, synced, cursor (last post_name read), done
   */
  public function syncSince(string $since, array $destinationKeys = [], string $afterName = '', int $limit = 0): array
  {
    $stats = ['attachments' => 0, 'skus' => 0, 'products' => 0, 'synced' => 0, 'cursor' => $afterName, 'done' => true];
    if (!is_array($this->config['source'] ?? null)) {
      return $stats;
    }

    $source = $this->connect($this->config['source']);
    if (!$source) {
      return $stats;
    }

    $srcPrefix = $this->config['source']['prefix'];
    $names = $this->getChangedAttachmentNames($source, $srcPrefix, $since, $afterName, $limit);
    $stats['attachments'] = count($names);
    $stats['done'] = $limit === 0 || count($names) < $limit;
    if (count($names) > 0) {
      $stats['cursor'] = end($names);
    }

    $bySku = $this->getSourceAttachmentsBySku($source, $srcPrefix, $this->getSkusFromNames($names));
    $stats['skus'] = count($bySku);

    foreach ($this->getDestinations($destinationKeys) as $destConfig) {
      $dest = $this->connect($destConfig);
      if (!$dest) {
        continue;
      }

      foreach ($bySku as $sku => $attachments) {
        $synced = $this->syncSku($source, $srcPrefix, $dest, $destConfig['prefix'], (string) $sku, $attachments);
        if ($synced > 0) {
          $stats['products']++;
          $stats['synced'] += $synced;
        }
      }

      $dest->close();
    }

    $source->close();
    return $stats;
  }

  /**
   * Destination configs, limited to the given keys
   * @param string[] $keys destination keys, empty for all
   * @return array destination configs
   */
  protected function getDestinations(array $keys): array
  {
    $destinations = $this->config['destinations'] ?? [];
    return count($keys) === 0 ? $destinations : array_intersect_key($destinations, array_flip($keys));
  }

  /**
   * Syncs all attachments of one SKU to a destination and links them to its product
   * @param mysqli $src source database connection
   * @param string $srcPrefix source table prefix
   * @param mysqli $dest destination database connection
   * @param string $destPrefix destination table prefix
   * @param string $sku the SKU
   * @param array $attachments source attachment rows keyed by image index, sorted
   * @return int number of synced attachments, 0 if the destination has no product with that SKU
   */
  protected function syncSku(mysqli $src, string $srcPrefix, mysqli $dest, string $destPrefix, string $sku, array $attachments): int
  {
    $productId = $this->findProductBySku($dest, $destPrefix, $sku);
    if (!$productId) {
      return 0;
    }

    $destIds = [];
    foreach ($attachments as $index => $att) {
      $destAttId = $this->syncAttachment($src, $srcPrefix, $dest, $destPrefix, $att);
      if ($destAttId) {
        $destIds[$index] = $destAttId;
      }
    }

    $this->linkProductImages($dest, $destPrefix, $productId, $destIds);
    return count($destIds);
  }

  /**
   * Sets thumbnail (index 0) and gallery (all other indexes) of a product, only writes what changed
   * @param mysqli $dest destination database connection
   * @param string $prefix destination table prefix
   * @param int $productId the product post ID
   * @param int[] $destIds destination attachment IDs keyed by image index, sorted
   * @return void
   */
  protected function linkProductImages(mysqli $dest, string $prefix, int $productId, array $destIds): void
  {
    if (count($destIds) === 0) {
      return;
    }

    if (isset($destIds[0])) {
      $this->setPostMetaIfChanged($dest, $prefix, $productId, '_thumbnail_id', (string) $destIds[0]);
      unset($destIds[0]);
    }

    $this->setPostMetaIfChanged($dest, $prefix, $productId, '_product_image_gallery', implode(',', $destIds));
  }

  /**
   * Create a native mysqli connection from config
   * @param array $cfg database config with host, user, password, dbname
   * @return mysqli|null
   */
  protected function connect(array $cfg): ?mysqli
  {
    $conn = new mysqli($cfg['host'], $cfg['user'], $cfg['password'], $cfg['dbname']);
    return $conn->connect_error ? null : $conn;
  }

  /**
   * Names of the attachments with a -N suffix modified since the given date, ordered by name
   * @param mysqli $db source database connection
   * @param string $prefix table prefix
   * @param string $since modified date
   * @param string $afterName only names after this one
   * @param int $limit max rows, 0 for all
   * @return string[] post names
   */
  protected function getChangedAttachmentNames(mysqli $db, string $prefix, string $since, string $afterName, int $limit): array
  {
    $table = $db->real_escape_string($prefix) . 'posts';
    $sql = "SELECT post_name FROM `{$table}`
            WHERE post_type = 'attachment'
              AND post_name REGEXP '-[0-9]+$'
              AND post_modified >= ?
              AND post_name > ?
            ORDER BY post_name ASC" . ($limit > 0 ? ' LIMIT ' . $limit : '');

    $stmt = $db->prepare($sql);
    $stmt->bind_param('ss', $since, $afterName);
    $stmt->execute();
    $result = $stmt->get_result();

    $names = [];
    while ($row = $result->fetch_assoc()) {
      $names[] = $row['post_name'];
    }
    $stmt->close();
    return $names;
  }

  /**
   * Unique SKUs of attachment names like "345611-0"
   * @param string[] $names attachment post names
   * @return string[] SKUs
   */
  protected function getSkusFromNames(array $names): array
  {
    $skus = [];
    foreach ($names as $name) {
      if (preg_match('/^(.+)-(\d+)$/', $name, $match)) {
        $skus[$match[1]] = true;
      }
    }

    return array_map('strval', array_keys($skus));
  }

  /**
   * All source attachments of the given SKUs, not only the changed ones (the gallery is rebuilt from all of them)
   * @param mysqli $db source database connection
   * @param string $prefix table prefix
   * @param string[] $skus the SKUs
   * @return array SKU => [index => attachment row], sorted by index
   */
  protected function getSourceAttachmentsBySku(mysqli $db, string $prefix, array $skus): array
  {
    $table = $db->real_escape_string($prefix) . 'posts';
    $stmt = $db->prepare("SELECT * FROM `{$table}` WHERE post_type = 'attachment' AND post_name LIKE ?");
    $bySku = [];

    foreach ($skus as $sku) {
      $pattern = addcslashes($sku, '\\%_') . '-%';
      $regex = '/^' . preg_quote($sku, '/') . '-(\d+)$/';
      $stmt->bind_param('s', $pattern);
      $stmt->execute();
      $result = $stmt->get_result();
      while ($row = $result->fetch_assoc()) {
        if (preg_match($regex, $row['post_name'], $match)) {
          $bySku[$sku][(int) $match[1]] = $row;
        }
      }
    }

    $stmt->close();
    foreach ($bySku as &$attachments) {
      ksort($attachments);
    }

    return $bySku;
  }

  /**
   * Find a WooCommerce product ID by SKU in a destination database
   * @param mysqli $db destination database connection
   * @param string $prefix table prefix
   * @param string $sku product SKU
   * @return int|null product post ID or null
   */
  protected function findProductBySku(mysqli $db, string $prefix, string $sku): ?int
  {
    $metaTable = $db->real_escape_string($prefix) . 'postmeta';
    $stmt = $db->prepare("SELECT post_id FROM `{$metaTable}` WHERE meta_key = '_sku' AND meta_value = ? LIMIT 1");
    $stmt->bind_param('s', $sku);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();
    $stmt->close();
    return $row ? (int) $row['post_id'] : null;
  }

  /**
   * Sync a single attachment from source to destination (insert or update post + all postmeta)
   * @param mysqli $src source database connection
   * @param string $srcPrefix source table prefix
   * @param mysqli $dest destination database connection
   * @param string $destPrefix destination table prefix
   * @param array $att source attachment post row
   * @return int|null the destination attachment post ID, or null on failure
   */
  protected function syncAttachment(mysqli $src, string $srcPrefix, mysqli $dest, string $destPrefix, array $att): ?int
  {
    $destTable = $dest->real_escape_string($destPrefix) . 'posts';
    $postName = $att['post_name'];

    $stmt = $dest->prepare("SELECT ID FROM `{$destTable}` WHERE post_name = ? AND post_type = 'attachment' LIMIT 1");
    $stmt->bind_param('s', $postName);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $columns = [];
    $values = [];
    foreach ($att as $col => $val) {
      if ($col === 'ID') {
        continue;
      }
      $columns[] = "`{$col}`";
      $values[] = $val === null ? 'NULL' : "'" . $dest->real_escape_string($val) . "'";
    }

    if ($existing) {
      $destAttId = (int) $existing['ID'];
      $setParts = [];
      for ($i = 0; $i < count($columns); $i++) {
        $setParts[] = "{$columns[$i]} = {$values[$i]}";
      }
      $dest->query("UPDATE `{$destTable}` SET " . implode(', ', $setParts) . " WHERE ID = {$destAttId}");
    } else {
      $dest->query("INSERT INTO `{$destTable}` (" . implode(', ', $columns) . ") VALUES (" . implode(', ', $values) . ")");
      $destAttId = (int) $dest->insert_id;
      if (!$destAttId) {
        return null;
      }
    }

    $this->syncAttachmentMeta($src, $srcPrefix, $dest, $destPrefix, (int) $att['ID'], $destAttId);
    return $destAttId;
  }

  /**
   * Sync the postmeta of an attachment: update changed, insert new, delete file meta the source doesn't have.
   * Other destination-only meta (e.g. _pim_attachment_id, _edit_lock) is kept.
   * @param mysqli $src source database connection
   * @param string $srcPrefix source table prefix
   * @param mysqli $dest destination database connection
   * @param string $destPrefix destination table prefix
   * @param int $srcAttId source attachment post ID
   * @param int $destAttId destination attachment post ID
   * @return void
   */
  protected function syncAttachmentMeta(mysqli $src, string $srcPrefix, mysqli $dest, string $destPrefix, int $srcAttId, int $destAttId): void
  {
    $srcMeta = $this->getSourceMeta($src, $srcPrefix, $srcAttId);
    if ($srcMeta === null) {
      return;
    }

    $destMetaTable = $dest->real_escape_string($destPrefix) . 'postmeta';
    $destMeta = $this->getDestinationMeta($dest, $destMetaTable, $destAttId);

    foreach ($srcMeta as $key => $value) {
      if (isset($destMeta[$key])) {
        if ($destMeta[$key]['meta_value'] !== $value) {
          $stmt = $dest->prepare("UPDATE `{$destMetaTable}` SET meta_value = ? WHERE meta_id = ?");
          $stmt->bind_param('si', $value, $destMeta[$key]['meta_id']);
          $stmt->execute();
          $stmt->close();
        }
        unset($destMeta[$key]);
      } else {
        $stmt = $dest->prepare("INSERT INTO `{$destMetaTable}` (post_id, meta_key, meta_value) VALUES (?, ?, ?)");
        $stmt->bind_param('iss', $destAttId, $key, $value);
        $stmt->execute();
        $stmt->close();
      }
    }

    foreach (array_intersect_key($destMeta, array_flip(self::FILE_META_KEYS)) as $orphan) {
      $dest->query("DELETE FROM `{$destMetaTable}` WHERE meta_id = " . (int) $orphan['meta_id']);
    }
  }

  /**
   * Meta of a source attachment, plus the asset key override pointing the destination to the source's files
   * @param mysqli $src source database connection
   * @param string $srcPrefix source table prefix
   * @param int $srcAttId source attachment post ID
   * @return array|null meta key => value, null on query failure
   */
  protected function getSourceMeta(mysqli $src, string $srcPrefix, int $srcAttId): ?array
  {
    $srcMetaTable = $src->real_escape_string($srcPrefix) . 'postmeta';
    $result = $src->query("SELECT meta_key, meta_value FROM `{$srcMetaTable}` WHERE post_id = {$srcAttId}");
    if (!$result) {
      return null;
    }

    $meta = [];
    while ($row = $result->fetch_assoc()) {
      $meta[$row['meta_key']] = $row['meta_value'];
    }
    $result->free();
    $meta['_asset_key_override'] = ASSET_KEY;
    return $meta;
  }

  /**
   * Meta rows of a destination attachment
   * @param mysqli $dest destination database connection
   * @param string $destMetaTable destination postmeta table
   * @param int $destAttId destination attachment post ID
   * @return array meta key => row with meta_id and meta_value
   */
  protected function getDestinationMeta(mysqli $dest, string $destMetaTable, int $destAttId): array
  {
    $meta = [];
    $result = $dest->query("SELECT meta_id, meta_key, meta_value FROM `{$destMetaTable}` WHERE post_id = {$destAttId}");
    if ($result) {
      while ($row = $result->fetch_assoc()) {
        $meta[$row['meta_key']] = $row;
      }
      $result->free();
    }

    return $meta;
  }

  /**
   * Set or update a single postmeta value in the destination database, only if it differs
   * @param mysqli $db destination database connection
   * @param string $prefix table prefix
   * @param int $postId post ID
   * @param string $key meta key
   * @param string $value meta value
   * @return void
   */
  protected function setPostMetaIfChanged(mysqli $db, string $prefix, int $postId, string $key, string $value): void
  {
    $table = $db->real_escape_string($prefix) . 'postmeta';
    $stmt = $db->prepare("SELECT meta_id, meta_value FROM `{$table}` WHERE post_id = ? AND meta_key = ? LIMIT 1");
    $stmt->bind_param('is', $postId, $key);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($existing && $existing['meta_value'] === $value) {
      return;
    }

    if ($existing) {
      $stmt = $db->prepare("UPDATE `{$table}` SET meta_value = ? WHERE meta_id = ?");
      $metaId = (int) $existing['meta_id'];
      $stmt->bind_param('si', $value, $metaId);
    } else {
      $stmt = $db->prepare("INSERT INTO `{$table}` (post_id, meta_key, meta_value) VALUES (?, ?, ?)");
      $stmt->bind_param('iss', $postId, $key, $value);
    }

    $stmt->execute();
    $stmt->close();
  }
}
