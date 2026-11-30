<?php
/**
 * Wires the connector for PrestaShop: storage, API (through the bundled SDK), orders and texts.
 *
 * @author    Caravel Pay
 * @license   MIT
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

use CaravelPay\Connector\Api;
use CaravelPay\Connector\CheckoutStarter;
use CaravelPay\Connector\Connection;
use CaravelPay\Connector\EventLog;
use CaravelPay\Connector\Messages;
use CaravelPay\Connector\SdkApi;
use CaravelPay\Connector\Urls;
use CaravelPay\Connector\WebhookProcessor;

class CaravelPayService implements EventLog
{
    /** @var Connection */
    public $connection;
    /** @var CaravelPayOrders */
    public $orders;
    /** @var Messages */
    public $messages;
    /** @var CaravelPayStore */
    public $store;
    /** @var CaravelPay */
    private $module;

    /**
     * @param CaravelPay           $module Module.
     * @param Api|null             $api    API (tests inject a fake).
     * @param CaravelPayStore|null $store  Tables (tests inject an in-memory one).
     * @param callable|null        $clock  Clock (tests).
     */
    public function __construct($module, ?Api $api = null, $store = null, $clock = null)
    {
        $this->module = $module;
        $this->store = $store ?: new CaravelPayStore();
        $api = $api ?: new SdkApi(array(
            'api_base' => Urls::configuredApiBase(),
            'user_agent' => 'CaravelPay-PrestaShop/' . $module->version,
        ));
        $this->connection = new Connection(new CaravelPayConfig(), $api, new CaravelPayLogger(), $clock);
        $this->messages = new Messages($module->caravelMessages());
        $this->orders = new CaravelPayOrders($this->store, $module->name, $module->displayName);
    }

    /** @return WebhookProcessor */
    public function processor()
    {
        return (new WebhookProcessor($this->connection, $this->orders, $this, $this->messages, $this->module->callbackUrls()))->withTestMode($this->module->testMode());
    }

    /** @return CheckoutStarter */
    public function starter()
    {
        return new CheckoutStarter($this->connection, $this->orders, $this->messages);
    }

    /** @return bool True when the API address is usable. */
    public static function apiConfigured()
    {
        return Urls::configuredApiBase() !== '';
    }

    public function seen($eventId)
    {
        return $this->store->eventSeen($eventId);
    }

    public function remember($eventId)
    {
        $this->store->rememberEvent($eventId);
    }
}
