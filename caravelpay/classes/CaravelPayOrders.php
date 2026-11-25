<?php
/**
 * PrestaShop orders for the connector: finding, locking, reading and updating an order, and the
 * per-order checkout record used when a payment starts.
 *
 * | Checkout status              | PrestaShop order state                                      |
 * |------------------------------|-------------------------------------------------------------|
 * | awaiting_payment, confirming | Awaiting Caravel Pay payment (unchanged)                    |
 * | paid                         | Payment accepted, payment recorded with the payout tx hash  |
 * | underpaid, review            | Caravel Pay: on hold, private note                          |
 * | expired                      | Canceled (a late paid still moves it to Payment accepted)   |
 *
 * @author    Caravel Pay
 * @license   MIT
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

use CaravelPay\Connector\Checkout;
use CaravelPay\Connector\CheckoutOrders;
use CaravelPay\Connector\Decision;
use CaravelPay\Connector\Money;
use CaravelPay\Connector\OrderAdapter;
use CaravelPay\Connector\OrderSnapshot;
use CaravelPay\Connector\StartSnapshot;

class CaravelPayOrders implements OrderAdapter, CheckoutOrders
{
    /** @var CaravelPayStore */
    private $store;
    /** @var string */
    private $moduleName;
    /** @var string */
    private $displayName;

    /**
     * @param CaravelPayStore $store       Tables.
     * @param string          $moduleName  Module name stored on orders.
     * @param string          $displayName Payment name on order payments.
     */
    public function __construct($store, $moduleName, $displayName)
    {
        $this->store = $store;
        $this->moduleName = $moduleName;
        $this->displayName = $displayName;
    }

    /** @return int */
    public static function awaitingState()
    {
        return (int) Configuration::getGlobalValue('CARAVELPAY_OS_AWAITING');
    }

    /** @return int */
    public static function holdState()
    {
        return (int) Configuration::getGlobalValue('CARAVELPAY_OS_HOLD');
    }

    /**
     * @param int $idOrder Order id.
     * @return Order|null
     */
    private function load($idOrder)
    {
        $order = new Order((int) $idOrder);
        return Validate::isLoadedObject($order) ? $order : null;
    }

    // ---------------------------------------------------------------- webhooks

    public function locate($checkoutId, $fetch)
    {
        $found = $this->store->findCheckout($checkoutId);
        return $found ? $found['id_order'] : null;
    }

    public function checkoutMerchant($ref, $checkoutId, $signer)
    {
        $found = $this->store->findCheckout($checkoutId);
        return $found && $found['id_order'] === (int) $ref ? $found['merchant_id'] : '';
    }

    public function lock($ref)
    {
        return $this->store->lock((int) $ref) ? array('id_order' => (int) $ref) : null;
    }

    public function unlock($lease)
    {
        if (is_array($lease) && isset($lease['id_order'])) {
            $this->store->unlock($lease['id_order']);
        }
    }

    public function owns($lease)
    {
        return is_array($lease);
    }

    public function snapshot($ref, Checkout $checkout)
    {
        $order = $this->load($ref);
        if ($order === null) {
            return null;
        }
        $record = $this->store->record($order->id);
        $checkouts = $this->store->checkouts($order->id);
        return OrderSnapshot::of(array(
            'ours' => $order->module === $this->moduleName && isset($checkouts[$checkout->id()]),
            'expectedAmount' => is_array($record['request']) && isset($record['request']['amount']) ? (string) $record['request']['amount'] : null,
            // The currency of that request (US dollars for requests saved before 1.2.0).
            'expectedCurrency' => is_array($record['request']) && isset($record['request']['currency']) ? (string) $record['request']['currency'] : 'USD',
            'currentCheckoutId' => $record['checkout_id'],
            'marker' => $record['marker'],
            'state' => $this->state($order),
            'stateLabel' => $this->stateName($order),
            'total' => Money::usd((float) $order->total_paid),
            'currency' => $this->currencyIso($order),
            'paidAmount' => $record['paid_amount'],
            'transactionId' => $this->transactionId($order),
        ));
    }

    /**
     * @param Order $order Order.
     * @return string OrderSnapshot state.
     */
    public function state($order)
    {
        $state = (int) $order->getCurrentState();
        if ($order->hasBeenPaid()) {
            return OrderSnapshot::PAID;
        }
        if ($state === self::awaitingState() || $state === (int) Configuration::get('PS_OS_ERROR')) {
            return OrderSnapshot::OPEN;
        }
        if ($state === self::holdState()) {
            return OrderSnapshot::HELD;
        }
        if ($state === (int) Configuration::get('PS_OS_CANCELED')) {
            return OrderSnapshot::CANCELLED;
        }
        return OrderSnapshot::OTHER;
    }

    public function apply($ref, Decision $decision, Checkout $checkout)
    {
        $order = $this->load($ref);
        if ($order === null) {
            return false;
        }
        $fields = array();
        if ($decision->marker !== null) {
            $fields['marker'] = $decision->marker;
        }
        if ($decision->paidAmount !== null) {
            $fields['paid_amount'] = $decision->paidAmount;
        }
        if ($fields) {
            $this->store->save($order->id, $fields);
        }
        switch ($decision->action) {
            case Decision::COMPLETE:
                // Record the payment with the payout transaction, then move to Payment accepted.
                $order->addOrderPayment(Money::usd((float) $order->total_paid), $this->displayName, $decision->txHash);
                $this->changeState($order, (int) Configuration::get('PS_OS_PAYMENT'));
                $order = $this->load($ref);
                if ($order === null || !$order->hasBeenPaid()) {
                    return false;
                }
                $this->store->appendNote($order->id, $decision->note);
                if ($decision->followUpNote !== '') {
                    $this->store->appendNote($order->id, $decision->followUpNote);
                }
                return true;
            case Decision::HOLD:
                if ((int) $order->getCurrentState() !== self::holdState()) {
                    $this->changeState($order, self::holdState());
                }
                $this->store->appendNote($order->id, $decision->note);
                return true;
            case Decision::CANCEL:
                $this->changeState($order, (int) Configuration::get('PS_OS_CANCELED'));
                $this->store->appendNote($order->id, $decision->note);
                return true;
            case Decision::NOTE:
                $this->store->appendNote($order->id, $decision->note);
                return true;
            default:
                return true;
        }
    }

    /**
     * @param Order $order Order.
     * @param int   $state New state id.
     */
    private function changeState($order, $state)
    {
        $history = new OrderHistory();
        $history->id_order = (int) $order->id;
        $history->id_employee = 0;
        $history->changeIdOrderState((int) $state, $order, true);
        $history->addWithemail(true);
    }

    public function recordEvent($ref, $eventId, $type)
    {
        $record = $this->store->record((int) $ref);
        $events = $record['events'];
        $events[$eventId] = array('type' => $type, 'at' => gmdate('Y-m-d\TH:i:s\Z'));
        $this->store->save((int) $ref, array('events' => array_slice($events, -20, null, true)));
    }

    // ---------------------------------------------------------------- starting a payment

    public function startSnapshot($ref)
    {
        $order = $this->load($ref);
        if ($order === null) {
            return null;
        }
        $record = $this->store->record($order->id);
        $checkouts = $this->store->checkouts($order->id);
        $customer = new Customer((int) $order->id_customer);
        return StartSnapshot::of(array(
            'payable' => $order->module === $this->moduleName && $this->state($order) === OrderSnapshot::OPEN,
            'amount' => Money::usd((float) $order->total_paid),
            'currency' => $this->currencyIso($order),
            'email' => Validate::isLoadedObject($customer) ? (string) $customer->email : '',
            'request' => $record['request'],
            'attempt' => $record['attempt'],
            'requestMerchant' => $record['request_merchant'],
            'currentCheckoutId' => $record['checkout_id'],
            'currentMerchant' => isset($checkouts[$record['checkout_id']]) ? $checkouts[$record['checkout_id']] : '',
            'url' => $record['checkout_url'],
            'expiresAt' => $record['expires_at'],
        ));
    }

    public function saveRequest($ref, array $body, $attempt, $merchantId)
    {
        $this->store->save((int) $ref, array('request' => $body, 'attempt' => (int) $attempt, 'request_merchant' => $merchantId));
    }

    public function dropRequest($ref, array $body)
    {
        $record = $this->store->record((int) $ref);
        if ($record['checkout_id'] === '' && $record['request'] === $body) {
            $this->store->save((int) $ref, array('request' => null));
        }
    }

    public function linkCheckout($ref, Checkout $checkout, $merchantId, $isNew, $note)
    {
        $this->store->link($checkout->id(), (int) $ref, $merchantId);
        $fields = array('checkout_id' => $checkout->id(), 'checkout_url' => $checkout->checkoutUrl(), 'expires_at' => $checkout->expiresAt());
        if ($isNew) {
            $fields['marker'] = '';
        }
        $this->store->save((int) $ref, $fields);
        if ($note !== '') {
            $this->store->appendNote((int) $ref, $note);
        }
    }

    public function reference($ref, $attempt)
    {
        $order = $this->load($ref);
        $random = $order !== null ? preg_replace('/[^A-Za-z0-9]/', '', (string) $order->reference) : '';
        $reference = (int) $ref . ($random !== '' ? '-' . $random : '');
        return $attempt > 1 ? $reference . '-' . (int) $attempt : $reference;
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param Order $order Order.
     * @return string
     */
    private function currencyIso($order)
    {
        $currency = new Currency((int) $order->id_currency);
        return Validate::isLoadedObject($currency) ? strtoupper((string) $currency->iso_code) : '';
    }

    /**
     * @param Order $order Order.
     * @return string
     */
    private function stateName($order)
    {
        $state = new OrderState((int) $order->getCurrentState(), (int) Configuration::get('PS_LANG_DEFAULT'));
        return Validate::isLoadedObject($state) ? (string) $state->name : '';
    }

    /**
     * @param Order $order Order.
     * @return string
     */
    private function transactionId($order)
    {
        foreach ($order->getOrderPaymentCollection() as $payment) {
            if (is_string($payment->transaction_id) && $payment->transaction_id !== '') {
                return $payment->transaction_id;
            }
        }
        return '';
    }
}
