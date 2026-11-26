<?php
/**
 * The module's own tables: one checkout record per order, a checkout-id index and the processed
 * webhook event ids. All SQL of the module lives here.
 *
 *   PREFIX_caravelpay_order    id_order PK, request (JSON), attempt, request_merchant, checkout_id,
 *                              checkout_url, expires_at, marker, paid_amount, events (JSON), date_upd
 *   PREFIX_caravelpay_checkout checkout_id PK, id_order, merchant_id
 *   PREFIX_caravelpay_event    event_id PK, date_add
 *
 * @author    Caravel Pay
 * @license   MIT
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class CaravelPayStore
{
    /** @return bool */
    public static function install()
    {
        $prefix = _DB_PREFIX_;
        $engine = defined('_MYSQL_ENGINE_') ? _MYSQL_ENGINE_ : 'InnoDB';
        $queries = array(
            "CREATE TABLE IF NOT EXISTS `{$prefix}caravelpay_order` (
                `id_order` INT UNSIGNED NOT NULL,
                `request` TEXT NULL,
                `attempt` INT UNSIGNED NOT NULL DEFAULT 1,
                `request_merchant` VARCHAR(64) NOT NULL DEFAULT '',
                `checkout_id` VARCHAR(140) NOT NULL DEFAULT '',
                `checkout_url` VARCHAR(2048) NOT NULL DEFAULT '',
                `expires_at` VARCHAR(32) NOT NULL DEFAULT '',
                `marker` VARCHAR(200) NOT NULL DEFAULT '',
                `paid_amount` VARCHAR(20) NOT NULL DEFAULT '',
                `events` TEXT NULL,
                `date_upd` DATETIME NOT NULL,
                PRIMARY KEY (`id_order`)
            ) ENGINE={$engine} DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$prefix}caravelpay_checkout` (
                `checkout_id` VARCHAR(140) NOT NULL,
                `id_order` INT UNSIGNED NOT NULL,
                `merchant_id` VARCHAR(64) NOT NULL,
                PRIMARY KEY (`checkout_id`),
                KEY `id_order` (`id_order`)
            ) ENGINE={$engine} DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$prefix}caravelpay_event` (
                `event_id` VARCHAR(140) NOT NULL,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`event_id`)
            ) ENGINE={$engine} DEFAULT CHARSET=utf8mb4",
        );
        foreach ($queries as $sql) {
            if (!Db::getInstance()->execute($sql)) {
                return false;
            }
        }
        return true;
    }

    /** @return bool */
    public static function uninstall()
    {
        $prefix = _DB_PREFIX_;
        // The order and checkout tables stay: late webhooks for old orders still need them after a reinstall.
        return (bool) Db::getInstance()->execute("DROP TABLE IF EXISTS `{$prefix}caravelpay_event`");
    }

    /**
     * @param int $idOrder Order id.
     * @return array Record (defaults when none).
     */
    public function record($idOrder)
    {
        $row = Db::getInstance()->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'caravelpay_order` WHERE `id_order` = ' . (int) $idOrder);
        $record = array('request' => null, 'attempt' => 1, 'request_merchant' => '', 'checkout_id' => '', 'checkout_url' => '', 'expires_at' => '', 'marker' => '', 'paid_amount' => '', 'events' => array());
        if (is_array($row)) {
            $request = json_decode((string) $row['request'], true);
            $events = json_decode((string) $row['events'], true);
            $record = array(
                'request' => is_array($request) ? $request : null,
                'attempt' => max(1, (int) $row['attempt']),
                'request_merchant' => (string) $row['request_merchant'],
                'checkout_id' => (string) $row['checkout_id'],
                'checkout_url' => (string) $row['checkout_url'],
                'expires_at' => (string) $row['expires_at'],
                'marker' => (string) $row['marker'],
                'paid_amount' => (string) $row['paid_amount'],
                'events' => is_array($events) ? $events : array(),
            );
        }
        return $record;
    }

    /**
     * Insert or update fields of an order's record.
     *
     * @param int   $idOrder Order id.
     * @param array $fields  Field => value (request/events arrays are JSON-encoded).
     */
    public function save($idOrder, array $fields)
    {
        $db = Db::getInstance();
        $data = array();
        foreach ($fields as $name => $value) {
            if (in_array($name, array('request', 'events'), true)) {
                $value = $value === null ? null : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            // htmlOK = true: escape for SQL only, no strip_tags/nl2br, so JSON and text round-trip exactly.
            $data[$name] = $value === null ? null : pSQL((string) $value, true);
        }
        $data['date_upd'] = date('Y-m-d H:i:s');
        $exists = (bool) $db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . 'caravelpay_order` WHERE `id_order` = ' . (int) $idOrder);
        if ($exists) {
            $db->update('caravelpay_order', $data, '`id_order` = ' . (int) $idOrder, 0, true);
        } else {
            $data['id_order'] = (int) $idOrder;
            $db->insert('caravelpay_order', $data, true);
        }
    }

    /**
     * @param string $checkoutId Checkout id.
     * @param int    $idOrder    Order id.
     * @param string $merchantId Merchant that created it.
     */
    public function link($checkoutId, $idOrder, $merchantId)
    {
        Db::getInstance()->insert('caravelpay_checkout', array(
            'checkout_id' => pSQL($checkoutId),
            'id_order' => (int) $idOrder,
            'merchant_id' => pSQL($merchantId),
        ), false, true, Db::ON_DUPLICATE_KEY);
    }

    /**
     * @param string $checkoutId Checkout id.
     * @return array|null {id_order, merchant_id}
     */
    public function findCheckout($checkoutId)
    {
        $row = Db::getInstance()->getRow('SELECT `id_order`, `merchant_id` FROM `' . _DB_PREFIX_ . "caravelpay_checkout` WHERE `checkout_id` = '" . pSQL($checkoutId) . "'");
        return is_array($row) ? array('id_order' => (int) $row['id_order'], 'merchant_id' => (string) $row['merchant_id']) : null;
    }

    /**
     * @param int $idOrder Order id.
     * @return array<string,string> checkout id => merchant id
     */
    public function checkouts($idOrder)
    {
        $rows = Db::getInstance()->executeS('SELECT `checkout_id`, `merchant_id` FROM `' . _DB_PREFIX_ . 'caravelpay_checkout` WHERE `id_order` = ' . (int) $idOrder);
        $map = array();
        foreach (is_array($rows) ? $rows : array() as $row) {
            $map[(string) $row['checkout_id']] = (string) $row['merchant_id'];
        }
        return $map;
    }

    /**
     * A MySQL named lock per order (released at the end of the request at the latest).
     *
     * @param int $idOrder Order id.
     * @return bool
     */
    public function lock($idOrder)
    {
        return (int) Db::getInstance()->getValue("SELECT GET_LOCK('" . pSQL(self::lockName($idOrder)) . "', 0)") === 1;
    }

    /**
     * @param int $idOrder Order id.
     */
    public function unlock($idOrder)
    {
        Db::getInstance()->getValue("SELECT RELEASE_LOCK('" . pSQL(self::lockName($idOrder)) . "')");
    }

    /**
     * A 43-character lock name (always within MySQL 5.7+/8.0's 64-character GET_LOCK limit).
     *
     * @param int         $idOrder Order id.
     * @param string|null $dbName  Database name (defaults to _DB_NAME_).
     * @return string
     */
    public static function lockName($idOrder, $dbName = null)
    {
        $db = $dbName !== null ? (string) $dbName : (string) _DB_NAME_;
        return 'caravelpay_' . substr(hash('sha256', $db . ':' . (int) $idOrder), 0, 32);
    }

    /**
     * Append a line to the order's private note (shown on the order page since PrestaShop 1.7.7).
     * Written with SQL so a concurrently loaded Order object can't overwrite it.
     *
     * @param int    $idOrder Order id.
     * @param string $text    Plain text.
     */
    public function appendNote($idOrder, $text)
    {
        $db = Db::getInstance();
        $current = (string) $db->getValue('SELECT `note` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_order` = ' . (int) $idOrder);
        $line = '[' . date('Y-m-d H:i') . '] ' . trim(preg_replace('/\s+/', ' ', strip_tags((string) $text)));
        $note = trim($current . "\n" . $line);
        if (strlen($note) > 60000) {
            $note = substr($note, -60000);
        }
        $db->update('orders', array('note' => pSQL($note, true)), '`id_order` = ' . (int) $idOrder);
    }

    /**
     * @param string $eventId Event id.
     * @return bool
     */
    public function eventSeen($eventId)
    {
        return (bool) Db::getInstance()->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . "caravelpay_event` WHERE `event_id` = '" . pSQL($eventId) . "'");
    }

    /**
     * @param string $eventId Event id.
     */
    public function rememberEvent($eventId)
    {
        Db::getInstance()->insert('caravelpay_event', array('event_id' => pSQL($eventId), 'date_add' => date('Y-m-d H:i:s')), false, true, Db::INSERT_IGNORE);
    }
}
