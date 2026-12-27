<?php
namespace FreePBX\modules\Smsconnector\Provider;

use PDO;
use PDOException;

final class DidwwInbox
{
    private $connector;
    private $db;

    public function __construct($connector)
    {
        $this->connector = $connector;
        // The receipt and AdaptorBase::getMessage must use the SAME transaction.
        $this->db = $connector->db;
    }

    public static function hasTransactionalTables($db, $messageTable = 'sms_messages')
    {
        $tables = ['smsconnector_didww_receipts', 'sms_messages', $messageTable];
        try {
            $stmt = $db->prepare("SELECT TABLE_NAME FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB' AND TABLE_NAME IN (?, ?, ?)");
            $stmt->execute($tables);
            return !array_diff($tables, $stmt->fetchAll(PDO::FETCH_COLUMN));
        } catch (PDOException $e) {
            return false;
        }
    }

    private function messageTable($source)
    {
        $pbx = $this->connector->FreePBX;
        if ($pbx->Modules->checkStatus('smsplus') && ($smsplus = $pbx->Smsplus->getObject())) {
            // AdaptorBase can store a blocked sender in a different SMS Plus table.
            $block = $smsplus->getDBTableSmsBlock($source);
            if (!empty($block['status'])) {
                return $block['db_table'];
            }
        }
        return 'sms_messages';
    }

    private function assignedRoute($destination)
    {
        $route = $this->connector->inboundRoute($destination);
        return !empty($route['assigned']) && $route['providerid'] === 'didww' ? $route : null;
    }

    public function receive($uuid, $destination, $source, $text)
    {
        // AdaptorBase stores emoji short names in a VARCHAR(1600), not the wire text.
        if (mb_strlen($this->connector->emoji->toShort($text), 'UTF-8') > 1600) {
            return 413;
        }
        $fingerprint = hash('sha256', json_encode([$destination, $source, $text]));
        if (!$this->storeOnce($uuid, $destination, $source, $text, $fingerprint)) {
            return 404;
        }

        // Claim notification under a write lock. Rollback makes it retryable
        // without repeating storage. A crash AFTER external emission can re-notify.
        $this->db->beginTransaction();
        try {
            $claim = $this->db->prepare('UPDATE smsconnector_didww_receipts SET notified = 1
                WHERE uuid = ? AND fingerprint = ? AND notified = 0');
            $claim->execute([$uuid, $fingerprint]);
            $stmt = $this->db->prepare('SELECT msgid, did, fingerprint FROM smsconnector_didww_receipts WHERE uuid = ?');
            $stmt->execute([$uuid]);
            $receipt = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$receipt || !$receipt['msgid']) {
                throw new \RuntimeException('Missing DIDWW storage checkpoint');
            }
            if ($receipt['fingerprint'] !== $fingerprint) {
                $this->db->rollBack();
                return 409;
            }
            if ($claim->rowCount() === 1) {
                $route = $this->assignedRoute($destination);
                if ($route === null || $route['did'] !== $receipt['did']) {
                    $this->db->rollBack();
                    return 404;
                }
                // AdaptorBase's emitter discards the AMI response. Check it before committing the claim.
                $result = $this->connector->FreePBX->astman->UserEvent('sms-inbound', [
                    'id' => $receipt['msgid'], 'to' => $route['did'], 'from' => $source, 'cnam' => '',
                    'message' => json_encode($text), 'time' => time(), 'adaptor' => 'Smsconnector',
                    'emid' => $uuid, 'threadid' => sha1($route['did'] . $source), 'didid' => $route['id'],
                ]);
                if (($result['Response'] ?? null) !== 'Success') {
                    throw new \RuntimeException('DIDWW inbound event failed');
                }
            }
            $this->db->commit();
            return 204;
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
        }
    }

    private function storeOnce($uuid, $destination, $source, $text, $fingerprint)
    {
        $this->db->beginTransaction();
        try {
            if (!self::hasTransactionalTables($this->db, $this->messageTable($source))) {
                throw new \RuntimeException('DIDWW inbound storage requires transactional tables');
            }
            $insert = $this->db->prepare('INSERT INTO smsconnector_didww_receipts (uuid, fingerprint, notified) VALUES (?, ?, 0)');
            try {
                $insert->execute([$uuid, $fingerprint]);
            } catch (PDOException $e) {
                if ($e->getCode() !== '23000') {
                    throw $e;
                }
                // A concurrent insert waits for the winner's checkpoint commit.
                // receive() still verifies the receipt and payload before acknowledging.
                return true;
            }
            $route = $this->assignedRoute($destination);
            if ($route === null) {
                return false;
            }
            $did = $route['did'];
            $id = $this->connector->getMessage($did, $source, '', $text, null, null, $uuid);
            if (!filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                throw new \RuntimeException('DIDWW inbound message not stored');
            }
            $stmt = $this->db->prepare('UPDATE smsconnector_didww_receipts SET msgid = ?, did = ? WHERE uuid = ?');
            $stmt->execute([$id, $did, $uuid]);
            $this->db->commit();
            return true;
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
        }
    }
}
