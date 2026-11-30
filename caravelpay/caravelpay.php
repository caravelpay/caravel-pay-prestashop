<?php
/**
 * Caravel Pay for PrestaShop 1.7.7+, 8.x and 9.x.
 *
 * Buyers pay by card, Apple Pay or Google Pay on the hosted Caravel Pay checkout; the store is paid
 * in USDC (or the token the buyer used) on Polygon, minus the 2% Caravel fee. Saving a payout wallet connects
 * the store (POST /v1/connect); webhooks are verified, the checkout is re-fetched with the signed API
 * and only then is the order updated.
 *
 * @author    Caravel Pay
 * @license   MIT
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/lib/caravel-connector/autoload.php';
require_once __DIR__ . '/classes/CaravelPayConfig.php';
require_once __DIR__ . '/classes/CaravelPayLogger.php';
require_once __DIR__ . '/classes/CaravelPayStore.php';
require_once __DIR__ . '/classes/CaravelPayOrders.php';
require_once __DIR__ . '/classes/CaravelPayService.php';

use CaravelPay\Connector\ConnectInput;
use CaravelPay\Connector\OrderSnapshot;
use CaravelPay\Connector\Urls;
use PrestaShop\PrestaShop\Core\Payment\PaymentOption;

class CaravelPay extends PaymentModule
{
    const VERSION = '1.2.3';

    /** @var CaravelPayService|null */
    private $service;

    public function __construct()
    {
        $this->name = 'caravelpay';
        $this->tab = 'payments_gateways';
        $this->version = self::VERSION;
        $this->author = 'Caravel Pay';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = array('min' => '1.7.7.0', 'max' => '9.99.99');
        $this->bootstrap = true;
        $this->controllers = array('redirect', 'webhook', 'return');
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        parent::__construct();
        $this->displayName = $this->l('Caravel Pay');
        $this->description = $this->l('Accept card, Apple Pay and Google Pay. Get paid in USDC on Polygon, minus the 2% Caravel fee.');
        $this->confirmUninstall = $this->l('Uninstall Caravel Pay? Orders that are still waiting for a payment will no longer be updated.');
    }

    /** @return CaravelPayService */
    public function service()
    {
        if ($this->service === null) {
            $this->service = new CaravelPayService($this);
        }
        return $this->service;
    }

    /**
     * Tests and integrators can supply a prepared service.
     *
     * @param CaravelPayService $service Service.
     */
    public function setService($service)
    {
        $this->service = $service;
    }

    // ---------------------------------------------------------------- install

    public function install()
    {
        return parent::install()
            && CaravelPayStore::install()
            && $this->installState('CARAVELPAY_OS_AWAITING', 'Awaiting Caravel Pay payment', '#4169E1')
            && $this->installState('CARAVELPAY_OS_HOLD', 'Caravel Pay: on hold', '#FF8C00')
            && $this->registerHook('paymentOptions')
            && $this->registerHook('displayPaymentReturn')
            && $this->registerHook('displayOrderDetail')
            && Configuration::updateGlobalValue('CARAVELPAY_TITLE', 'Card, Apple Pay or Google Pay');
    }

    public function uninstall()
    {
        $this->service()->connection->forget();
        foreach (array('CARAVELPAY_WALLET', 'CARAVELPAY_TITLE', 'CARAVELPAY_DESCRIPTION', 'CARAVELPAY_FEE_MODE', 'CARAVELPAY_FX_BUFFER', 'CARAVELPAY_TEST_MODE') as $key) {
            Configuration::deleteByName($key);
        }
        // Order states and order records stay: existing orders keep their history.
        return CaravelPayStore::uninstall() && parent::uninstall();
    }

    /**
     * @param string $key   Configuration key holding the state id.
     * @param string $name  State name (all languages).
     * @param string $color Colour.
     * @return bool
     */
    private function installState($key, $name, $color)
    {
        $existing = (int) Configuration::getGlobalValue($key);
        if ($existing && Validate::isLoadedObject(new OrderState($existing))) {
            return true;
        }
        $state = new OrderState();
        $state->name = array();
        foreach (Language::getLanguages(false) as $language) {
            $state->name[(int) $language['id_lang']] = $name;
        }
        $state->color = $color;
        $state->module_name = $this->name;
        $state->send_email = false;
        $state->hidden = false;
        $state->delivery = false;
        $state->logable = false;
        $state->invoice = false;
        $state->paid = false;
        $state->unremovable = true;
        if (!$state->add()) {
            return false;
        }
        return Configuration::updateGlobalValue($key, (int) $state->id);
    }

    // ---------------------------------------------------------------- settings

    public function getContent()
    {
        $output = '';
        if (Tools::isSubmit('submitCaravelPay') || Tools::isSubmit('submitCaravelPayReconnect')) {
            $output .= $this->saveSettings(Tools::isSubmit('submitCaravelPayReconnect'));
        }
        $output .= $this->renderStatus();
        if ($this->testMode()) {
            $output .= $this->displayWarning($this->l('Test mode is on: checkouts are test checkouts with no real payment, shown only to the IP addresses listed under Shop Parameters > General > Maintenance. Test orders are never marked paid. Turn it off before taking real orders.'));
        }
        return $output . $this->renderForm();
    }

    /**
     * Save the settings, then connect when needed (first save, new wallet or Reconnect).
     *
     * @param bool $reconnect Reconnect requested.
     * @return string Notice HTML.
     */
    public function saveSettings($reconnect)
    {
        $wallet = trim((string) Tools::getValue('CARAVELPAY_WALLET'));
        Configuration::updateGlobalValue('CARAVELPAY_TITLE', substr(trim(strip_tags((string) Tools::getValue('CARAVELPAY_TITLE'))), 0, 120));
        Configuration::updateGlobalValue('CARAVELPAY_DESCRIPTION', substr(trim(strip_tags((string) Tools::getValue('CARAVELPAY_DESCRIPTION'))), 0, 500));
        Configuration::updateGlobalValue('CARAVELPAY_FEE_MODE', \CaravelPay\FeeMode::normalize(Tools::getValue('CARAVELPAY_FEE_MODE')));
        // A percentage, 0 to 5, kept with at most two decimals; anything else is 0.
        Configuration::updateGlobalValue('CARAVELPAY_FX_BUFFER', (string) (\CaravelPay\Currency::bufferBps(Tools::getValue('CARAVELPAY_FX_BUFFER')) / 100));
        // Test mode (1.2.3): test checkouts, shown only to the shop's maintenance IP addresses.
        Configuration::updateGlobalValue('CARAVELPAY_TEST_MODE', (int) Tools::getValue('CARAVELPAY_TEST_MODE') === 1 ? '1' : '0');
        if ($wallet !== '' && Urls::address($wallet) === null) {
            return $this->displayError($this->l('Enter a Polygon address that starts with 0x.'));
        }
        Configuration::updateGlobalValue('CARAVELPAY_WALLET', $wallet);
        if (!CaravelPayService::apiConfigured()) {
            return $this->displayError($this->l('The CARAVELPAY_API_BASE setting must be an https:// address with no path.'));
        }
        if ($wallet === '') {
            return $this->displayConfirmation($this->l('Settings saved. Enter your payout wallet to connect.'));
        }
        $result = $this->service()->connection->afterSave($wallet, $reconnect, $this->connectInput());
        if ($result['result'] === 'failed') {
            return $this->displayError($this->l('Settings saved, but connecting to Caravel Pay failed. See the status below.'));
        }
        if ($result['result'] === 'connected') {
            return $this->displayConfirmation(!empty($result['changed'])
                ? $this->l('New payout wallet connected. New orders pay out to it; orders already started finish on the old one.')
                : $this->l('Connected to Caravel Pay.'));
        }
        return $this->displayConfirmation($this->l('Settings saved.'));
    }

    /** @return ConnectInput */
    public function connectInput()
    {
        $site = rtrim(Tools::getShopDomainSsl(true), '/') . rtrim((string) __PS_BASE_URI__, '/');
        return new ConnectInput($site, (string) Configuration::get('PS_SHOP_EMAIL'), 'prestashop', self::VERSION);
    }

    /** @return string */
    private function renderStatus()
    {
        $view = $this->service()->connection->statusView();
        $messages = $this->service()->messages;
        $this->context->smarty->assign(array(
            'caravelpay_state' => $view['state'],
            'caravelpay_label' => $messages->render($view['label']),
            'caravelpay_detail' => $messages->pair($view['detail']),
            'caravelpay_hint' => $messages->pair($view['hint']),
        ));
        return $this->display(__FILE__, 'views/templates/admin/status.tpl');
    }

    /** @return string */
    private function renderForm()
    {
        $texts = $this->caravelMessages();
        $form = array('form' => array(
            'legend' => array('title' => $this->l('Settings'), 'icon' => 'icon-cogs'),
            'description' => $this->l('Paste your Polygon wallet and save. Saving connects the store; there is no account or API key to copy.'),
            'input' => array(
                array('type' => 'text', 'name' => 'CARAVELPAY_WALLET', 'label' => $this->l('Payout wallet'), 'required' => true,
                    'desc' => $this->l('Your Polygon address, starting with 0x. Every payout is sent here. Payouts are on-chain and can\'t be reversed.')),
                array('type' => 'text', 'name' => 'CARAVELPAY_TITLE', 'label' => $this->l('Title'), 'desc' => $this->l('What buyers see at checkout.')),
                array('type' => 'textarea', 'name' => 'CARAVELPAY_DESCRIPTION', 'label' => $this->l('Description'), 'desc' => $this->l('Optional short line under the title.')),
                // HelperForm prints labels, help and option names as HTML, so these are escaped like Module::l() output.
                array('type' => 'select', 'name' => 'CARAVELPAY_FEE_MODE', 'label' => htmlspecialchars($texts['fees.setting'], ENT_COMPAT, 'UTF-8'),
                    'desc' => htmlspecialchars($texts['fees.help'], ENT_COMPAT, 'UTF-8'),
                    'options' => array('query' => $this->feeModeOptions($texts), 'id' => 'id', 'name' => 'name')),
                array('type' => 'switch', 'name' => 'CARAVELPAY_TEST_MODE', 'label' => $this->l('Test mode'), 'is_bool' => true,
                    'values' => array(array('id' => 'caravelpay_test_on', 'value' => 1, 'label' => $this->l('On')), array('id' => 'caravelpay_test_off', 'value' => 0, 'label' => $this->l('Off'))),
                    'desc' => $this->l('Create test checkouts (no real payment): the payment page shows a test panel instead of payment options, and your shop gets the same signed webhooks, marked as test. While it is on, Caravel Pay is shown only to the maintenance IP addresses (Shop Parameters > General > Maintenance), and test orders are never marked paid.')),
                array('type' => 'text', 'name' => 'CARAVELPAY_FX_BUFFER', 'label' => htmlspecialchars(\CaravelPay\Currency::bufferLabel(), ENT_COMPAT, 'UTF-8'), 'class' => 'fixed-width-sm',
                    'desc' => htmlspecialchars(\CaravelPay\Currency::bufferHelp(), ENT_COMPAT, 'UTF-8')),
            ),
            'submit' => array('title' => $this->l('Save'), 'name' => 'submitCaravelPay'),
            'buttons' => array(array('title' => $this->l('Reconnect'), 'name' => 'submitCaravelPayReconnect', 'type' => 'submit', 'icon' => 'process-icon-refresh', 'class' => 'pull-right')),
        ));
        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->identifier = $this->identifier;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->fields_value = array(
            'CARAVELPAY_WALLET' => (string) Configuration::getGlobalValue('CARAVELPAY_WALLET'),
            'CARAVELPAY_TITLE' => (string) Configuration::getGlobalValue('CARAVELPAY_TITLE'),
            'CARAVELPAY_DESCRIPTION' => (string) Configuration::getGlobalValue('CARAVELPAY_DESCRIPTION'),
            'CARAVELPAY_FEE_MODE' => $this->feeMode(),
            'CARAVELPAY_FX_BUFFER' => $this->fxBuffer(),
            'CARAVELPAY_TEST_MODE' => $this->testMode() ? 1 : 0,
        );
        return $helper->generateForm(array($form));
    }

    /**
     * Who pays the fees: "seller" (the default), "split" or "buyer".
     *
     * @return string
     */
    public function testMode()
    {
        return '1' === (string) Configuration::getGlobalValue('CARAVELPAY_TEST_MODE');
    }

    /**
     * Test mode: whether this visitor may see Caravel Pay: an IP address the shop lists for maintenance (its testers).
     *
     * @return bool
     */
    public function testVisible()
    {
        $allowed = array_filter(array_map('trim', explode(',', (string) Configuration::get('PS_MAINTENANCE_IP'))), 'strlen');
        return in_array((string) Tools::getRemoteAddr(), $allowed, true);
    }

    /**
     * Who pays the fees: "seller" (the default), "split" or "buyer".
     *
     * @return string
     */
    public function feeMode()
    {
        return \CaravelPay\FeeMode::normalize(Configuration::getGlobalValue('CARAVELPAY_FEE_MODE'));
    }

    /**
     * @param array<string,string> $texts caravelMessages().
     * @return array<int,array{id:string,name:string}> Options for the "Who pays the fees" select (names HTML-escaped).
     */
    public function feeModeOptions(array $texts)
    {
        $options = array();
        foreach (\CaravelPay\FeeMode::ALL as $mode) {
            $options[] = array('id' => $mode, 'name' => htmlspecialchars($texts['fees.option_' . $mode], ENT_COMPAT, 'UTF-8'));
        }
        return $options;
    }

    /**
     * The saved "Exchange-rate buffer": a percentage, "0" unless set.
     *
     * @return string
     */
    public function fxBuffer()
    {
        return (string) (\CaravelPay\Currency::bufferBps(Configuration::getGlobalValue('CARAVELPAY_FX_BUFFER')) / 100);
    }

    /**
     * The line buyers see when the cart is not in US dollars: the charge is in US dollars, with an estimate when a
     * rate is at hand. '' for a US dollar cart.
     *
     * @param Cart $cart Cart.
     * @return string
     */
    public function currencyNotice($cart)
    {
        try {
            $currency = new Currency((int) $cart->id_currency);
            $iso = Validate::isLoadedObject($currency) ? (string) $currency->iso_code : '';
            return \CaravelPay\Connector\CurrencyNotice::text($this->service()->connection, new CaravelPayConfig(), $iso, (float) $cart->getOrderTotal(true), $this->fxBuffer());
        } catch (\Throwable $error) {
            return '';
        }
    }

    /**
     * The line buyers see with the payment method when a fee is added at payment. '' for the default.
     *
     * @return string
     */
    public function feeNotice()
    {
        $mode = $this->feeMode();
        if ($mode === \CaravelPay\FeeMode::SELLER) {
            return '';
        }
        $texts = $this->caravelMessages();
        return $texts['fees.notice_' . $mode];
    }

    // ---------------------------------------------------------------- checkout

    /**
     * @param array $params Hook params (cart).
     * @return PaymentOption[]
     */
    public function hookPaymentOptions($params)
    {
        if (!$this->active || empty($params['cart']) || !$this->cartIsPayable($params['cart'])) {
            return array();
        }
        if (!CaravelPayService::apiConfigured() || !$this->service()->connection->checkoutReady()) {
            return array();
        }
        if ($this->testMode() && !$this->testVisible()) {
            return array();
        }
        $title = (string) Configuration::getGlobalValue('CARAVELPAY_TITLE');
        $option = new PaymentOption();
        $option->setModuleName($this->name)
            ->setCallToActionText($title !== '' ? $title : $this->l('Card, Apple Pay or Google Pay'))
            ->setAction($this->context->link->getModuleLink($this->name, 'redirect', array(), true));
        $lines = array_filter(array($this->testMode() ? $this->l('TEST MODE: no real payment.') : '', (string) Configuration::getGlobalValue('CARAVELPAY_DESCRIPTION'), $this->currencyNotice($params['cart']), $this->feeNotice()), 'strlen');
        if ($lines) {
            $option->setAdditionalInformation(implode('', array_map(function ($line) {
                return '<p>' . htmlspecialchars($line, ENT_QUOTES, 'UTF-8') . '</p>';
            }, $lines)));
        }
        return array($option);
    }

    /**
     * @param Cart $cart Cart.
     * @return bool
     */
    public function cartIsPayable($cart)
    {
        // US dollars, or a currency Caravel Pay converts to US dollars when the buyer pays.
        $currency = new Currency((int) $cart->id_currency);
        if (!Validate::isLoadedObject($currency) || !\CaravelPay\Currency::isSupported(strtoupper((string) $currency->iso_code))) {
            return false;
        }
        foreach ((array) $this->getCurrency((int) $cart->id_currency) as $allowed) {
            if (is_array($allowed) && (int) $allowed['id_currency'] === (int) $cart->id_currency) {
                return true;
            }
        }
        return false;
    }

    /**
     * Start or resume the hosted checkout for an order.
     *
     * @param int $idOrder Order id.
     * @return CaravelPay\Connector\StartResult
     */
    public function startPayment($idOrder)
    {
        $token = $this->orderToken($idOrder);
        $link = $this->context->link;
        return $this->service()->starter()->withFeeMode($this->feeMode())->withFxBuffer($this->fxBuffer())->withTestMode($this->testMode())->start(
            (int) $idOrder,
            $link->getModuleLink($this->name, 'return', array('id_order' => (int) $idOrder, 't' => $token), true),
            $link->getModuleLink($this->name, 'return', array('id_order' => (int) $idOrder, 't' => $token, 'cancel' => 1), true),
            $this->callbackUrl()
        );
    }

    /**
     * A per-order token for the return and pay-again links (keeps the customer's secure key out of URLs we send).
     *
     * @param int $idOrder Order id.
     * @return string
     */
    public function orderToken($idOrder)
    {
        return substr(hash_hmac('sha256', 'caravelpay|order|' . (int) $idOrder, _COOKIE_KEY_), 0, 32);
    }

    /**
     * @param int    $idOrder Order id.
     * @param string $token   Token from the URL.
     * @return bool
     */
    public function validOrderToken($idOrder, $token)
    {
        return is_string($token) && (int) $idOrder > 0 && hash_equals($this->orderToken($idOrder), $token);
    }

    /** @return string The webhook URL sent with each checkout. */
    public function callbackUrl()
    {
        return $this->context->link->getModuleLink($this->name, 'webhook', array(), true, (int) Configuration::get('PS_LANG_DEFAULT'));
    }

    /**
     * Every form of the webhook URL that checkouts may carry (friendly and plain URLs, every
     * language), from our own configuration, never from request headers.
     *
     * @return string[]
     */
    public function callbackUrls()
    {
        $urls = array($this->callbackUrl());
        foreach (Language::getLanguages(true) as $language) {
            $urls[] = $this->context->link->getModuleLink($this->name, 'webhook', array(), true, (int) $language['id_lang']);
        }
        $base = rtrim(Tools::getShopDomainSsl(true), '/') . rtrim((string) __PS_BASE_URI__, '/');
        $urls[] = $base . '/module/' . $this->name . '/webhook';
        $urls[] = $base . '/index.php?fc=module&module=' . $this->name . '&controller=webhook';
        foreach (Language::getLanguages(true) as $language) {
            $urls[] = $base . '/index.php?fc=module&module=' . $this->name . '&controller=webhook&id_lang=' . (int) $language['id_lang'];
        }
        return array_values(array_unique($urls));
    }

    /**
     * Order-confirmation page: what happened to the payment, and a way to pay if it is still open.
     *
     * @param array $params Hook params (order).
     * @return string
     */
    public function hookDisplayPaymentReturn($params)
    {
        $order = isset($params['order']) ? $params['order'] : null;
        if (!$this->active || !$order || $order->module !== $this->name) {
            return '';
        }
        return $this->renderOrderPanel($order, 'views/templates/hook/payment_return.tpl');
    }

    /**
     * Customer order detail page: same panel.
     *
     * @param array $params Hook params (order).
     * @return string
     */
    public function hookDisplayOrderDetail($params)
    {
        $order = isset($params['order']) ? $params['order'] : null;
        if (!$this->active || !$order || $order->module !== $this->name) {
            return '';
        }
        return $this->renderOrderPanel($order, 'views/templates/hook/payment_return.tpl');
    }

    /**
     * @param Order  $order    Order.
     * @param string $template Template.
     * @return string
     */
    private function renderOrderPanel($order, $template)
    {
        $state = $this->service()->orders->state($order);
        $this->context->smarty->assign(array(
            'caravelpay_state' => $state === OrderSnapshot::OPEN ? 'open' : ($state === OrderSnapshot::PAID ? 'paid' : ($state === OrderSnapshot::HELD ? 'held' : ($state === OrderSnapshot::CANCELLED ? 'cancelled' : 'other'))),
            'caravelpay_reference' => (string) $order->reference,
            'caravelpay_pay_url' => $state === OrderSnapshot::OPEN ? $this->context->link->getModuleLink($this->name, 'redirect', array('id_order' => (int) $order->id, 't' => $this->orderToken($order->id)), true) : '',
        ));
        return $this->display(__FILE__, $template);
    }

    // ---------------------------------------------------------------- texts

    /**
     * The connector's texts, translatable in International › Translations › Installed modules.
     * Same keys and placeholders as CaravelPay\Connector\Messages::english() (checked by the tests).
     *
     * @return array<string,string>
     */
    public function caravelMessages()
    {
        $texts = array(
            'status.not_connected' => $this->l('Not connected'),
            'status.enter_wallet' => $this->l('Enter your payout wallet and save to connect.'),
            'status.paused' => $this->l('Paused'),
            'status.paused_detail' => $this->l('New checkouts are paused: %1$s.'),
            'status.paused_no_reason' => $this->l('New checkouts are paused: no reason was given.'),
            'status.paused_hint' => $this->l('Caravel Pay is hidden at checkout. Open checkouts and payouts still finish. Email hello@caravelpay.app with your store URL if you have questions.'),
            'status.pending_review' => $this->l('Waiting for approval'),
            'status.pending_review_detail' => $this->l('Caravel Pay is reviewing this store. It stays hidden at checkout until it is approved.'),
            'status.connected' => $this->l('Connected'),
            'status.connected_detail' => $this->l('Payouts go to %1$s, minus the %2$s Caravel fee. Merchant ID %3$s.'),
            'status.connected_id' => $this->l('Merchant ID %1$s. Caravel fee: %2$s.'),
            'status.new_wallet_failed' => $this->l('The new wallet %1$s is not connected yet: %2$s. Payouts still go to the wallet above. %3$s'),
            'status.reconnect_failed' => $this->l('The last reconnect failed: %1$s. The existing connection keeps working. %2$s'),
            'status.stale' => $this->l('The status could not be refreshed just now; this is the last known status.'),
            'hint.invalid_url' => $this->l('Your store address must be a public https:// address.'),
            'hint.rate_limited' => $this->l('Too many connection attempts. Wait a few minutes, then reconnect.'),
            'hint.unreachable' => $this->l('Caravel Pay could not be reached just now. Check that your server can make outgoing HTTPS requests to api.caravelpay.app, then reconnect.'),
            'hint.credentials_rejected' => $this->l('Caravel Pay did not accept the saved credentials. Reconnect to get new ones.'),
            'hint.clock' => $this->l('Your server clock is more than 5 minutes off. Sync it with NTP, then reload this page.'),
            'hint.api_base' => $this->l('The Caravel Pay API address must be an https:// address with no path.'),
            'hint.wallet_limit' => $this->l('This payout wallet can\'t be connected right now. Use another wallet, or email hello@caravelpay.app with your store URL.'),
            'hint.wallet' => $this->l('Check the payout wallet: it must be a Polygon address you control (not a token contract), then save again.'),
            'hint.generic' => $this->l('Check the payout wallet, then reconnect. If it keeps failing, email hello@caravelpay.app with your store URL.'),
            'note.created' => $this->l('Caravel Pay checkout %1$s created. The order updates when the payment is confirmed.'),
            'note.test_created' => $this->l('TEST — test mode, no real payment. Caravel Pay test checkout %1$s created.'),
            'note.test_status' => $this->l('TEST — not paid. Caravel Pay test checkout %1$s is now "%2$s" (test mode, no real payment).'),
            'note.test_paid' => $this->l('TEST — not paid. Caravel Pay test checkout %1$s reached "paid" in test mode. No money moved: don\'t ship this order.'),
            'note.test_ignored' => $this->l('Caravel Pay: an update for test checkout %1$s was ignored because test mode is off.'),
            'start.test_mode_changed' => $this->l('This order was started in another mode (test or real). Please place a new order.'),
            'status.test_mode' => $this->l('Test mode is on: checkouts are test checkouts with no real payment, shown only to the store\'s administrators.'),
            'note.confirming' => $this->l('Caravel Pay detected a payment and is waiting for confirmation. Don\'t ship yet.'),
            'note.underpaid' => $this->l('Caravel Pay: underpaid. $%1$s of $%2$s arrived (checkout %3$s). Hold the order and contact the buyer: accept it, ask for the difference, or refund from your wallet.'),
            'note.review' => $this->l('Caravel Pay: the payment for checkout %1$s needs a manual review (for example a payment after expiry or in a token that is not credited automatically). Keep the order on hold; a follow-up webhook arrives if it is resolved.'),
            'note.expired' => $this->l('Caravel Pay checkout %1$s expired without payment.'),
            'note.expired_held' => $this->l('Caravel Pay checkout %1$s expired. The order is on hold, so it was not cancelled.'),
            'note.settled_changed' => $this->l('Caravel Pay checkout %1$s is now "%2$s". The order status was left unchanged; please review the payment.'),
            'note.paid' => $this->l('Caravel Pay payment confirmed (checkout %1$s). %2$s'),
            'note.paid_late' => $this->l('This order had been cancelled after its checkout expired; the payment arrived late and completed it.'),
            'note.double_payment' => $this->l('Caravel Pay checkout %1$s was paid, but this order was already paid. Check for a double payment. %2$s'),
            'note.paid_not_completable' => $this->l('Caravel Pay checkout %1$s was paid while the order is "%2$s". The status was left unchanged; please review. %3$s'),
            'note.total_changed' => $this->l('Caravel Pay received $%1$s, but the order total is now %2$s. The order was put on hold instead of being completed; check it before shipping. %3$s'),
            'note.payout' => $this->l('Payout: %1$s %2$s to your wallet. Transaction: %3$s'),
            'note.payout_unknown' => $this->l('Payout details are not available yet.'),
            'note.fees_split' => $this->l('Fees: the card provider\'s fee is added to the buyer\'s total.'),
            'note.fees_buyer' => $this->l('Fees: the buyer pays both fees and is charged $%1$s before the card provider\'s fee.'),
            'fees.notice_split' => $this->l('The card provider adds its fee to your total at payment. You see it before you pay.'),
            'fees.notice_buyer' => $this->l('A processing fee and the card provider\'s fee are added to your total at payment. You see them before you pay.'),
            'fees.setting' => $this->l('Who pays the fees'),
            'fees.option_seller' => $this->l('Seller pays everything (default)'),
            'fees.option_split' => $this->l('Split: buyer pays the card fee'),
            'fees.option_buyer' => $this->l('Buyer pays everything'),
            'fees.help' => $this->l('Seller pays everything: your buyer pays the order total, and the card provider\'s fee and the 2% Caravel fee come off what you receive. Split: the card provider\'s fee is added to your buyer\'s total, and you pay the 2% Caravel fee. Buyer pays everything: the 2% Caravel fee is added to your buyer\'s total too, so you receive the full order total. Card surcharges are restricted in some countries (for example on consumer cards in the EU and the UK): check your local rules before passing fees on.'),
            'start.busy' => $this->l('This order is already being prepared. Please try again in a moment.'),
            'start.cannot_pay' => $this->l('This order can no longer be paid. Please go back to checkout.'),
            'start.usd_only' => $this->l('Caravel Pay can\'t take orders in this currency. Please choose another payment method.'),
            'note.currency' => $this->l('Currency: %1$s %2$s is charged as $%3$s (1 %2$s = %4$s USD, fixed for this checkout).'),
            'start.unavailable' => $this->l('This payment method is temporarily unavailable. Please choose another one.'),
            'start.changed' => $this->l('This order changed after its payment was started. Please contact the store.'),
            'start.changed_during' => $this->l('This order changed while its payment was being prepared. Please contact the store.'),
            'start.temporarily' => $this->l('Caravel Pay is temporarily unavailable. Please try again.'),
            'start.in_progress' => $this->l('A payment for this order is already in progress. Please wait for it to finish or contact the store.'),
            'start.invalid_response' => $this->l('Caravel Pay returned an unexpected answer. Please try again.'),
            'start.limit' => $this->l('This order can\'t be paid with Caravel Pay right now. Please choose another payment method.'),
            'start.amount' => $this->l('Caravel Pay can\'t take this order amount. Please choose another payment method.'),
            'start.misconfigured' => $this->l('This payment method is not set up correctly. Please choose another one or contact the store.'),
        );
        // Module::l() HTML-escapes; notes are stored as plain text and escaped when shown.
        return array_map(function ($text) {
            return html_entity_decode((string) $text, ENT_QUOTES, 'UTF-8');
        }, $texts);
    }
}
