<?php

/*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once _PS_MODULE_DIR_ . '/ngenius/vendor/autoload.php';

use NGenius\Command;
use NGenius\Config\Config;
use NGenius\Logger;
use Ngenius\NgeniusCommon\Formatter\ValueFormatter;
use NGenius\Traits\SessionAwareTrait;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

class Ngenius extends PaymentModule
{
    use SessionAwareTrait;

    // Configuration constants to replace magic strings
    private const CONFIG_KEYS = [
        'DISPLAY_NAME',
        'ENVIRONMENT',
        'PAYMENT_ACTION',
        'UAT_API_URL',
        'LIVE_API_URL',
        'OUTLET_REFERENCE_ID',
        'API_KEY',
        'HTTP_VERSION',
        'DEBUG',
        'AFT_ENABLED',
        'AFT_PURPOSE_FALLBACK',
        'AFT_PAYFAC_NAME',
        'DEBUG_CRON',
        'NING_CRON_SCHEDULE',
        'CURRENCY_OUTLETID'
    ];

    private const EMAIL_TEMPLATE_ORDER_CONF = 'order_conf';
    private const FLASH_MESSAGE_SUCCESS = 'success';
    private const FLASH_MESSAGE_ERROR = 'error';

    private Config $moduleConfig;

    /**
     * Internal request-scoped guard to allow module-triggered
     * order status updates without being blocked by the validation hook.
     */
    private bool $allowInternalStatusUpdate = false;

    /**
     * @throws Exception
     */
    public function __construct()
    {
        $this->moduleConfig  = new Config();
        $this->name          = 'ngenius';
        $this->tab           = 'payments_gateways';
        $this->version       = '1.4.0';
        $this->author        = 'Network International';
        $this->need_instance = 1;
        $this->bootstrap     = true;

        parent::__construct();

        $this->displayName = $this->l($this->moduleConfig->getModuleDisplayName());
        $this->description = $this->l($this->moduleConfig->getModuleDescription());
        $this->confirmUninstall = $this->l('Are you sure you want to uninstall the module?');

        $this->ps_versions_compliancy = array('min' => '1.7', 'max' => _PS_VERSION_);
    }

    /**
     * Don't forget to create update methods if needed:
     * http://doc.prestashop.com/display/PS16/Enabling+the+Auto-Update
     */
    public function install(): bool
    {
        if (!extension_loaded('curl')) {
            $this->_errors[] = $this->l('You have to enable the cURL extension on your server to install this module');
            return false;
        }

        include_once(dirname(__FILE__) . '/sql/install.php');

        // Always apply incremental column migrations so that re-installs on
        // an existing table (uninstall does not DROP tables) also receive the
        // new columns.
        include_once(dirname(__FILE__) . '/upgrade/upgrade-1.4.0.php');
        upgrade_module_1_4_0($this);

        Configuration::updateValue('DISPLAY_NAME', $this->moduleConfig->getModuleDisplayName());
        Configuration::updateValue('DEBUG', '0');
        Configuration::updateValue('AFT_ENABLED', '0');
        Configuration::updateValue('AFT_PURPOSE_FALLBACK', '');
        Configuration::updateValue('AFT_PAYFAC_NAME', '');

        return parent::install() &&
               $this->registerAllHooks() &&
               $this->createOrderState() &&
               $this->addNGeniusCronToken();
    }

    private function registerAllHooks(): bool
    {
        $hooks = [
            'displayHeader',
            'displayBackOfficeHeader',
            'paymentOptions',
            'actionOrderStatusUpdate',
            'displayBackOfficeOrderActions',
            'displayAdminOrder',
            'actionEmailSendBefore'
        ];

        foreach ($hooks as $hook) {
            if (!$this->registerHook($hook)) {
                return false;
            }
        }
        return true;
    }

    public function uninstall(): bool
    {
        include_once(dirname(__FILE__) . '/sql/uninstall.php');
        $this->deleteTab();
        $this->deleteNGeniusConfigurations();
        return parent::uninstall();
    }

    public function hookActionEmailSendBefore(array $params): bool
    {
        $command = new Command();

        if ($params['template'] !== self::EMAIL_TEMPLATE_ORDER_CONF) {
            return true;
        }

        $order = Order::getByCartId($params['cart']);
        $orderId = $order->id;
        $orderConfirmationData = $command->getNgeniusOrderEmailContent($orderId);

        if ($orderConfirmationData) {
            return true;
        }

        $templateVars = $params['templateVars'] ?? '';
        $mailData = [
            'id_order' => (int)$orderId,
            'data' => serialize($templateVars),
        ];
        $command->addNgeniusOrderEmailContent($mailData);
        return false;
    }

    public function getContent(): string
    {
        $output = '';

        if (Tools::isSubmit('submit' . $this->name)) {
            $configValues = $this->extractConfigurationValues();
            $validationResult = $this->validateConfigurationValues($configValues);

            if ($validationResult['isValid']) {
                $this->saveConfigurationValues($configValues);
                $output .= $this->displayConfirmation($this->l('Settings updated'));
            } else {
                $output .= $this->displayError($validationResult['error']);
            }
        }

        return $output . $this->displayForm();
    }

    private function extractConfigurationValues(): array
    {
        $values = [];
        foreach (self::CONFIG_KEYS as $key) {
            if ($key === 'CURRENCY_OUTLETID') {
                $values[$key] = json_encode(Tools::getValue($key));
            } else {
                $values[$key] = strval(Tools::getValue($key));
            }
        }

        // The API key field is never pre-filled: an empty submission keeps the saved key.
        $values['API_KEY'] = trim($values['API_KEY']);
        if ($values['API_KEY'] === '') {
            $values['API_KEY'] = strval(Configuration::get('API_KEY'));
        }

        return $values;
    }

    private function validateConfigurationValues(array $values): array
    {
        if (empty($values['DISPLAY_NAME']) || !Validate::isGenericName($values['DISPLAY_NAME'])) {
            return ['isValid' => false, 'error' => $this->l('Invalid name for payment gateway')];
        }

        if (empty($values['API_KEY'])) {
            return ['isValid' => false, 'error' => $this->l('Invalid API key')];
        }

        if (!$this->validateCurrencyOutletData($values['CURRENCY_OUTLETID'])) {
            return ['isValid' => false, 'error' => $this->l('Invalid Combination of Currency & Outlet Id')];
        }

        if (!$this->isValidAftToggleValue($values['AFT_ENABLED'])) {
            return ['isValid' => false, 'error' => $this->l('Invalid AFT toggle value')];
        }

        if (!$this->isValidAftField($values['AFT_PURPOSE_FALLBACK'], 12)) {
            return ['isValid' => false, 'error' => $this->l('Purpose of Payment fallback must be up to 12 alphanumeric characters')];
        }

        if (!$this->isValidAftField($values['AFT_PAYFAC_NAME'], 25)) {
            return ['isValid' => false, 'error' => $this->l('PayFac Name must be up to 25 alphanumeric characters')];
        }

        if ($values['AFT_ENABLED'] === '1' && trim($values['AFT_PURPOSE_FALLBACK']) === '') {
            return ['isValid' => false, 'error' => $this->l('Purpose of Payment fallback is required when AFT is enabled')];
        }

        return ['isValid' => true];
    }

    private function isValidAftToggleValue(string $value): bool
    {
        return in_array($value, ['0', '1'], true);
    }

    private function isValidAftField(string $value, int $maxLength): bool
    {
        if (strlen($value) > $maxLength) {
            return false;
        }

        return (bool)preg_match('/^[A-Za-z0-9 ]*$/', $value);
    }

    private function saveConfigurationValues(array $values): void
    {
        foreach ($values as $key => $value) {
            Configuration::updateValue($key, $value);
        }
    }

    private function validateCurrencyOutletData(string $encodedData): bool
    {
        $decodedData = json_decode($encodedData, true);

        if (!is_array($decodedData)) {
            return false;
        }

        foreach ($decodedData as $item) {
            if (empty($item['CURRENCY']) || empty($item['OUTLET_ID'])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Create the form that will be displayed in the configuration of your module.
     *
     * @return string
     * @throws Exception
     */
    public function displayForm(): string
    {
        // Get default language
        $defaultLang = (int)Configuration::get('PS_LANG_DEFAULT');

        $helper = new HelperForm();
        $config = new Config();

        // Module, token and currentIndex
        $helper->module          = $this;
        $helper->name_controller = $this->name;
        $helper->token           = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex    = AdminController::$currentIndex . '&configure=' . $this->name;

        // Language
        $helper->default_form_language    = $defaultLang;
        $helper->allow_employee_form_lang = $defaultLang;

        // Title and toolbar
        $helper->title          = $this->displayName;
        $helper->show_toolbar   = true;
        $helper->toolbar_scroll = true;
        $helper->submit_action  = 'submit' . $this->name;
        $helper->toolbar_btn    = [
            'save' => [
                'desc' => $this->l('Save'),
                'href' => AdminController::$currentIndex . '&configure=' . $this->name . '&save' . $this->name .
                          '&token=' . Tools::getAdminTokenLite('AdminModules'),
            ],
            'back' => [
                'href' => AdminController::$currentIndex . '&token=' . Tools::getAdminTokenLite('AdminModules'),
                'desc' => $this->l('Back to list')
            ]
        ];

        // Load current value
        $helper->fields_value['DISPLAY_NAME']       = Configuration::get('DISPLAY_NAME');
        $helper->fields_value['ENVIRONMENT']        = Configuration::get('ENVIRONMENT');
        $helper->fields_value['PAYMENT_ACTION']     = Configuration::get('PAYMENT_ACTION');
        $helper->fields_value['UAT_API_URL']        = Configuration::get('UAT_API_URL');
        $helper->fields_value['LIVE_API_URL']       = Configuration::get('LIVE_API_URL');
        $helper->fields_value['HTTP_VERSION']       = Configuration::get('HTTP_VERSION');
        $helper->fields_value['DEBUG']              = Configuration::get('DEBUG');
        $helper->fields_value['AFT_ENABLED']        = Configuration::get('AFT_ENABLED');
        $helper->fields_value['AFT_PURPOSE_FALLBACK'] = Configuration::get('AFT_PURPOSE_FALLBACK');
        $helper->fields_value['AFT_PAYFAC_NAME']      = Configuration::get('AFT_PAYFAC_NAME');
        $helper->fields_value['DEBUG_CRON']         = Configuration::get('DEBUG_CRON');
        $helper->fields_value['NING_CRON_SCHEDULE'] = Configuration::get('NING_CRON_SCHEDULE');
        $helper->fields_value['CURRENCY_OUTLETID']  = Configuration::get('CURRENCY_OUTLETID');

        $currencyOutletid = Configuration::get('CURRENCY_OUTLETID');
        if (empty($currencyOutletid)) {
            $currencyOutletid = '{"0":{"CURRENCY":"","OUTLET_ID":""}}';
        }

        if (empty(\Configuration::get('NING_CRON_TOKEN'))) {
            $this->addNGeniusCronToken();
        }

        $token = \Configuration::get('NING_CRON_TOKEN');

        /** @var \Twig\Environment $twig */
        $twig = $this->get('twig');

        return $twig->render('@Modules/ngenius/views/templates/admin/configuration.html.twig', [
            'config'           => $helper->fields_value,
            'apiKeySaved'      => !empty(Configuration::get('API_KEY')),
            'token'            => Tools::getAdminTokenLite('AdminModules'),
            'currencyOutletid' => json_decode($currencyOutletid, true),
            'moduleName'       => $config->getModuleName(),
            'url'              => Tools::getHttpHost(true) . __PS_BASE_URI__ . 'module/ngenius/cron?token=' . $token,
        ]);
    }

    /**
     * Add the CSS & JavaScript files you want to be loaded in the BO.
     */
    public function hookDisplayBackOfficeHeader(): void
    {
        if (Tools::getValue('module_name') == $this->name) {
            $this->context->controller->addJS($this->_path . 'views/js/back.js');
            $this->context->controller->addCSS($this->_path . 'views/css/back.css');
        }
    }

    /**
     * Add the CSS & JavaScript files you want to be added on the FO.
     */
    public function hookDisplayHeader(): void
    {
        $this->context->controller->addJS($this->_path . '/views/js/front.js');
        $this->context->controller->addCSS($this->_path . '/views/css/front.css');
    }

    /**
     * Return payment options available for PS 1.7+
     *
     * @param array $params Hook parameters
     *
     * @return array|null
     */
    public function hookPaymentOptions($params): ?array
    {
        $config = new Config();
        if (!$this->active) {
            return null;
        }
        if (!$this->checkCurrency($params['cart'])) {
            return null;
        }
        $option = new \PrestaShop\PrestaShop\Core\Payment\PaymentOption();
        $option->setCallToActionText($this->l($config->getDisplayName()))
               ->setAction($this->context->link->getModuleLink($this->name, 'validation', array(), true))
               ->setLogo(Media::getMediaPath(_PS_MODULE_DIR_ . $this->name . '/views/img/network_logo.png'));

        if ($config->isAftEnabled()) {
            $option->setAdditionalInformation($this->renderAftPaymentForm())
                   ->setInputs($this->getAftPaymentInputs());
        }

        return [
            $option
        ];
    }

    private function renderAftPaymentForm(): string
    {
        $this->context->smarty->assign([
            'recipientNameMaxLength' => 30,
            'purposeOfPaymentMaxLength' => 12,
        ]);

        return $this->context->smarty->fetch('module:ngenius/views/templates/hook/aft_payment_fields.tpl');
    }

    private function getAftPaymentInputs(): array
    {
        return [
            [
                'name' => 'ngenius_aft_recipient_name',
                'type' => 'hidden',
                'value' => '',
            ],
            [
                'name' => 'ngenius_aft_purpose_of_payment',
                'type' => 'hidden',
                'value' => '',
            ],
        ];
    }

    public function checkCurrency($cart): bool
    {
        $currency_order    = new Currency($cart->id_currency);
        $currencies_module = $this->getCurrency($cart->id_currency);
        if (is_array($currencies_module)) {
            foreach ($currencies_module as $currency_module) {
                if ($currency_order->id == $currency_module['id_currency']) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Order Configuration URL redirect
     *
     * @return string
     */
    public function getOrderConfUrl($order): string
    {
        return $this->context->link->getPageLink(
            'order-confirmation',
            true,
            $order->id_lang,
            array(
                'id_cart'   => $order->id_cart,
                'id_module' => $this->id,
                'id_order'  => $order->id,
                'key'       => $order->secure_key
            )
        );
    }

    /**
     * Order Status Update Hook.
     *
     * @param array $params
     * @return bool
     * @throws Exception
     */
    public function hookActionOrderStatusUpdate(array $params): bool
    {
        if (!$this->active || !$this->isNgeniusOrder($params)) {
            return false;
        }

        // Allow internal module-driven status changes during this request.
        if ($this->allowInternalStatusUpdate) {
            return true;
        }

        return $this->processOrderStatusUpdate($params);
    }

    private function isNgeniusOrder(array $params): bool
    {
        $orderId = (int)($params['id_order'] ?? 0);
        if ($orderId <= 0) {
            return false;
        }

        $order = new Order($orderId);

        return Validate::isLoadedObject($order) && $order->module === $this->name;
    }

    /**
     * Sets the order state while bypassing this module's own
     * validation hook for the duration of the current request.
     */
    private function setModuleOrderState(Order $order, string $configKey): void
    {
        $stateId = (int) Configuration::get($configKey);

        if ($stateId <= 0) {
            $this->addNgeniusFlashMessage(
                sprintf('Unable to update order status. Missing configuration for "%s".', $configKey),
                true
            );
            return;
        }

        $this->allowInternalStatusUpdate = true;

        try {
            $order->setCurrentState($stateId);
        } finally {
            $this->allowInternalStatusUpdate = false;
        }
    }

    private function processOrderStatusUpdate(array $params): bool
    {
        $order = new Order((int)$params['id_order']);
        $config = new Config();
        $status = $config->getOrderStatus();

        if ($this->validateNgeniusOrderStatus($params)) {
            return $this->handleValidStatusUpdate($params, $order, $status);
        }

        return $this->handleInvalidStatusUpdate($params, $order, $status);
    }

    private function handleValidStatusUpdate(array $params, Order $order, string $status): bool
    {
        if (empty($params['id_order']) ||
            empty($params['newOrderStatus']) ||
            !Validate::isLoadedObject($params['newOrderStatus'])) {
            return false;
        }

        $statusHandlers = [
            $status . '_FULLY_CAPTURED'      => 'handleFullyCapturedStatus',
            $status . '_AUTH_REVERSED'       => 'handleAuthReversedStatus',
            $status . '_FULLY_REFUNDED'      => 'handleFullyRefundedStatus',
            $status . '_PARTIALLY_REFUNDED'  => 'handlePartiallyRefundedStatus'
        ];

        $newStatusId = (int) $params['newOrderStatus']->id;

        foreach ($statusHandlers as $statusKey => $handler) {
            if ($newStatusId === (int) Configuration::get($statusKey) && Validate::isLoadedObject($order)) {
                return $this->$handler($order, $params);
            }
        }

        return true;
    }

    private function handleFullyCapturedStatus(Order $order, array $params): bool
    {
        $session = $this->getSession();
        if (!$session) {
            return false;
        }

        if ($session->get('ngenius_fully_captured') === 'true') {
            $session->remove('ngenius_fully_captured');
            return true;
        }

        $this->invalidOrderStatus($order->id);
        return false;
    }

    private function handleAuthReversedStatus(Order $order, array $params): bool
    {
        $session = $this->getSession();
        if (!$session) {
            return false;
        }

        if ($session->get('ngenius_auth_reversed') === 'true') {
            $session->remove('ngenius_auth_reversed');
            return true;
        }

        $this->invalidOrderStatus($order->id);
        return false;
    }

    private function handleFullyRefundedStatus(Order $order, array $params): bool
    {
        $session = $this->getSession();
        if (!$session) {
            return false;
        }

        if ($session->get('ngenius_fully_refund') === 'true') {
            $session->remove('ngenius_fully_refund');
            $this->reinjectQuantity((int) $params['id_order']);
            $this->addNgeniusFlashMessage('You have successfully refund the transaction!');
            return true;
        }

        $this->invalidOrderStatus($order->id);
        return false;
    }

    private function handlePartiallyRefundedStatus(Order $order, array $params): bool
    {
        $session = $this->getSession();
        if (!$session) {
            return false;
        }

        if ($session->get('ngenius_partial_refund') === 'true') {
            $session->remove('ngenius_partial_refund');
            $this->addNgeniusFlashMessage('You have partially refund the transaction!');
            return true;
        }

        $this->invalidOrderStatus($order->id);
        return false;
    }

    private function handleInvalidStatusUpdate(array $params, Order $order, string $status): bool
    {
        if (
            isset($params['newOrderStatus']) &&
            Validate::isLoadedObject($params['newOrderStatus']) &&
            (int) $params['newOrderStatus']->id === (int) Configuration::get($status . '_PENDING') &&
            (
                !isset($params['oldOrderStatus']) ||
                !Validate::isLoadedObject($params['oldOrderStatus']) ||
                $params['oldOrderStatus']->id === null
            )
        ) {
            return true;
        }

        $this->addNgeniusFlashMessage($this->trans('Error!. Invalid Order Status.'), true);
        if (defined('_PS_ADMIN_DIR_')) {
            Tools::redirectAdmin(
                $this->context->link->getAdminLink('AdminOrders') . '&id_order=' . $order->id . '&vieworder'
            );
        }

        return false;
    }

    public function addNgeniusFlashMessage(string $message, bool $isError = false): void
    {
        $type = $isError ? self::FLASH_MESSAGE_ERROR : self::FLASH_MESSAGE_SUCCESS;
        $session = $this->getSessionSafe();

        if ($session) {
            $session->getFlashBag()->add($type, $message);
        }
    }

    public function validateNgeniusOrderStatus(array $params): bool
    {
        $config = new Config();
        $status = $config->getOrderStatus();
        $order = new Order((int)$params['id_order']);

        if (empty($order->module) ||
            $order->module !== $this->name ||
            empty($params['newOrderStatus']) ||
            !Validate::isLoadedObject($params['newOrderStatus'])) {
            return true;
        }

        $restrictedStatuses = [
            $status . '_PENDING',
            $status . '_PROCESSING',
            $status . '_FAILED',
            $status . '_DECLINED',
            $status . '_COMPLETE',
            $status . '_AUTHORISED'
        ];

        $newStatusId = (int) $params['newOrderStatus']->id;

        foreach ($restrictedStatuses as $restrictedStatus) {
            if ($newStatusId === (int) Configuration::get($restrictedStatus)) {
                $session = $this->getSession();
                if ($session) {
                    $session->remove('validate_order_status');
                }
                return false;
            }
        }

        return true;
    }

    public function invalidOrderStatus(int $orderId): void
    {
        $this->addNgeniusFlashMessage($this->trans('Error!. Invalid Order Status!.'), true);
        Tools::redirectAdmin(
            $this->context->link->getAdminLink('AdminOrders') . '&id_order=' . $orderId . '&vieworder'
        );
    }

    public function hookDisplayBackOfficeOrderActions(array $params): string
    {
        if (!$this->active) {
            return '';
        }

        $this->hidePartialRefundSection($params);
        return $this->displayFlashMessages();
    }

    private function hidePartialRefundSection(array $params): void
    {
        if (isset($params['id_order'])) {
            $order = new Order((int)$params['id_order']);
            if ($order->module === $this->name) {
                echo '<script>$(document).ready(function(){ $("#desc-order-partial_refund").hide(); });</script>';
            }
        }
    }

    private function displayFlashMessages(): string
    {
        $message = '';
        $session = $this->getSession();

        if (!$session) {
            return $message;
        }

        if ($session->has('ngenius_flashes')) {
            $flashMessage = $session->get('ngenius_flashes');
            $message = $this->adminDisplayWarning($this->l($flashMessage));
            $session->remove('ngenius_flashes');
        }

        if ($session->has('ngenius_errors')) {
            $flashMessage = $session->get('ngenius_errors');
            $this->context->controller->errors[] = $this->l($flashMessage);
            $session->remove('ngenius_errors');
        }

        return $message;
    }

    /**
     * Add new back office tab.
     *
     * @return bool;
     * @throws Exception
     */
    public function addTab(): bool
    {
        /** @var PrestaShop\PrestaShop\Core\Admin\Tab\TabRepository $tabRepository */
        $tabRepository = $this->get('prestashop.core.admin.tab.repository');
        $config = new Config();

        $tabId = $tabRepository->findOneIdByClassName('AdminNgeniusReports');

        if (0 === $tabId) {
            $tab   = new \Tab();
            $langs = \Language::getLanguages(false);
            foreach ($langs as $l) {
                $tab->name[$l['id_lang']] = $this->l($config->getModuleName() . ' Reports');
            }
            $tab->class_name = 'AdminNgeniusReports';
            $tab->id_parent  = $tabRepository->findOneIdByClassName('SELL');
            $tab->module     = $this->name;
            $tab->icon       = 'payment';
            if ($tab->add()) {
                return true;
            }
        }

        return true;
    }

    /**
     * Add NGenius Cron Token.
     *
     * @return bool;
     * @throws Exception
     */
    public function addNGeniusCronToken(): bool
    {
        \Configuration::updateValue('NING_CRON_TOKEN', bin2hex(random_bytes(16)));

        return true;
    }

    public function createOrderState(): bool
    {
        foreach ($this->getNgeniusOrderStatus() as $state) {
            $orderStateExist = false;
            $status_name     = $state['status'];
            $orderStateId    = \Configuration::get($status_name);
            $description     = $state['label'];

            if ($orderStateId) {
                $orderState = new OrderState($orderStateId);
                if ($orderState->id && !$orderState->deleted) {
                    $orderStateExist = true;
                }
            } else {
                $query = 'SELECT os.`id_order_state` ' .
                         'FROM `%1$sorder_state_lang` osl ' .
                         'LEFT JOIN `%1$sorder_state` os ' .
                         'ON osl.`id_order_state`=os.`id_order_state` ' .
                         'WHERE osl.`name`="%2$s" AND os.`deleted`=0';
                $orderStateId = \Db::getInstance()->getValue(sprintf($query, _DB_PREFIX_, $description));
                if ($orderStateId) {
                    \Configuration::updateValue($status_name, $orderStateId);
                    $orderStateExist = true;
                }
            }

            if (!$orderStateExist) {
                $languages  = \Language::getLanguages(false);
                $orderState = new \OrderState();
                foreach ($languages as $lang) {
                    $orderState->name[$lang['id_lang']] = $description;
                }

                $orderState->send_email   = $state['send_email'];
                $orderState->template     = $state['template'];
                $orderState->invoice      = $state['invoice'];
                $orderState->color        = $state['color'];
                $orderState->unremovable  = 1;
                $orderState->logable      = 0;
                $orderState->delivery     = $state['delivery'];
                $orderState->hidden       = 0;
                $orderState->module_name  = $this->name;
                $orderState->shipped      = $state['shipped'];
                $orderState->paid         = 0;
                $orderState->pdf_invoice  = $state['pdf_invoice'];
                $orderState->pdf_delivery = $state['pdf_delivery'];
                $orderState->deleted      = 0;

                if ($orderState->add()) {
                    \Configuration::updateValue($status_name, $orderState->id);
                    $orderStateExist = true;
                }
            }

            $file = $this->getLocalPath() . 'views/img/order_state.gif';
            $newfile = _PS_IMG_DIR_ . 'os/' . $orderState->id . '.gif';
            copy($file, $newfile);
        }

        return true;
    }

    /**
     * Delete back office tab.
     *
     * @return bool;
     */
    public function deleteTab(): bool
    {
        /** @var PrestaShop\PrestaShop\Core\Admin\Tab\TabRepository $tabRepository */
        $tabRepository = $this->get('prestashop.core.admin.tab.repository');
        $idTab = $tabRepository->findOneIdByClassName('AdminNgeniusReports');

        if ($idTab !== 0) {
            $tab = new \Tab($idTab);

            return $tab->delete();
        }

        return true;
    }

    /**
     * Delete NGenius data from ps Configuration.
     *
     * @return bool;
     */
    public function deleteNGeniusConfigurations(): bool
    {
        \Configuration::updateValue('API_KEY', null);
        \Configuration::updateValue('UAT_API_URL', null);
        \Configuration::updateValue('LIVE_API_URL', null);
        \Configuration::updateValue('LIVE_API_URL', null);
        \Configuration::updateValue('DISPLAY_NAME', null);
        \Configuration::updateValue('NING_CRON_TOKEN', null);
        \Configuration::updateValue('CURRENCY_OUTLETID', null);
        \Configuration::updateValue('NING_CRON_SCHEDULE', null);
        \Configuration::updateValue('AFT_ENABLED', null);
        \Configuration::updateValue('AFT_PURPOSE_FALLBACK', null);
        \Configuration::updateValue('AFT_PAYFAC_NAME', null);

        return true;
    }

    /**
     * Ngenius Order Status.
     *
     * @return array
     * @throws Exception
     */
    public function getNgeniusOrderStatus(): array
    {
        $config = new Config();
        $status = $config->getOrderStatus();
        $label  = $config->getOrderStatusLabel();

        return [
            [
                'status'       => $status . '_PENDING',
                'label'        => $label . ' Pending',
                'invoice'      => 0,
                'send_email'   => 0,
                'template'     => '',
                'delivery'     => 0,
                'shipped'      => 0,
                'color'        => '#4169E1',
                'pdf_invoice'  => 0,
                'pdf_delivery' => 0,
            ],
            [
                'status'       => $status . '_PROCESSING',
                'label'        => $label . ' Processing',
                'invoice'      => 0,
                'send_email'   => 0,
                'template'     => '',
                'delivery'     => 0,
                'shipped'      => 0,
                'color'        => '#32CD32',
                'pdf_invoice'  => 0,
                'pdf_delivery' => 0,
            ],
            [
                'status'       => $status . '_FAILED',
                'label'        => $label . ' Failed',
                'invoice'      => 0,
                'send_email'   => 0,
                'template'     => '',
                'delivery'     => 0,
                'shipped'      => 0,
                'color'        => '#8f0621',
                'pdf_invoice'  => 0,
                'pdf_delivery' => 0,
            ],
            [
                'status'       => $status . '_DECLINED',
                'label'        => $label . ' Declined',
                'invoice'      => 0,
                'send_email'   => 0,
                'template'     => '',
                'delivery'     => 0,
                'shipped'      => 0,
                'color'        => '#F2886D',
                'pdf_invoice'  => 0,
                'pdf_delivery' => 0,
            ],
            [
                'status'       => $status . '_COMPLETE',
                'label'        => $label . ' Complete',
                'invoice'      => 1,
                'send_email'   => 1,
                'template'     => 'payment',
                'delivery'     => 0,
                'shipped'      => 0,
                'color'        => '#108510',
                'pdf_invoice'  => 1,
                'pdf_delivery' => 0,
            ],
            [
                'status'       => $status . '_AUTHORISED',
                'label'        => $label . ' Authorised',
                'invoice'      => 0,
                'send_email'   => 0,
                'template'     => '',
                'delivery'     => 0,
                'shipped'      => 0,
                'color'        => '#FF8C00',
                'pdf_invoice'  => 0,
                'pdf_delivery' => 0,
            ],
            [
                'status'       => $status . '_FULLY_CAPTURED',
                'label'        => $label . ' Fully Captured',
                'invoice'      => 1,
                'send_email'   => 1,
                'template'     => 'payment',
                'delivery'     => 0,
                'shipped'      => 0,
                'color'        => '#108510',
                'pdf_invoice'  => 1,
                'pdf_delivery' => 0,
            ],
            [
                'status'       => $status . '_AUTH_REVERSED',
                'label'        => $label . ' Auth Reversed',
                'invoice'      => 0,
                'send_email'   => 0,
                'template'     => '',
                'delivery'     => 0,
                'shipped'      => 0,
                'color'        => '#DC143C',
                'pdf_invoice'  => 0,
                'pdf_delivery' => 0,
            ],
            [
                'status'       => $status . '_FULLY_REFUNDED',
                'label'        => $label . ' Fully Refunded',
                'invoice'      => 0,
                'send_email'   => 1,
                'template'     => 'refund',
                'delivery'     => 0,
                'shipped'      => 0,
                'color'        => '#ec2e15',
                'pdf_invoice'  => 0,
                'pdf_delivery' => 0,
            ],
            [
                'status'       => $status . '_PARTIALLY_REFUNDED',
                'label'        => $label . ' Partially Refunded',
                'invoice'      => 0,
                'send_email'   => 1,
                'template'     => 'refund',
                'delivery'     => 0,
                'shipped'      => 0,
                'color'        => '#ec2e15',
                'pdf_invoice'  => 0,
                'pdf_delivery' => 0,
            ],
        ];
    }

    /**
     * Reinject Quantity to StockAvailable
     *
     * @param int $orderId
     *
     * @return void
     */
    public function reinjectQuantity(int $orderId): void
    {
        $command    = new Command();
        $orderItems = \OrderDetail::getList((int)$orderId);
        foreach ($orderItems as $orderItem) {
            $order_detail = $command->getOrderDetailsCore((int)$orderItem['id_order_detail']);
            $order_detail = json_decode(json_encode($order_detail));
            $this->reinjectQuantityCore($order_detail, $orderItem['product_quantity']);
        }
    }

    /**
     * @param int $qty_cancel_product
     * @param bool $delete
     */
    public function reinjectQuantityCore($order_detail, int $qty_cancel_product, $delete = false): void
    {
        $reinjectable_quantity = (int)$order_detail->product_quantity
                                 - (int)$order_detail->product_quantity_reinjected;
        $quantity_to_reinject  = $qty_cancel_product > $reinjectable_quantity
            ? $reinjectable_quantity : $qty_cancel_product;

        $product_to_inject = new \Product(
            $order_detail->product_id,
            false,
            (int)$this->context->language->id,
            (int)$order_detail->id_shop
        );

        $product = new \Product(
            $order_detail->product_id,
            false,
            (int)$this->context->language->id,
            (int)$order_detail->id_shop
        );

        if ($order_detail->id_warehouse != 0) {
            $manager          = \StockManagerFactory::getManager();
            $movements        = \StockMvt::getNegativeStockMvts(
                $order_detail->id_order,
                $order_detail->product_id,
                $order_detail->product_attribute_id,
                $quantity_to_reinject
            );
            $left_to_reinject = $quantity_to_reinject;
            foreach ($movements as $movement) {
                if ($left_to_reinject > $movement['physical_quantity']) {
                    $quantity_to_reinject = $movement['physical_quantity'];
                }

                $left_to_reinject -= $quantity_to_reinject;
                if (\Pack::isPack((int)$product->id)) {
                    if ($product->pack_stock_type == \Pack::STOCK_TYPE_PRODUCTS_ONLY
                        || $product->pack_stock_type == \Pack::STOCK_TYPE_PACK_BOTH
                        || ($product->pack_stock_type == \Pack::STOCK_TYPE_DEFAULT
                            && \Configuration::get('PS_PACK_STOCK_TYPE') > 0)
                    ) {
                        $products_pack = \Pack::getItems(
                            (int)$product->id,
                            (int)\Configuration::get('PS_LANG_DEFAULT')
                        );
                        foreach ($products_pack as $product_pack) {
                            if ($product_pack->advanced_stock_management == 1) {
                                $manager->addProduct(
                                    $product_pack->id,
                                    $product_pack->id_pack_product_attribute,
                                    new \Warehouse($movement['id_warehouse']),
                                    $product_pack->pack_quantity * $quantity_to_reinject,
                                    null,
                                    $movement['price_te'],
                                    true
                                );
                            }
                        }
                    }

                    if ($product->pack_stock_type == \Pack::STOCK_TYPE_PACK_ONLY
                        || $product->pack_stock_type == \Pack::STOCK_TYPE_PACK_BOTH
                        || (
                            $product->pack_stock_type == \Pack::STOCK_TYPE_DEFAULT
                            && (\Configuration::get('PS_PACK_STOCK_TYPE') == \Pack::STOCK_TYPE_PACK_ONLY
                                || \Configuration::get('PS_PACK_STOCK_TYPE') == \Pack::STOCK_TYPE_PACK_BOTH)
                        )
                    ) {
                        $manager->addProduct(
                            $order_detail->product_id,
                            $order_detail->product_attribute_id,
                            new \Warehouse($movement['id_warehouse']),
                            $quantity_to_reinject,
                            null,
                            $movement['price_te'],
                            true
                        );
                    }
                } else {
                    $manager->addProduct(
                        $order_detail->product_id,
                        $order_detail->product_attribute_id,
                        new \Warehouse($movement['id_warehouse']),
                        $quantity_to_reinject,
                        null,
                        $movement['price_te'],
                        true
                    );
                }
            }

            $id_product = $order_detail->product_id;
            if ($delete) {
                $order_detail->delete();
            }
            \StockAvailable::updateQuantity(
                (int) $id_product,
                0,
                0,
                (int) Context::getContext()->shop->id
            );
        } elseif ($order_detail->id_warehouse == 0) {
            \StockAvailable::updateQuantity(
                $order_detail->product_id,
                $order_detail->product_attribute_id,
                $quantity_to_reinject,
                $order_detail->id_shop,
                true,
                array(
                    'id_order'            => $order_detail->id_order,
                    'id_stock_mvt_reason' => \Configuration::get('PS_STOCK_CUSTOMER_RETURN_REASON'),
                )
            );
        } else {
            $this->errors[] = $this->trans(
                'This product cannot be re-stocked.',
                array(),
                'Admin.Orderscustomers.Notification'
            );
        }
    }

    /**
     * Display Admin Order Hook.
     *
     * @param array $params
     * @return string
     * @throws Exception
     */
    public function hookDisplayAdminOrder(array $params): string
    {
        if (!$this->active) {
            return '';
        }

        $orderId = (int)$params['id_order'];
        $order = new Order($orderId);

        if ($order->module !== $this->name) {
            return '';
        }

        return $this->processAdminOrderDisplay($orderId, $order, $params);
    }

    private function processAdminOrderDisplay(int $orderId, Order $order, array $params): string
    {
        $command = new Command();
        $config = new Config();
        $ngeniusOrder = $command->getNgeniusOrder($orderId);

        $this->formatOrderAmounts($ngeniusOrder);

        $ngeniusOrder['captured_remaining'] = $ngeniusOrder['capture_amt'] - $ngeniusOrder['refunded_amt'];
        ValueFormatter::formatCurrencyDecimals($ngeniusOrder['currency'], $ngeniusOrder['captured_remaining']);

        $formAction = $this->context->link->getAdminLink(
            'AdminOrders',
            true,
            [],
            ['id_order' => $params['id_order'], 'vieworder' => 1]
        );

        $authorizedOrder = $command->getAuthorizationTransaction($ngeniusOrder);

        $redirected = $this->handleOrderActions($authorizedOrder, $command, $order, $config, $formAction);
        if ($redirected) {
            return ''; // Stop processing if redirected
        }

        $refundData = $this->handleRefundActions($ngeniusOrder, $command, $order, $config, $formAction);

        $this->logOrderData($ngeniusOrder);

        return $this->renderAdminOrderTemplate($ngeniusOrder, $authorizedOrder, $refundData, $formAction, $config);
    }

    private function formatOrderAmounts(array &$ngeniusOrder): void
    {
        ValueFormatter::formatCurrencyDecimals($ngeniusOrder['currency'], $ngeniusOrder['amount']);
        ValueFormatter::formatCurrencyDecimals($ngeniusOrder['currency'], $ngeniusOrder['capture_amt']);
        ValueFormatter::formatCurrencyDecimals($ngeniusOrder['currency'], $ngeniusOrder['refunded_amt']);
    }

    private function handleOrderActions(?array $authorizedOrder, Command $command, Order $order, Config $config, string $formAction): bool
    {
        if (Tools::isSubmit('voidNgenius')) {
            $ngeniusOrder = $command->getNgeniusOrder($order->id);
            $expectedStatus = $config->getOrderStatus() . '_AUTH_REVERSED';

            if ($ngeniusOrder && $ngeniusOrder['status'] === $expectedStatus) {
                $this->addNgeniusFlashMessage('This authorization has already been reversed. No action was taken.', true);
                Tools::redirectAdmin($formAction);
                return true; // Indicate redirect happened
            }

            if (!$authorizedOrder) {
                $this->addNgeniusFlashMessage('This order is no longer in a state that can be voided.', true);
                Tools::redirectAdmin($formAction);
                return true; // Indicate redirect happened
            }

            $this->processVoidAction($command, $authorizedOrder, $order, $config, $formAction);
            return true; // Void action completed, redirect will happen in processVoidAction
        }

        if (Tools::isSubmit('fullyCaptureNgenius')) {
            if (!$authorizedOrder) {
                $this->addNgeniusFlashMessage('This order is no longer in a state that can be captured.', true);
                Tools::redirectAdmin($formAction);
                return true; // Indicate redirect happened
            }

            $this->processCaptureAction($command, $authorizedOrder, $order, $config, $formAction);
            return true; // Capture action completed, redirect will happen in processCaptureAction
        }

        return false; // No action taken, no redirect
    }

    private function processCaptureAction(Command $command, array $authorizedOrder, Order $order, Config $config, string $formAction): void
    {
        $captureAttempt = $command->capture($authorizedOrder);

        if ($captureAttempt) {
            $command->addCustomerMessage(json_decode($captureAttempt, true), $order);
            $this->addNgeniusFlashMessage('You have Successfully Captured!');
            $this->setModuleOrderState($order, $config->getOrderStatus() . '_FULLY_CAPTURED');
        } elseif ($command->isOutcomeUnknown()) {
            $this->addNgeniusFlashMessage(
                $this->l('N-Genius did not confirm the capture. It may still have been applied: check the transaction in the N-Genius portal before retrying.'),
                true
            );
        } else {
            $this->addNgeniusFlashMessage('You are unsuccessful with the capture.', true);
        }

        Tools::redirectAdmin($formAction);
    }

    private function processVoidAction(Command $command, array $authorizedOrder, Order $order, Config $config, string $formAction): void
    {
        $voidAttempt = $command->void($authorizedOrder);

        if ($voidAttempt) {
            $voidResponse = json_decode($voidAttempt, true);

            if (isset($voidResponse['errors']) && !empty($voidResponse['errors'])) {
                $errorMessages = [];
                $alreadyVoided = false;

                foreach ($voidResponse['errors'] as $error) {
                    if (isset($error['message'])) {
                        $errorMessages[] = $error['message'];
                        if (stripos($error['message'], 'already') !== false ||
                            stripos($error['message'], 'cancelled') !== false ||
                            stripos($error['message'], 'reversed') !== false ||
                            stripos($error['message'], 'invalid') !== false) {
                            $alreadyVoided = true;
                        }
                    }
                }

                if ($alreadyVoided) {
                    $this->addNgeniusFlashMessage('This authorization has already been reversed. No duplicate action was taken.', true);
                    Tools::redirectAdmin($formAction);
                    return;
                } else {
                    $errorMsg = 'Unable to reverse this authorization: ' . implode(', ', $errorMessages);
                    $this->addNgeniusFlashMessage($errorMsg, true);
                    Tools::redirectAdmin($formAction);
                    return;
                }
            }

            $command->addCustomerMessage($voidResponse, $order);
            $this->addNgeniusFlashMessage('You have successfully reversed the authorization!');
            $this->setModuleOrderState($order, $config->getOrderStatus() . '_AUTH_REVERSED');
        } elseif ($command->isOutcomeUnknown()) {
            $this->addNgeniusFlashMessage(
                $this->l('N-Genius did not confirm the void. It may still have been applied: check the transaction in the N-Genius portal before retrying.'),
                true
            );
        } else {
            $this->addNgeniusFlashMessage('Unable to reverse this authorization. Please try again or contact support.', true);
        }

        Tools::redirectAdmin($formAction);
    }

    private function handleRefundActions(array $ngeniusOrder, Command $command, Order $order, Config $config, string $formAction): array
    {
        $refundData = [
            'totalRefunded' => $ngeniusOrder['capture_amt'],
            'refundedOrder' => [],
            'hideRefundBtn' => $this->shouldHideRefundButton($ngeniusOrder, $config)
        ];

        if (Tools::isSubmit('partialRefundNgenius')) {
            $this->processRefundAction($ngeniusOrder, $command, $order, $config, $formAction, $refundData);
        }

        return $refundData;
    }

    private function shouldHideRefundButton(array $ngeniusOrder, Config $config): bool
    {
        return $ngeniusOrder['amount'] === $ngeniusOrder['refunded_amt'] ||
               $ngeniusOrder['status'] === $config->getOrderStatus() . '_AUTH_REVERSED';
    }

    private function processRefundAction(array &$ngeniusOrder, Command $command, Order $order, Config $config, string $formAction, array &$refundData): void
    {
        $refundAmount = (float) Tools::getValue('refundAmount');

        if ($refundAmount <= 0) {
            return;
        }

        $capturedAmount = (float) $ngeniusOrder['capture_amt'];
        $alreadyRefunded = (float) $ngeniusOrder['refunded_amt'];
        $remainingRefundable = max(0, $capturedAmount - $alreadyRefunded);

        $refundData['refundedOrder']['amount'] = $refundAmount;
        $ngeniusOrder['amount'] = $refundAmount;

        $refundAttempt = $command->refund($ngeniusOrder);

        if ($refundAttempt) {
            $refundResponse = json_decode($refundAttempt, true);
            $command->addCustomerMessage($refundResponse, $order);

            $isFullyRefunded = $refundAmount >= ($remainingRefundable - 0.00001);

            $this->updateOrderStatusAfterRefund($order, $config, $isFullyRefunded);

            if (Command::isRefundPending($refundResponse)) {
                $this->addNgeniusFlashMessage(Command::REFUND_PENDING_MESSAGE . '.');
            } elseif ($isFullyRefunded) {
                $this->addNgeniusFlashMessage('You have successfully refund the transaction!');
            } else {
                $this->addNgeniusFlashMessage('You have partially refund the transaction!');
            }
        } elseif ($command->isOutcomeUnknown()) {
            $this->addNgeniusFlashMessage(
                $this->l('N-Genius did not confirm the refund. It may still have been applied: check the transaction in the N-Genius portal before retrying.'),
                true
            );
        } else {
            $this->addNgeniusFlashMessage('This order is non-refundable right now.', true);
        }

        Tools::redirectAdmin($formAction);
    }

    private function updateOrderStatusAfterRefund(Order $order, Config $config, bool $isFullyRefunded): void
    {
        $orderStatusKey = $isFullyRefunded
            ? $config->getOrderStatus() . '_FULLY_REFUNDED'
            : $config->getOrderStatus() . '_PARTIALLY_REFUNDED';

        $this->setModuleOrderState($order, $orderStatusKey);
    }

    private function logOrderData(array $ngeniusOrder): void
    {
        $logger = new Logger();
        $logger->addLog([
            'reference'    => $ngeniusOrder['reference'] ?? null,
            'state'        => $ngeniusOrder['state'] ?? null,
            'status'       => $ngeniusOrder['status'] ?? null,
            'amount'       => $ngeniusOrder['amount'] ?? null,
            'capture_amt'  => $ngeniusOrder['capture_amt'] ?? null,
            'refunded_amt' => $ngeniusOrder['refunded_amt'] ?? null,
        ]);
    }

    private function renderAdminOrderTemplate(array $ngeniusOrder, ?array $authorizedOrder, array $refundData, string $formAction, Config $config): string
    {
        /** @var Environment $twig */
        $twig = $this->get('twig');

        return $twig->render('@Modules/ngenius/views/templates/admin/payment.html.twig', [
            'ngeniusOrder'      => $ngeniusOrder,
            'authorizedOrder'   => $authorizedOrder,
            'refundedOrder'     => $refundData['refundedOrder'],
            'formAction'        => $formAction,
            'totalRefunded'     => $refundData['totalRefunded'],
            'moduleDisplayName' => $config->getModuleDisplayName(),
            'hideRefundBtn'     => $refundData['hideRefundBtn'],
        ]);
    }

    public function getSessionSafe(): ?SessionInterface
    {
        if (method_exists($this, 'get') && $this->has('session')) {
            try {
                $session = $this->get('session');
                if ($session instanceof SessionInterface) {
                    return $session;
                }
            } catch (\Throwable $e) {
                // ignore
            }
        }

        try {
            $storage = new NativeSessionStorage([], null);
            $symSession = new Session($storage);

            if (!$symSession->isStarted()) {
                try {
                    $symSession->start();
                } catch (\RuntimeException $e) {
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        return $symSession;
                    }
                    throw $e;
                }
            }

            return $symSession;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
