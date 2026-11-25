<?php
/**
 * Where the hosted checkout sends the buyer back (paid or cancelled): the order confirmation
 * page, which shows the payment state and a "Pay now" button while the order is still unpaid.
 * Arriving here is not proof of payment; only a verified webhook changes the order.
 *
 * @author    Caravel Pay
 * @license   MIT
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class CaravelPayReturnModuleFrontController extends ModuleFrontController
{
    /** @var CaravelPay */
    public $module;
    public $ssl = true;

    public function postProcess()
    {
        $idOrder = (int) Tools::getValue('id_order');
        if (!$this->module->validOrderToken($idOrder, (string) Tools::getValue('t'))) {
            Tools::redirect('index.php');
        }
        $order = new Order($idOrder);
        $customer = new Customer((int) $order->id_customer);
        if (!Validate::isLoadedObject($order) || !Validate::isLoadedObject($customer)) {
            Tools::redirect('index.php');
        }
        Tools::redirect('index.php?controller=order-confirmation&id_cart=' . (int) $order->id_cart . '&id_module=' . (int) $this->module->id
            . '&id_order=' . (int) $order->id . '&key=' . urlencode((string) $customer->secure_key));
    }
}
