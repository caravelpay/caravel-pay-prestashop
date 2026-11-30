<?php
/**
 * Places the order ("Awaiting Caravel Pay payment") from the cart and sends the buyer to the hosted
 * checkout. With ?id_order=…&t=… it resumes or restarts the payment of an existing unpaid order.
 *
 * @author    Caravel Pay
 * @license   MIT
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class CaravelPayRedirectModuleFrontController extends ModuleFrontController
{
    /** @var CaravelPay */
    public $module;
    public $ssl = true;

    public function postProcess()
    {
        $idOrder = (int) Tools::getValue('id_order');
        if ($idOrder > 0) {
            if (!$this->module->validOrderToken($idOrder, (string) Tools::getValue('t'))) {
                Tools::redirect('index.php');
            }
            $this->go($idOrder);
            return;
        }
        $cart = $this->context->cart;
        if (!$this->module->active || !Validate::isLoadedObject($cart) || !$cart->id_customer || !$cart->id_address_delivery || !$cart->id_address_invoice) {
            Tools::redirect('index.php?controller=order&step=1');
        }
        $authorized = false;
        foreach (Module::getPaymentModules() as $module) {
            if ($module['name'] === $this->module->name) {
                $authorized = true;
                break;
            }
        }
        $customer = new Customer((int) $cart->id_customer);
        if (!$authorized || !Validate::isLoadedObject($customer) || !$this->module->cartIsPayable($cart) || !$this->module->service()->connection->checkoutReady()
            || ($this->module->testMode() && !$this->module->testVisible())) {
            $this->fail('start.unavailable');
            return;
        }
        $total = (float) $cart->getOrderTotal(true, Cart::BOTH);
        $this->module->validateOrder(
            (int) $cart->id,
            CaravelPayOrders::awaitingState(),
            $total,
            $this->module->displayName,
            null,
            array(),
            (int) $cart->id_currency,
            false,
            $customer->secure_key
        );
        $this->go((int) $this->module->currentOrder);
    }

    /**
     * @param int $idOrder Order id.
     */
    private function go($idOrder)
    {
        $result = $this->module->startPayment($idOrder);
        if ($result->ok()) {
            Tools::redirect($result->redirect);
        }
        $this->fail($result->error, $idOrder);
    }

    /**
     * @param string $key     Message key.
     * @param int    $idOrder Order the buyer can come back to (0 = none).
     */
    private function fail($key, $idOrder = 0)
    {
        $this->context->smarty->assign(array(
            'caravelpay_error' => $this->module->service()->messages->render($key),
            'caravelpay_order_url' => $idOrder > 0 ? $this->context->link->getModuleLink($this->module->name, 'return', array('id_order' => $idOrder, 't' => $this->module->orderToken($idOrder)), true) : '',
        ));
        $this->setTemplate('module:caravelpay/views/templates/front/error.tpl');
    }
}
