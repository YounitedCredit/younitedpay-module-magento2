<?php
/**
 * Copyright since 2022 Younited Credit
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/AFL-3.0
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to tech@202-ecommerce.com so we can send you a copy immediately.
 *
 * @author     202 ecommerce <tech@202-ecommerce.com>
 * @copyright 2022 Younited Credit
 * @license   https://opensource.org/licenses/AFL-3.0  Academic Free License (AFL 3.0)
 */

namespace YounitedCredit\YounitedPay\Controller\Order;

use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Information;
use YounitedCredit\YounitedPay\Helper\Config;
use YounitedCredit\YounitedPay\Helper\YounitedClient;
use YounitedCredit\YounitedPay\Model\OrderGuard;
use YounitedCredit\YounitedPay\Model\ReturnToken;
use YounitedPaySDK\Adapter\PostPaymentAdapter;
use YounitedPaySDK\Model\Address;
use YounitedPaySDK\Model\Basket;
use YounitedPaySDK\Model\BasketItem;
use YounitedPaySDK\Model\InitializeContract;
use YounitedPaySDK\Model\MerchantOrderContext;
use YounitedPaySDK\Model\MerchantUrls;
use YounitedPaySDK\Model\PersonalInformation;
use YounitedPaySDK\Model\NewAPI\CustomExperience;
use YounitedPaySDK\Model\NewAPI\TechnicalInformation;
use YounitedPaySDK\Request\InitializeContractRequest;
use YounitedCredit\YounitedPay\Model\V2\PaymentApi;

class Contract extends \Magento\Checkout\Controller\Onepage
{
    /**
     * @var \Magento\Sales\Api\OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * @var \YounitedCredit\YounitedPay\Helper\Maturity
     */
    protected $maturityHelper;

    /**
     * @var \Magento\Sales\Api\OrderManagementInterface
     */
    protected $orderManagement;

    /**
     * @var \Magento\Quote\Api\CartRepositoryInterface
     */
    protected $cartRepository;

    /**
     * @var \Magento\Framework\Stdlib\DateTime\DateTime
     */
    protected $date;

    /**
     * @var UrlInterface
     */
    protected $urlBuilder;

    /**
     * @var \Magento\Framework\App\ProductMetadataInterface
     */
    protected $productMetadata;

    /**
     * @var \YounitedCredit\YounitedPay\Model\Logger\YounitedLogger
     */
    protected $logger;

    /**
     * @var bool
     */
    protected $isPhoneError = false;

    /**
     * @var YounitedClient
     */
    private $client;

    /**
     * @var OrderGuard
     */
    private $orderGuard;

    /**
     * @var ReturnToken
     */
    private $returnToken;

    /**
     * @var string
     */
    private $totalAmount;


    /**
     * @var int
     */
    private $maturity;

    /**
     * Checkout session key holding the contract started by the customer
     */
    private const SESSION_CONTRACT_KEY = 'younited_pay_contract';

    /**
     * Calling codes of the countries where Younited Pay is offered (and neighbours)
     */
    private const COUNTRY_CALLING_CODES = [
        'FR' => '33',
        'ES' => '34',
        'IT' => '39',
        'BE' => '32',
        'DE' => '49',
        'NL' => '31',
        'LU' => '352',
        'PT' => '351',
    ];

    /**
     * Countries whose national numbers start with a trunk prefix "0" dropped in international format
     */
    private const TRUNK_PREFIX_COUNTRIES = ['FR', 'BE', 'DE', 'NL'];

    /**
     * Contract constructor.
     *
     * @param \Magento\Framework\App\Action\Context $context
     * @param \Magento\Customer\Model\Session $customerSession
     * @param CustomerRepositoryInterface $customerRepository
     * @param AccountManagementInterface $accountManagement
     * @param \Magento\Framework\Registry $coreRegistry
     * @param \Magento\Framework\Translate\InlineInterface $translateInline
     * @param \Magento\Framework\Data\Form\FormKey\Validator $formKeyValidator
     * @param \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
     * @param \Magento\Framework\View\LayoutFactory $layoutFactory
     * @param \Magento\Quote\Api\CartRepositoryInterface $quoteRepository
     * @param \Magento\Framework\View\Result\PageFactory $resultPageFactory
     * @param \Magento\Framework\View\Result\LayoutFactory $resultLayoutFactory
     * @param \Magento\Framework\Controller\Result\RawFactory $resultRawFactory
     * @param \Magento\Framework\Controller\Result\JsonFactory $resultJsonFactory
     * @param \Magento\Sales\Api\OrderRepositoryInterface $orderRepository
     * @param \YounitedCredit\YounitedPay\Helper\Maturity $maturityHelper
     * @param \Magento\Sales\Api\OrderManagementInterface $orderManagement
     * @param \Magento\Quote\Api\CartRepositoryInterface $cartRepository
     * @param \Magento\Framework\Stdlib\DateTime\DateTime $date
     * @param UrlInterface $urlBuilder
     * @param \Magento\Framework\App\ProductMetadataInterface $productMetadata
     * @param \YounitedCredit\YounitedPay\Model\Logger\YounitedLogger $logger
     * @param YounitedClient $client
     * @param OrderGuard $orderGuard
     * @param ReturnToken $returnToken
     */
    public function __construct(
        \Magento\Framework\App\Action\Context $context,
        \Magento\Customer\Model\Session $customerSession,
        CustomerRepositoryInterface $customerRepository,
        AccountManagementInterface $accountManagement,
        \Magento\Framework\Registry $coreRegistry,
        \Magento\Framework\Translate\InlineInterface $translateInline,
        \Magento\Framework\Data\Form\FormKey\Validator $formKeyValidator,
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        \Magento\Framework\View\LayoutFactory $layoutFactory,
        \Magento\Quote\Api\CartRepositoryInterface $quoteRepository,
        \Magento\Framework\View\Result\PageFactory $resultPageFactory,
        \Magento\Framework\View\Result\LayoutFactory $resultLayoutFactory,
        \Magento\Framework\Controller\Result\RawFactory $resultRawFactory,
        \Magento\Framework\Controller\Result\JsonFactory $resultJsonFactory,
        \Magento\Sales\Api\OrderRepositoryInterface $orderRepository,
        \YounitedCredit\YounitedPay\Helper\Maturity $maturityHelper,
        \Magento\Sales\Api\OrderManagementInterface $orderManagement,
        \Magento\Quote\Api\CartRepositoryInterface $cartRepository,
        \Magento\Framework\Stdlib\DateTime\DateTime $date,
        UrlInterface $urlBuilder,
        \Magento\Framework\App\ProductMetadataInterface $productMetadata,
        \YounitedCredit\YounitedPay\Model\Logger\YounitedLogger $logger,
        YounitedClient $client,
        OrderGuard $orderGuard,
        ReturnToken $returnToken
    ) {
        $this->orderGuard = $orderGuard;
        $this->returnToken = $returnToken;
        $this->orderRepository = $orderRepository;
        $this->maturityHelper = $maturityHelper;
        $this->orderManagement = $orderManagement;
        $this->cartRepository = $cartRepository;
        $this->client = $client;
        $this->urlBuilder = $urlBuilder;
        $this->date = $date;
        $this->productMetadata = $productMetadata;
        $this->logger = $logger;

        parent::__construct(
            $context,
            $customerSession,
            $customerRepository,
            $accountManagement,
            $coreRegistry,
            $translateInline,
            $formKeyValidator,
            $scopeConfig,
            $layoutFactory,
            $quoteRepository,
            $resultPageFactory,
            $resultLayoutFactory,
            $resultRawFactory,
            $resultJsonFactory
        );
    }

    /**
     * Execute method
     *
     * @return \Magento\Framework\App\ResponseInterface|\Magento\Framework\Controller\Result\Json|\Magento\Framework\Controller\ResultInterface
     */
    public function execute()
    {
        $session = $this->getOnepage()->getCheckout();
        if (!$this->_objectManager->get(\Magento\Checkout\Model\Session\SuccessValidator::class)->isValid()) {
            return $this->resultRedirectFactory->create()->setPath('checkout/cart');
        }

        $orderId = $session->getLastOrderId();
        $order = $this->orderRepository->get($orderId);

        // Only a Younited order still waiting for its payment may start a contract
        if (!$this->orderGuard->canProcessPayment($order)) {
            $this->logger->warning(
                '[younited pay] contract start refused for order ' . $order->getIncrementId()
                . ' (payment method or state not eligible)'
            );
            $this->messageManager->addErrorMessage(__('Payment could not be started. Please try again later.'));

            return $this->resultRedirectFactory->create()->setPath('checkout/cart');
        }

        // A contract already started for this order is never replaced: the customer may have signed it
        $informations = $order->getPayment()->getAdditionalInformation();
        if (!empty($informations['Payment ID'])
            && ($informations['Payment Status'] ?? null) === Config::CREDIT_STATUS_TO_CONFIRME) {
            return $this->redirectToExistingContract($order, (string) $informations['Payment ID']);
        }

        $items = [];
        foreach ($order->getAllItems() as $item) {
            // Each product is sent once: through its parent, or through its children when the
            // parent price is calculated from them (dynamic bundle)
            $parentItem = $item->getParentItem();
            if ($parentItem) {
                if (!$parentItem->isChildrenCalculated()) {
                    continue;
                }
            } elseif ($item->isChildrenCalculated()) {
                continue;
            }

            $apiItem = new BasketItem();
            $qty = (float) $item->getQtyOrdered();
            $price = round((float) $item->getPriceInclTax(), 2);

            if ((int)$qty == $qty) {
                // Quantity is an integer
                $qty = (int)$qty;
            } else {
                $price = round($item->getPriceInclTax() * $qty, 2);
                $qty = 1;
            }

            $apiItem->setUnitPrice($price);
            $apiItem->setQuantity($qty);
            $apiItem->setItemName($item->getName());

            $items[] = $apiItem;
        }

        $cart = new Basket();
        $cart->setItems($items);
        $cart->setBasketAmount(round($order->getGrandTotal(), 2));

        $storeCode = $this->maturityHelper->getStore()->getCode();
        $storeName = $this->maturityHelper->getConfig(Information::XML_PATH_STORE_INFO_NAME);
        $merchantRef = $storeName ? $storeName : $storeCode; // Id du panier

        $context = new MerchantOrderContext();
        $context->setAgentEmailAddress($this->maturityHelper->getConfig('trans_email/ident_general/email'));
        $context->setChannel('ONLINE');
        $context->setMerchantReference($order->getIncrementId());
        // ShopCode is defined in YounitedPay Backoffice
        // $context->setShopCode(null);

        $merchantUrls = new MerchantUrls();
        $returnParams = [ReturnToken::PARAM => $this->returnToken->generate($order)];
        $merchantUrls->setOnApplicationFailedRedirectUrl($this->getContractUrl('failed', $returnParams));
        $merchantUrls->setOnApplicationSucceededRedirectUrl($this->getContractUrl('success', $returnParams));
        $merchantUrls->setOnGrantedWebhookUrl(
            $this->getContractUrl('success', ['order' => $orderId])
        );
        $merchantUrls->setOnCanceledWebhookUrl(
            $this->getContractUrl('webhook', ['action' => 'cancel', 'order' => $orderId])
        );
        $merchantUrls->setOnWithdrawnWebhookUrl(
            $this->getContractUrl('webhook', ['action' => 'withdrawn', 'order' => $orderId])
        );

        $address = $order->getBillingAddress();
        $phoneNumber = $this->normalizePhone((string) $address->getTelephone(), (string) $address->getCountryId());
        if ($phoneNumber === '') {
            // Younited asks the customer for the phone number when none is sent
            $this->logger->log(
                '[younited pay] phone number of order ' . $order->getIncrementId() . ' not in a usable format'
            );
        }

        $street = implode(', ', $order->getBillingAddress()->getStreet());

        $additionalAdress = '';
        if (mb_strlen($street, 'UTF-8') > 38) {
            $additionalAdress = mb_substr($street, 38, null, 'UTF-8') . ' ';
            $street = mb_substr($street, 0, 38, 'UTF-8');
        }

        $additionalAdress .= $address->getCompany();
        if (mb_strlen($additionalAdress, 'UTF-8') > 38) {
            $additionalAdress = mb_substr($additionalAdress, 0, 38, 'UTF-8');
        }

        $customerAddress = new Address();
        $customerAddress->setAdditionalAddress($additionalAdress);
        $customerAddress->setCity($address->getCity());
        $customerAddress->setCountryCode($address->getCountryId());
        $customerAddress->setPostalCode($address->getPostcode());
        $customerAddress->setStreetName($street);
        $customerAddress->setStreetNumber('');
        $customerAddress->setAdditionalAddress($additionalAdress);

        $customerInfo = new PersonalInformation();
        $customerInfo->setAddress($customerAddress);
        $customerInfo->setCellPhoneNumber($phoneNumber);
        $customerInfo->setEmailAddress($order->getCustomerEmail());
        $customerInfo->setFirstName($order->getCustomerFirstname());
        $customerInfo->setLastName($order->getCustomerLastname());
//        $customerInfo->setBirthDate($order->getCustomerDob());
//        $customerInfo->setGenderCode($order->getCustomerGender());

        $client = $this->client;
        $body = new InitializeContract();

        $body->setBasket($cart);
        $body->setMerchantOrderContext($context);
        $body->setMerchantUrls($merchantUrls);
        $body->setPersonalInformation($customerInfo);
        $allowedMaturities = $this->maturityHelper->getConfigValue(round($order->getGrandTotal(), 2), $order->getStoreId());
        $this->maturity = (int) $this->getRequest()->getParam('maturity');
        if (isset($allowedMaturities[$this->maturity]) === false) {
            return $this->redirectOnError($order, __('Selected maturity is not allowed for this order'));
        }
        $body->setRequestedMaturity((int) $this->maturity);

        $credentials = $this->maturityHelper->getApiCredentials($storeCode);
        $request = (new InitializeContractRequest());
        $request = $request->setModel($body);
        $this->logger->log('[younited pay] Create payment for order ' . $order->getIncrementId());

        $webhookUrl = $this->getContractUrl('notification', ['order' => $orderId]);
        $redirectUrl = $this->getContractUrl('validation', array_merge(['order' => $orderId], $returnParams));
        $this->totalAmount = round($order->getGrandTotal(), 2);

        $request = $this->convertOldRequest($request, $credentials['shopCode'], $webhookUrl, $redirectUrl);

        if ($credentials['mode'] == 'dev') {
            $request = $request->enableSandbox();
        }

        try {
            $response = $client->setCredential(
                $credentials['clientId'],
                $credentials['clientSecret']
            )->sendRequest($request);

            if ($response->getStatusCode() !== 200) {
                $this->logger->warning(sprintf(
                    '[younited pay] Initialize contract failed for order %s - status code: %s',
                    $order->getIncrementId(),
                    $response->getStatusCode()
                ));
                return $this->redirectOnError($order, __('Payment could not be started. Please try again later.'));
            }
        } catch (\Exception $e) {
            $this->logger->critical(
                '[younited pay] Initialize contract error for order ' . $order->getIncrementId(),
                ['exception' => $e]
            );
            return $this->redirectOnError($order, __('Payment could not be started. Please try again later.'));
        }

        /** @var \YounitedPaySDK\Model\ArrayCollection $result */
        $result = $response->getModel()->getArrayCopy();
        if (!isset($result["paymentId"]) || !isset($result["paymentLink"])) {
            $this->logger->warning(
                '[younited pay] Create payment for order ' . $order->getIncrementId()
                . ' - response without payment id or payment link'
            );
            return $this->redirectOnError($order, __('Payment could not be started. Please try again later.'));
        }

        $paymentApiResponse = $this->maturityHelper->getApiPaymentById($result["paymentId"], $storeCode);

        $contractRef = null;
        if (isset($paymentApiResponse['personalLoanPaymentDetails']['loanReference'])) {
            $contractRef = $paymentApiResponse['personalLoanPaymentDetails']['loanReference'];
        }
        if (isset($paymentApiResponse['splitPaymentDetails']['loanReference'])) {
            $contractRef = $paymentApiResponse['splitPaymentDetails']['loanReference'];
        }

        $date = $this->date->date();
        $informations = $order->getPayment()->getAdditionalInformation();
        $informations['Payment ID'] = $result["paymentId"];
        $informations['Contract Reference'] = $contractRef;
        $informations['API Version'] = PaymentApi::API_VERSION;
        $informations['Payment Status'] = Config::CREDIT_STATUS_TO_CONFIRME;
        $informations['Maturity'] = $this->maturity;
        $informations['Payment Date'] = $date;
        $informations['Payment Status updated on'] = $date;

        $order->getPayment()->setAdditionalInformation($informations)->save();
        // Lets the customer come back to this contract instead of starting a new one
        $session->setData(self::SESSION_CONTRACT_KEY, [
            'order_id' => (int) $order->getEntityId(),
            'reference' => (string) $result["paymentId"],
            'url' => (string) $result["paymentLink"],
        ]);

        $order
            ->addStatusHistoryComment(
                __(
                    'Younited Credit transaction started. Reference: %1',
                    $informations['Payment ID']
                )
            )
            ->setIsCustomerNotified(false)
            ->save();

        return $this->resultRedirectFactory->create()
            ->setRefererUrl($this->urlBuilder->getUrl('younited/contract/cancel'))
            ->setUrl($result["paymentLink"]);
    }

    private function convertOldRequest($oldRequest, $shopCode, $webhookUrl, $redirectUrl, $apiVersion = '2025-01-01')
    {
        $technicalInformation = (new TechnicalInformation())
            ->setWebhookNotificationUrl($webhookUrl)
            ->setApiVersion($apiVersion);

        $customExperience = (new CustomExperience())
            ->setCustomerRedirectUrl($redirectUrl);

        /** @var PostPaymentsRequest $adapter */
        $adapter = (new PostPaymentAdapter())
            ->setShopCode($shopCode)
            ->setType('PersonalLoan')
            ->setInstallmentCount($this->maturity)
            ->setPurchaseAmount($this->totalAmount)
            ->setTechnicalInformation($technicalInformation)
            ->setCustomExperience($customExperience)
            ->convertInitializeContract($oldRequest);

        return $adapter;
    }

    /**
     * Get contract URL
     *
     * @param string $controller
     * @param array $params
     *
     * @return string
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function getContractUrl($controller, $params = [])
    {
        return $this->maturityHelper->getStore()->getUrl('younited/contract/' . $controller, $params);
    }

    /**
     * Send the customer back to the contract already started for the order
     *
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     * @param string $contractReference
     *
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    private function redirectToExistingContract(\Magento\Sales\Api\Data\OrderInterface $order, string $contractReference)
    {
        $stored = $this->getOnepage()->getCheckout()->getData(self::SESSION_CONTRACT_KEY);
        if (is_array($stored)
            && (int) ($stored['order_id'] ?? 0) === (int) $order->getEntityId()
            && ($stored['reference'] ?? null) === $contractReference
            && !empty($stored['url'])
        ) {
            return $this->resultRedirectFactory->create()->setUrl($stored['url']);
        }

        $this->logger->warning(
            '[younited pay] contract start refused for order ' . $order->getIncrementId()
            . ' - contract ' . $contractReference . ' already started'
        );
        $this->messageManager->addErrorMessage(
            __('A Younited Pay payment is already in progress for this order.')
        );

        return $this->resultRedirectFactory->create()->setPath('checkout/cart');
    }

    /**
     * Redirection on error
     *
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     * @param \Magento\Framework\Phrase $message
     */
    public function redirectOnError(\Magento\Sales\Api\Data\OrderInterface $order, \Magento\Framework\Phrase $message)
    {
        $this->messageManager->addErrorMessage($message);
        $quote = $this->cartRepository->get($order->getQuoteId());
        $quote->setIsActive(true);
        $this->cartRepository->save($quote);
        $this->getOnepage()->getCheckout()->replaceQuote($quote)->unsLastRealOrderId();

        if ($this->isPhoneError === false) {
            try {
                $this->orderManagement->cancel($order->getEntityId());
            } catch (\Exception $e) {
                // Do nothing
                $this->messageManager->addErrorMessage(__('Cannot cancel order.'));
            }
        }

        return $this->resultRedirectFactory->create()->setPath('checkout/cart');
    }

    /**
     * Billing phone number in international (E.164) format, or an empty string when it cannot be used
     *
     * National numbers are converted with the calling code of the billing country.
     *
     * @param string $phone
     * @param string $countryId
     *
     * @return string
     */
    private function normalizePhone(string $phone, string $countryId)
    {
        $phone = (string) preg_replace('/[\s.\-()\/]/', '', $phone);
        if (strpos($phone, '00') === 0) {
            $phone = '+' . substr($phone, 2);
        }

        $countryId = strtoupper($countryId);
        if ($phone !== '' && $phone[0] !== '+' && isset(self::COUNTRY_CALLING_CODES[$countryId])) {
            if (in_array($countryId, self::TRUNK_PREFIX_COUNTRIES, true) && $phone[0] === '0') {
                $phone = substr($phone, 1);
            }
            $phone = '+' . self::COUNTRY_CALLING_CODES[$countryId] . $phone;
        }

        return preg_match('/^\+[1-9]\d{7,14}$/', $phone) ? $phone : '';
    }
}
