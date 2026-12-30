<?php
/*************************************************************************************/
/*      This file is part of the module AdminOrderCreation                           */
/*                                                                                   */
/*      For the full copyright and license information, please view the LICENSE.txt  */
/*      file that was distributed with this source code.                             */
/*************************************************************************************/

namespace AdminOrderCreation\Controller;

use AdminOrderCreation\AdminOrderCreation;
use AdminOrderCreation\Form\OrderCreateForm;
use AdminOrderCreation\Service\CustomerPortfolio;
use AdminOrderCreation\Util\Calc;
use AdminOrderCreation\Util\OrderStatusUpdater;
use AdminOrderCreation\Util\CriteriaSearchTrait;
use CreditNote\Model\CreditNote;
use CreditNote\Model\CreditNoteAddress;
use CreditNote\Model\CreditNoteDetail;
use CreditNote\Model\CreditNoteQuery;
use CreditNote\Model\CreditNoteStatusQuery;
use CreditNote\Model\CreditNoteTypeQuery;
use CreditNote\Model\OrderCreditNote;
use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Propel\Runtime\Propel;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Thelia\Controller\Admin\BaseAdminController;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Exception\TokenAuthenticationException;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Core\Template\ParserContext;
use Thelia\Model\AddressQuery;
use Thelia\Model\Cart;
use Thelia\Model\CountryQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\CustomerTitleQuery;
use Thelia\Model\Map\CustomerTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Map\AddressTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Map\ProductI18nTableMap;
use AdminOrderCreation\Model\Order;
use Symfony\Component\Form\Form;
use Thelia\Model\Lang;
use Thelia\Model\OrderAddress;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductAttributeCombination;
use Thelia\Model\OrderProductTax;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductI18n;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\TaxRuleI18n;
use Thelia\Model\TaxRuleQuery;
use Thelia\Module\BaseModule;
use Thelia\Tools\I18n;
use Thelia\Tools\MoneyFormat;
use Thelia\Tools\URL;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;


#[Route('/admin/admin-order-creation/ajax', name: 'admin_order_creation_ajax')]
class OrderController extends BaseAdminController
{
    use CriteriaSearchTrait;

    public function __construct(private readonly CustomerPortfolio $portfolio)
    {
    }

    #[Route('/modal/create', name: '_create', methods: 'POST')]
    public function ajaxModalCreateAction(
        Request $request,
        ParserContext $parserContext,
        EventDispatcherInterface $eventDispatcher,
        RequestStack $requestStack,
        Environment $twig,
        #[Autowire(service: LoopExecutor::class)]
        LoopExecutor $loopExecutor
    )
    {
        if (null !== $response = $this->checkAuth(AdminResources::ORDER, [], AccessManager::CREATE)) {
            return $response;
        }

        // Opening and refreshing the window only compute an order in memory; creating it
        // writes one, so that request has to carry the token the window was rendered with.
        if ('create' === ($request->request->all(OrderCreateForm::getName())['action'] ?? null)) {
            try {
                $this->getTokenProvider()->checkRequestToken($request);
            } catch (TokenAuthenticationException) {
                return new Response(
                    $this->getTranslator()->trans('Invalid security token, please reload the page.', [], AdminOrderCreation::DOMAIN_NAME),
                    Response::HTTP_FORBIDDEN
                );
            }
        }

        $order = new Order();

        $order->setLang($this->getLang());

        $form = $this->createForm(OrderCreateForm::getName(), FormType::class, [], ['csrf_protection' => false]);

        $formValidate = $this->validateForm($form, 'post');

        $this->assertWithinPortfolio($formValidate);

        $this->performOrder($order, $formValidate, $requestStack, $loopExecutor);

        $parserContext->addForm($form);

        $errorMessage = [];
        foreach ($formValidate->getErrors() as $error) {
            $errorMessage[] = $error->getMessage();
        }

        if (count($errorMessage)) {
            $form->setErrorMessage(implode('<br/>', $errorMessage));
        }

        if (!$form->hasError() && 'create' === $formValidate->get('action')->getData()) {
            $con = Propel::getServiceContainer()->getWriteConnection(OrderTableMap::DATABASE_NAME);

            // use transaction because $criteria could contain info
            // for more than one table (I guess, conceivably)
            $con->beginTransaction();

            try {
                $cart = new Cart();

                $cart->save();

                $order->setCartId($cart->getId());

                // on passe par le statut par défault
                $order->setOrderStatus(
                    OrderStatusQuery::create()->findOneById(1)
                );

                $order->save();

                $this->performCreditNote($order, $formValidate);

                $orderStatusId = $formValidate->get('status_id')->getData();

                if ((int) $orderStatusId >= 2) {
                    if ((int) AdminOrderCreation::getConfigValue(AdminOrderCreation::CONFIG_KEY_INVOICE_REF_TYPE) === 0) {
                        // pour retirer les stocks et générer la référence facture : l'événement part du statut
                        // courant, c'est le cœur qui pose le nouveau statut (sinon il ne voit aucun changement)
                        (new OrderStatusUpdater($eventDispatcher))->update($order, 2);
                    } else { // dans le cas d'une facturation à par
                        $order->setInvoiceRef((int) AdminOrderCreation::getConfigValue(AdminOrderCreation::CONFIG_KEY_INVOICE_REF_INCREMENT));

                        AdminOrderCreation::setConfigValue(
                            AdminOrderCreation::CONFIG_KEY_INVOICE_REF_INCREMENT,
                            (int) AdminOrderCreation::getConfigValue(AdminOrderCreation::CONFIG_KEY_INVOICE_REF_INCREMENT) + 1
                        );

                        $order->setOrderStatus(
                            OrderStatusQuery::create()->findOneById(2)
                        );
                        $order->save();
                    }
                }

                if ((int) $orderStatusId > 2) {
                    (new OrderStatusUpdater($eventDispatcher))->update($order, (int) $orderStatusId);
                }

                $order->save();

                $con->commit();
            } catch (\Exception $e) {
                $con->rollBack();
                throw $e;
            }
        }

        if ($order->getId()) {
            if ($this->useTwigBackOffice()) {
                return new Response($twig->render(
                    '@AdminOrderCreationModule/backOffice/default-twig/AdminOrderCreation/order-create-modal-success.html.twig',
                    ['order' => $order]
                ));
            }

            return $this->render('admin-order-creation/ajax/order-create-modal-success', [
                'order' => $order
            ]);
        }

        if ($this->useTwigBackOffice()) {
            return new Response($twig->render(
                '@AdminOrderCreationModule/backOffice/default-twig/AdminOrderCreation/order-create-modal.html.twig',
                $this->buildModalContext($order, $formValidate, $request, $errorMessage)
                    + ['csrfToken' => $this->getTokenProvider()->assignToken()]
            ));
        }

        return $this->render('admin-order-creation/ajax/order-create-modal', [
            'order' => $order,
            'hasCreditNoteModule' => $this->hasCreditNoteModule(),
            'configNewCreditNoteStatusId' => AdminOrderCreation::getConfigValue(AdminOrderCreation::CONFIG_KEY_DEFAULT_NEW_CREDIT_NOTE_STATUS_ID),
            'configNewCreditNoteTypeId' => AdminOrderCreation::getConfigValue(AdminOrderCreation::CONFIG_KEY_DEFAULT_NEW_CREDIT_NOTE_TYPE_ID),
            'configPayedOrderMinimumStatusId' => AdminOrderCreation::getConfigValue(AdminOrderCreation::CONFIG_KEY_PAYED_ORDER_MINIMUM_STATUS_ID),
            'csrfToken' => $this->getTokenProvider()->assignToken(),
        ]);
    }

    /**
     * The default-twig back-office cannot render the legacy Smarty fragments:
     * BaseAdminController::render() resolves its parser against the active admin
     * template only, so the choice is made here, on the same criterion.
     */
    protected function useTwigBackOffice(): bool
    {
        $adminTemplate = $this->templateHelper->getActiveAdminTemplate();

        foreach ($this->parserResolver->getParsers() as $parser) {
            if ('html.twig' === $parser->getFileExtension()) {
                if (!$parser->supportTemplateRender($adminTemplate->getAbsolutePath(), 'base')) {
                    return false;
                }

                // The fragment is rendered by Twig directly, not by BaseAdminController::render(): without a template
                // definition on the parser, hook() dispatches "hook..<name>" and no module hook is ever called.
                $parser->setTemplateDefinition($adminTemplate);

                return true;
            }
        }

        return false;
    }

    /**
     * @param Request $request
     * @return JsonResponse
     * @throws \Propel\Runtime\Exception\PropelException
     */
    #[Route('/search/customer', name: '_customer', methods: ['GET'])]
    public function ajaxSearchCustomerAction(RequestStack $requestStack)
    {
        if (null !== $response = $this->checkAuth(AdminResources::ORDER, [], AccessManager::CREATE)) {
            return $response;
        }

        $customerQuery = CustomerQuery::create()
            ->innerJoinAddress()
            ->groupById()
            ->limit(20);

        $this->portfolio->restrict($customerQuery, CustomerTableMap::COL_ID);

        $request = $requestStack->getCurrentRequest();

        $this->whereConcatRegex($customerQuery, [
            'customer.REF',
            'customer.FIRSTNAME',
            'customer.LASTNAME',
            'customer.EMAIL',
            'address.COMPANY',
            'address.PHONE'
        ], $request->attributes->get('q', $request->query->get('q', $request->request->get('q'))));

        $customerQuery
            ->withColumn(AddressTableMap::COL_COMPANY, 'COMPANY')
            ->withColumn(AddressTableMap::COL_ADDRESS1, 'ADDRESS')
            ->withColumn(AddressTableMap::COL_CITY, 'CITY')
            ->withColumn(AddressTableMap::COL_ZIPCODE, 'ZIPCODE')
            ->withColumn(AddressTableMap::COL_PHONE, 'PHONE');

        $customers = $customerQuery->find();

        $json = [
            'incomplete_results' => count($customers) ? false : true,
            'items' => []
        ];

        /** @var Customer $customer */
        foreach ($customers as $customer) {
            $json['items'][] = [
                'id' => $customer->getId(),
                'company' => $customer->getVirtualColumn('COMPANY'),
                'firstname' => $customer->getFirstname(),
                'lastname' => $customer->getLastname(),
                'ref' => $customer->getRef(),
                'address' => $this->formatAddress($customer)
            ];
        }

        return new JsonResponse($json);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     * @throws \Propel\Runtime\Exception\PropelException
     */
    #[Route('/search/product', name: '_product', methods: ['GET'])]
    public function ajaxSearchProductAction(RequestStack $requestStack)
    {
        if (null !== $response = $this->checkAuth(AdminResources::ORDER, [], AccessManager::CREATE)) {
            return $response;
        }

        $productQuery = ProductQuery::create();

        $request = $requestStack->getCurrentRequest();

        $productQuery->useI18nQuery(
            $request->getSession()->getAdminEditionLang()->getLocale()
        );

        $productQuery
            ->withColumn(ProductI18nTableMap::COL_TITLE, 'TITLE');

        $this->whereConcatRegex($productQuery, array(
            'product.REF',
            'product_i18n.TITLE'
        ), $request->attributes->get('q', $request->query->get('q', $request->request->get('q'))));

        $productQuery->setLimit(10);

        $products = $productQuery->find();

        $json = [
            'incomplete_results' => count($products) ? false : true,
            'items' => []
        ];

        /** @var Product $product */
        foreach ($products as $product) {
            $json['items'][] = [
                'id' => $product->getId(),
                'ref' => $product->getRef(),
                'title' => $product->getVirtualColumn('TITLE')
            ];
        }

        return new JsonResponse($json);
    }

    protected function hasCreditNoteModule()
    {
        return class_exists('\CreditNote\CreditNote');
    }

    /**
     * Builds the whole view data of the Twig modal fragment. Each block reproduces
     * one of the Smarty {loop} of admin-order-creation/ajax/order-create-modal.html.
     */
    protected function buildModalContext(Order $order, Form $form, Request $request, array $errorMessages)
    {
        $locale = $this->getLang()->getLocale();
        $moneyFormat = MoneyFormat::getInstance($request);
        $customer = $order->getCustomer();

        // {loop type="currency"}
        $selectedCurrencyId = (int) $form->get('currency_id')->getData();
        $currencies = [];
        foreach (CurrencyQuery::create()->filterByVisible(1)->orderByPosition()->find() as $currency) {
            if (!$selectedCurrencyId && $currency->getByDefault()) {
                $selectedCurrencyId = $currency->getId();
            }
            $currencies[] = [
                'id' => $currency->getId(),
                'symbol' => $currency->getSymbol(),
            ];
        }

        // {loop type="country"} (shared by the top select and both address selects)
        $countries = [];
        $defaultCountryId = 0;
        foreach (CountryQuery::create()->filterByVisible(1)->orderById()->joinWithI18n($locale)->find() as $country) {
            if ($country->getByDefault()) {
                $defaultCountryId = $country->getId();
            }
            $countries[] = [
                'id' => $country->getId(),
                'title' => $this->translatedText($country, 'getTitle', $locale),
            ];
        }
        $selectedCountryId = ((int) $form->get('country_id')->getData()) ?: $defaultCountryId;

        // {loop type="order-status"}
        $ignoreStatus = (bool) $form->get('credit_note_id')->getData();
        $minimumStatusId = (int) AdminOrderCreation::getConfigValue(AdminOrderCreation::CONFIG_KEY_PAYED_ORDER_MINIMUM_STATUS_ID);
        $statuses = [];
        foreach (OrderStatusQuery::create()->orderByPosition()->find() as $status) {
            if ($ignoreStatus && $status->getId() < $minimumStatusId) {
                continue;
            }
            $statuses[] = [
                'id' => $status->getId(),
                'label' => $this->translatedText($status, 'getTitle', $locale) ?: $status->getCode(),
                'color' => $status->getColor(),
                'selected' => $status->getId() === (int) $order->getStatusId(),
            ];
        }

        // {loop type="address" customer=...}
        $addresses = [];
        if (null !== $customer) {
            foreach (AddressQuery::create()->filterByCustomerId($customer->getId())->find() as $address) {
                $addresses[] = [
                    'id' => $address->getId(),
                    'firstname' => $address->getFirstname(),
                    'lastname' => $address->getLastname(),
                    'address1' => $address->getAddress1(),
                    'city' => $address->getCity(),
                    'zipcode' => $address->getZipcode(),
                ];
            }
        }

        // {loop type="title"}
        $titles = [];
        foreach (CustomerTitleQuery::create()->orderByPosition()->find() as $title) {
            $titles[] = [
                'id' => $title->getId(),
                'long' => $this->translatedText($title, 'getLong', $locale),
            ];
        }

        // {loop type="tax-rule"} (default loop order is alphabetical on the i18n title)
        $taxRules = [];
        foreach (TaxRuleQuery::create()->find() as $taxRule) {
            $taxRules[] = [
                'id' => $taxRule->getId(),
                'title' => $this->translatedText($taxRule, 'getTitle', $locale),
            ];
        }
        usort($taxRules, static function (array $a, array $b) {
            return strcasecmp($a['title'], $b['title']);
        });

        // product lines, keyed like the submitted product_id collection
        $productIds = $form->get('product_id')->getData() ?: [];
        $productLineMaxKey = 0;
        foreach (array_keys($productIds) as $key) {
            $productLineMaxKey = max($productLineMaxKey, (int) $key);
        }

        $productLines = [];
        foreach ($order->getOrderProducts() as $key => $orderProduct) {
            $productLines[] = $this->buildProductLine((int) $key, $orderProduct, $locale);
        }

        $orderCurrencyId = $order->getCurrency()->getId();

        return array_merge([
            'errorMessages' => $errorMessages,
            'currencies' => $currencies,
            'selectedCurrencyId' => $selectedCurrencyId,
            'countries' => $countries,
            'selectedCountryId' => $selectedCountryId,
            'statuses' => $statuses,
            'customer' => null !== $customer ? [
                'id' => $customer->getId(),
                'ref' => $customer->getRef(),
                'firstname' => $customer->getFirstname(),
                'lastname' => $customer->getLastname(),
            ] : null,
            'deliveryModules' => $this->buildModuleOptions(BaseModule::DELIVERY_MODULE_TYPE, (int) $form->get('delivery_module_id')->getData(), $locale),
            'paymentModules' => $this->buildModuleOptions(BaseModule::PAYMENT_MODULE_TYPE, (int) $form->get('payment_module_id')->getData(), $locale),
            'addresses' => $addresses,
            'invoiceAddressId' => (int) $form->get('invoice_address_id')->getData(),
            'deliveryAddressId' => (int) $form->get('delivery_address_id')->getData(),
            'titles' => $titles,
            'invoiceAddress' => $this->buildAddressFormValues($form, 'invoice_address', $defaultCountryId),
            'deliveryAddress' => $this->buildAddressFormValues($form, 'delivery_address', $defaultCountryId),
            'productLineMaxKey' => $productLineMaxKey,
            'productLines' => $productLines,
            'shippingPrice' => (string) $form->get('shipping_price')->getData(),
            'shippingPriceWithTax' => (string) $form->get('shipping_price_with_tax')->getData(),
            'taxRules' => $taxRules,
            'selectedShippingTaxRuleId' => (int) $form->get('shipping_tax_rule_id')->getData(),
            'reduction' => (string) $form->get('reduction')->getData(),
            'reductionType' => ((int) $form->get('reduction_type')->getData()) ?: 1,
            'hasCreditNoteModule' => $this->hasCreditNoteModule(),
            'totals' => [
                'withoutTax' => $moneyFormat->formatByCurrency((float) $order->getTotalAmountWithoutTax(), null, null, null, $orderCurrencyId),
                'tax' => $moneyFormat->formatByCurrency((float) ($order->getTotalAmountWithTax() - $order->getTotalAmountWithoutTax()), null, null, null, $orderCurrencyId),
                'withTax' => $moneyFormat->formatByCurrency((float) $order->getTotalAmountWithTax(), null, null, null, $orderCurrencyId),
            ],
        ], $this->buildCreditNoteContext($order, $form, $moneyFormat, $locale));
    }

    /**
     * Reproduces the {loop type="module"} selects (module_type filter, active only).
     */
    protected function buildModuleOptions($type, $selectedId, $locale)
    {
        $options = [];
        foreach (ModuleQuery::create()->filterByType($type)->filterByActivate(1)->orderByPosition()->find() as $module) {
            $options[] = [
                'id' => $module->getId(),
                'title' => $this->translatedText($module, 'getTitle', $locale) ?: $module->getCode(),
                'selected' => $module->getId() === $selectedId,
            ];
        }

        return $options;
    }

    protected function buildAddressFormValues(Form $form, $prefix, $defaultCountryId)
    {
        return [
            'titleId' => (int) $form->get($prefix . '_title')->getData(),
            'firstname' => (string) $form->get($prefix . '_firstname')->getData(),
            'lastname' => (string) $form->get($prefix . '_lastname')->getData(),
            'company' => (string) $form->get($prefix . '_company')->getData(),
            'address1' => (string) $form->get($prefix . '_address1')->getData(),
            'address2' => (string) $form->get($prefix . '_address2')->getData(),
            'zipcode' => (string) $form->get($prefix . '_zipcode')->getData(),
            'city' => (string) $form->get($prefix . '_city')->getData(),
            'countryId' => ((int) $form->get($prefix . '_country_id')->getData()) ?: $defaultCountryId,
            'phone' => (string) $form->get($prefix . '_phone')->getData(),
            'cellphone' => (string) $form->get($prefix . '_cellphone')->getData(),
        ];
    }

    /**
     * Reproduces the {loop type="credit-note"} / "credit-note-status" / "credit-note-type"
     * blocks. The CreditNote module is optional: everything stays behind the class guard.
     */
    protected function buildCreditNoteContext(Order $order, Form $form, MoneyFormat $moneyFormat, $locale)
    {
        $context = [
            'creditNotes' => [],
            'selectedCreditNote' => null,
            'creditNoteStatuses' => [],
            'creditNoteTypes' => [],
        ];

        $customer = $order->getCustomer();

        if (!$this->hasCreditNoteModule() || null === $customer) {
            return $context;
        }

        $selectedCreditNoteId = (int) $form->get('credit_note_id')->getData();
        $selectedCreditNote = null;

        $creditNotes = CreditNoteQuery::create()
            ->filterByCustomerId($customer->getId())
            ->useCreditNoteStatusQuery()
                ->filterByInvoiced(true)
                ->filterByUsed(false)
            ->endUse()
            ->find();

        foreach ($creditNotes as $creditNote) {
            if ($creditNote->getId() === $selectedCreditNoteId) {
                $selectedCreditNote = $creditNote;
            }

            $context['creditNotes'][] = [
                'id' => $creditNote->getId(),
                'ref' => $creditNote->getRef(),
                'invoiceRef' => $creditNote->getInvoiceRef(),
                'amount' => $moneyFormat->formatByCurrency((float) $creditNote->getTotalPriceWithTax(), null, null, null, $creditNote->getCurrencyId()),
                'selected' => $creditNote->getId() === $selectedCreditNoteId,
            ];
        }

        if (null === $selectedCreditNote) {
            return $context;
        }

        $creditNoteCurrencyId = $selectedCreditNote->getCurrencyId();
        $rawDiff = $order->getTotalAmountWithTax() - (float) $selectedCreditNote->getTotalPriceWithTax();

        $context['selectedCreditNote'] = [
            'ref' => $selectedCreditNote->getRef(),
            'amount' => $moneyFormat->formatByCurrency((float) $selectedCreditNote->getTotalPriceWithTax(), null, null, null, $creditNoteCurrencyId),
            'diffAmount' => round($rawDiff, 2),
            'diffFormatted' => $moneyFormat->formatByCurrency(abs($rawDiff), null, null, null, $creditNoteCurrencyId),
        ];

        if (round($rawDiff, 2) < 0) {
            $selectedStatusId = ((int) $form->get('credit_note_status_id')->getData())
                ?: (int) AdminOrderCreation::getConfigValue(AdminOrderCreation::CONFIG_KEY_DEFAULT_NEW_CREDIT_NOTE_STATUS_ID);

            foreach (CreditNoteStatusQuery::create()->filterByInvoiced(true)->orderByPosition()->find() as $creditNoteStatus) {
                $context['creditNoteStatuses'][] = [
                    'id' => $creditNoteStatus->getId(),
                    'label' => $this->translatedText($creditNoteStatus, 'getTitle', $locale) ?: $creditNoteStatus->getCode(),
                    'color' => $creditNoteStatus->getColor(),
                    'selected' => $creditNoteStatus->getId() === $selectedStatusId,
                ];
            }

            $selectedTypeId = ((int) $form->get('credit_note_type_id')->getData())
                ?: (int) AdminOrderCreation::getConfigValue(AdminOrderCreation::CONFIG_KEY_DEFAULT_NEW_CREDIT_NOTE_TYPE_ID);

            foreach (CreditNoteTypeQuery::create()->orderByPosition()->find() as $creditNoteType) {
                $context['creditNoteTypes'][] = [
                    'id' => $creditNoteType->getId(),
                    'label' => $this->translatedText($creditNoteType, 'getTitle', $locale) ?: $creditNoteType->getCode(),
                    'color' => $creditNoteType->getColor(),
                    'selected' => $creditNoteType->getId() === $selectedTypeId,
                ];
            }
        }

        return $context;
    }

    /**
     * Reproduces the per-line Smarty {loop}s of include/product-line.html:
     * product_sale_elements (per id and per product), product, attribute_combination.
     */
    protected function buildProductLine($key, OrderProduct $orderProduct, $locale)
    {
        $line = [
            'key' => $key,
            'productId' => null,
            'productRef' => '',
            'productTitle' => '',
            'taxRuleId' => null,
            'pseOptions' => [],
            'selectedPseId' => null,
            'priceWithoutTax' => '0.000000',
            'priceWithTax' => '0.000000',
            'quantity' => (int) $orderProduct->getQuantity(),
            'totalWithoutTax' => '0.000000',
            'totalWithTax' => '0.000000',
        ];

        $currentPse = $orderProduct->getProductSaleElementsId()
            ? ProductSaleElementsQuery::create()->findPk($orderProduct->getProductSaleElementsId())
            : null;

        if (null === $currentPse) {
            return $line;
        }

        $product = $currentPse->getProduct();

        $line['productId'] = $product->getId();
        $line['productRef'] = $product->getRef();
        $line['productTitle'] = $this->translatedText($product, 'getTitle', $locale);
        $line['taxRuleId'] = $product->getTaxRuleId();

        $firstPseId = null;
        $hasCombinations = false;
        $pseOptions = [];

        $productSaleElements = ProductSaleElementsQuery::create()
            ->filterByProductId($product->getId())
            ->orderById()
            ->find();

        foreach ($productSaleElements as $productSaleElement) {
            if (null === $firstPseId) {
                $firstPseId = $productSaleElement->getId();
            }

            $labels = [];
            foreach ($productSaleElement->getAttributeCombinations() as $attributeCombination) {
                $labels[] = $this->translatedText($attributeCombination->getAttribute(), 'getTitle', $locale)
                    . ' : '
                    . $this->translatedText($attributeCombination->getAttributeAv(), 'getTitle', $locale);
            }

            if (count($labels)) {
                $hasCombinations = true;
            }

            $pseOptions[] = [
                'id' => $productSaleElement->getId(),
                'label' => implode(', ', $labels),
                'quantity' => $productSaleElement->getQuantity(),
                'ref' => $productSaleElement->getRef(),
                'color' => $productSaleElement->getQuantity() > 0 ? '#e6ffe6' : '#ffe6e6',
            ];
        }

        $selectedPseId = $orderProduct->getProductSaleElementsId() ?: $firstPseId;

        foreach ($pseOptions as &$pseOption) {
            $pseOption['selected'] = $pseOption['id'] === $selectedPseId;
        }
        unset($pseOption);

        $line['selectedPseId'] = $selectedPseId;
        $line['pseOptions'] = $hasCombinations ? $pseOptions : [];

        $priceWithoutTax = $orderProduct->getWasInPromo()
            ? (float) $orderProduct->getPromoPrice()
            : (float) $orderProduct->getPrice();

        $taxes = 0.0;
        foreach ($orderProduct->getOrderProductTaxes() as $orderProductTax) {
            $taxes += $orderProduct->getWasInPromo()
                ? (float) $orderProductTax->getPromoAmount()
                : (float) $orderProductTax->getAmount();
        }

        $quantity = (int) $orderProduct->getQuantity();

        $line['priceWithoutTax'] = number_format($priceWithoutTax, 6, '.', '');
        $line['priceWithTax'] = number_format($priceWithoutTax + $taxes, 6, '.', '');
        $line['totalWithoutTax'] = number_format($priceWithoutTax * $quantity, 6, '.', '');
        $line['totalWithTax'] = number_format(($priceWithoutTax + $taxes) * $quantity, 6, '.', '');

        return $line;
    }

    protected function performOrder(
        Order $order,
        Form $formValidate,
        RequestStack $requestStack,
        LoopExecutor $loopExecutor
    )
    {
        $this
            ->performCurrency($order, $formValidate)
            ->performOrderStatus($order, $formValidate)
            ->performCustomer($order, $formValidate)
            ->performInvoiceAddress($order, $formValidate)
            ->performDeliveryAddress($order, $formValidate)
            ->performProducts($order, $formValidate, $requestStack, $loopExecutor)
            ->performShipping($order, $formValidate)
            ->performGlobalReduction($order, $formValidate)
            ->performPaymentModule($order, $formValidate)
            ->performDeliveryModule($order, $formValidate)
        ;

        return $this;
    }

    protected function performPaymentModule(Order $order, Form $form)
    {
        $paymentModuleId = (int) $form->get('payment_module_id')->getData();

        $order->setPaymentModuleId($paymentModuleId);

        if ($paymentModuleId <= 0 && 'create' === $form->get('action')->getData()) {
            $form->addError(
                new FormError($this->getTranslator()->trans('Please select a payment module', [], AdminOrderCreation::DOMAIN_NAME))
            );
        }

        return $this;
    }

    protected function performDeliveryModule(Order $order, Form $form)
    {
        $deliveryModuleId = (int) $form->get('delivery_module_id')->getData();

        $order->setDeliveryModuleId($deliveryModuleId);

        return $this;
    }

    protected function performShipping(Order $order, Form $form)
    {
        $price = (float) $form->get('shipping_price')->getData();

        $priceWithTax = (float) $form->get('shipping_price_with_tax')->getData();

        $order->setPostage($priceWithTax);
        $order->setPostageTax($priceWithTax - $price);

        return $this;
    }

    protected function performGlobalReduction(Order $order, Form $form)
    {
        $reduction = (float) $form->get('reduction')->getData();

        $reductionType = (int) $form->get('reduction_type')->getData();

        $total = $order->getTotalAmountWithTax(false);

        $afterDiscount = Calc::reduction(
            $reduction,
            $reductionType,
            $total,
            1
        );

        $order->setDiscount(-($afterDiscount - $total));

        return $this;
    }

    protected function performCurrency(Order $order, Form $form)
    {
        /** @var int $currencyId */
        $currencyId = $form->get('currency_id')->getData();

        if (empty($currencyId) || null === $currency = CurrencyQuery::create()->findPk($currencyId)) {
            $currency = CurrencyQuery::create()->findOneByByDefault(true);
        }

        $order->setCurrency($currency);
        $order->setCurrencyRate($currency->getRate());

        return $this;
    }

    protected function getCountry(Form $form)
    {
        /** @var int $countryId */
        $countryId = $form->get('country_id')->getData();

        if (!empty($countryId) && $country = CountryQuery::create()->findPk($countryId)) {
            return $country;
        }

        return CountryQuery::create()->filterByByDefault(true)->findOne();
    }

    protected function performOrderStatus(Order $order, Form $form)
    {
        if (null !== $statusId = $form->get('status_id')->getData()) {
            $order->setOrderStatus(
                OrderStatusQuery::create()->findOneById((int) $statusId)
            );
        } else {
            $order->setOrderStatus(
                OrderStatusQuery::create()->findOneById(1)
            );
        }

        return $this;
    }

    /**
     * The window only proposes customers of the portfolio, but the ids it posts are checked again: the customer,
     * the owners of the picked addresses and of the credit note. One out of reach answers as a missing one.
     */
    protected function assertWithinPortfolio(Form $form): void
    {
        $customerIds = [$form->get('customer_id')->getData()];

        foreach (['invoice_address_id', 'delivery_address_id'] as $field) {
            if ($addressId = (int) $form->get($field)->getData()) {
                $customerIds[] = AddressQuery::create()->findPk($addressId)?->getCustomerId();
            }
        }

        if ($this->hasCreditNoteModule() && $creditNoteId = (int) $form->get('credit_note_id')->getData()) {
            $customerIds[] = CreditNoteQuery::create()->findPk($creditNoteId)?->getCustomerId();
        }

        foreach ($customerIds as $customerId) {
            if (null !== $customerId && !$this->portfolio->reaches((int) $customerId)) {
                throw new NotFoundHttpException('Customer not found');
            }
        }
    }

    protected function performCustomer(Order $order, Form $form)
    {
        if (null !== $customerId = $form->get('customer_id')->getData()) {
            $customer = CustomerQuery::create()->findOneById((int) $customerId);

            $order->setCustomer($customer);

            // The titles of the order lines, the e-mails and the PDF follow the language of the order.
            if (null !== $customer) {
                $order->setLang($customer->getCustomerLang());
            }
        }

        if (null === $customerId && 'create' === $form->get('action')->getData()) {
            $form->addError(
                new FormError($this->getTranslator()->trans('Please select a customer', [], AdminOrderCreation::DOMAIN_NAME))
            );
        }

        return $this;
    }

    protected function performCreditNote(Order $order, Form $form)
    {
        if (!$this->hasCreditNoteModule()) {
            return $this;
        }

        $action = $form->get('action')->getData();

        $creditNoteId = $form->get('credit_note_id')->getData();

        $creditNoteStatusId = $form->get('credit_note_status_id')->getData();

        $creditNoteTypeId = $form->get('credit_note_type_id')->getData();

        if ($creditNoteId && $action === 'create') {
            /** @var CreditNote $creditNote */
            $creditNote = CreditNoteQuery::create()
                ->filterById($creditNoteId)
                ->useCreditNoteStatusQuery()
                    ->filterByUsed(false)
                    ->filterByInvoiced(true)
                ->endUse()
                ->findOne();

            if (null === $creditNote) {
                $form->addError(
                    new FormError($this->getTranslator()->trans('Please select a valid credit note', [], AdminOrderCreation::DOMAIN_NAME))
                );
            }

            $orderCreditNote = (new OrderCreditNote())
                ->setOrderId($order->getId())
                ->setCreditNoteId($creditNote->getId());

            if (round($order->getTotalAmountWithTax() - $creditNote->getTotalPriceWithTax(), 2) > 0) { // cas crédit note plus petit
                $orderCreditNote->setAmountPrice($creditNote->getTotalPriceWithTax());
            } elseif (round($order->getTotalAmountWithTax() - $creditNote->getTotalPriceWithTax(), 2) < 0) { // cas crédit note plus grand
                $orderCreditNote->setAmountPrice($order->getTotalAmountWithTax());

                // copy address
                $lastInvoiceAddress = $creditNote->getCreditNoteAddress();
                $invoiceAddress = (new CreditNoteAddress())
                    ->setFirstname($lastInvoiceAddress->getFirstname())
                    ->setLastname($lastInvoiceAddress->getLastname())
                    ->setCity($lastInvoiceAddress->getCity())
                    ->setZipcode($lastInvoiceAddress->getZipcode())
                    ->setAddress1($lastInvoiceAddress->getAddress1())
                    ->setAddress2($lastInvoiceAddress->getAddress2())
                    ->setAddress3($lastInvoiceAddress->getAddress3())
                    ->setCustomerTitleId($lastInvoiceAddress->getCustomerTitleId())
                    ->setCountryId($lastInvoiceAddress->getCountryId());

                $invoiceAddress->save();

                $crediNoteDetail = (new CreditNoteDetail())
                    ->setTitle($this->getTranslator()->trans('Refund of the difference', [], AdminOrderCreation::DOMAIN_NAME, $order->getLang()->getLocale()))
                    ->setTaxRuleId(null)
                    ->setPriceWithTax(-($order->getTotalAmountWithTax() - $creditNote->getTotalPriceWithTax()))
                    ->setPrice(-($order->getTotalAmountWithTax() - $creditNote->getTotalPriceWithTax()))
                    ->setType('other');

                $newCreditNote = (new CreditNote())
                    ->setCurrency($creditNote->getCurrency())
                    ->setTypeId($creditNoteTypeId)
                    ->setStatusId($creditNoteStatusId)
                    ->setCreditNoteAddress($invoiceAddress)
                    ->addCreditNoteDetail($crediNoteDetail)
                    ->setTotalPrice(-($order->getTotalAmountWithTax() - $creditNote->getTotalPriceWithTax()))
                    ->setTotalPriceWithTax(-($order->getTotalAmountWithTax() - $creditNote->getTotalPriceWithTax()))
                    ->setCustomerId($creditNote->getCustomer()->getId())
                    ->setParentId($creditNote->getId())
                    ->setOrderId($order->getId());

                $newCreditNote->save();
            } else { // cas crédit note égale
                $orderCreditNote->setAmountPrice($creditNote->getTotalPriceWithTax());
            }

            $orderCreditNote->save();

            $newStatus = CreditNoteStatusQuery::findNextCreditNoteUsedStatus($creditNote->getCreditNoteStatus());

            $creditNote->setCreditNoteStatus($newStatus);
            $creditNote->save();
        }
    }

    protected function performInvoiceAddress(Order $order, Form $form)
    {
        $action = $form->get('action')->getData();

        $invoiceAddressId = $form->get('invoice_address_id')->getData();

        if ($invoiceAddressId) {
            $address = AddressQuery::create()->findOneById((int) $invoiceAddressId);

            $orderAddress = (new OrderAddress())
                ->setCustomerTitle($address->getCustomerTitle())
                ->setAddress1($address->getAddress1())
                ->setAddress2($address->getAddress2())
                ->setAddress3($address->getAddress3())
                ->setFirstname($address->getFirstname())
                ->setLastname($address->getLastname())
                ->setCity($address->getCity())
                ->setZipcode($address->getZipcode())
                ->setCompany($address->getCompany())
                ->setCountry($address->getCountry())
                ->setPhone($address->getPhone())
                ->setCellphone($address->getCellphone())
            ;
        } else {
            $invoiceAddressTitle = $form->get('invoice_address_title')->getData();
            $invoiceAddressFirstname = $form->get('invoice_address_firstname')->getData();
            $invoiceAddressLastname = $form->get('invoice_address_lastname')->getData();
            $invoiceAddressCompany = $form->get('invoice_address_company')->getData();
            $invoiceAddressAddress1 = $form->get('invoice_address_address1')->getData();
            $invoiceAddressAddress2 = $form->get('invoice_address_address2')->getData();
            $invoiceAddressZipcode = $form->get('invoice_address_zipcode')->getData();
            $invoiceAddressCity = $form->get('invoice_address_city')->getData();
            $invoiceAddressCountryId = $form->get('invoice_address_country_id')->getData();
            $invoiceAddressPhone = $form->get('invoice_address_phone')->getData();
            $invoiceAddressCellphone = $form->get('invoice_address_cellphone')->getData();

            $orderAddress = (new OrderAddress())
                ->setCustomerTitleId($invoiceAddressTitle)
                ->setAddress1($invoiceAddressAddress1)
                ->setAddress2($invoiceAddressAddress2)
                ->setFirstname($invoiceAddressFirstname)
                ->setLastname($invoiceAddressLastname)
                ->setCity($invoiceAddressCity)
                ->setZipcode($invoiceAddressZipcode)
                ->setCompany($invoiceAddressCompany)
                ->setCountry(
                    CountryQuery::create()->findOneById($invoiceAddressCountryId)
                )
                ->setPhone($invoiceAddressPhone)
                ->setCellphone($invoiceAddressCellphone)
            ;
        }

        if ('create' === $action && !$this->isCompleteAddress($orderAddress)) {
            $form->addError(
                new FormError($this->getTranslator()->trans('Please select a invoice address', [], AdminOrderCreation::DOMAIN_NAME))
            );

            return $this;
        }

        if ($action === 'create') {
            $orderAddress->save();

            $order->setInvoiceOrderAddressId($orderAddress->getId());
        }

        return $this;
    }

    /**
     * Whether the address has what an order needs. A field left empty in the window is null, the table refuses it.
     */
    private function isCompleteAddress(OrderAddress $address): bool
    {
        return !empty($address->getLastname())
            && null !== $address->getFirstname()
            && null !== $address->getAddress1()
            && null !== $address->getZipcode()
            && null !== $address->getCity()
            && null !== $address->getCountryId();
    }

    protected function performDeliveryAddress(Order $order, Form $form)
    {
        $action = $form->get('action')->getData();

        $deliveryAddressId = $form->get('delivery_address_id')->getData();

        if ($deliveryAddressId) {
            $address = AddressQuery::create()->findOneById((int) $deliveryAddressId);

            $orderAddress = (new OrderAddress())
                ->setCustomerTitle($address->getCustomerTitle())
                ->setAddress1($address->getAddress1())
                ->setAddress2($address->getAddress2())
                ->setAddress3($address->getAddress3())
                ->setFirstname($address->getFirstname())
                ->setLastname($address->getLastname())
                ->setCity($address->getCity())
                ->setZipcode($address->getZipcode())
                ->setCompany($address->getCompany())
                ->setCountry($address->getCountry())
                ->setPhone($address->getPhone())
                ->setCellphone($address->getCellphone())
            ;
        } else {
            $deliveryAddressTitle = $form->get('delivery_address_title')->getData();
            $deliveryAddressFirstname = $form->get('delivery_address_firstname')->getData();
            $deliveryAddressLastname = $form->get('delivery_address_lastname')->getData();
            $deliveryAddressCompany = $form->get('delivery_address_company')->getData();
            $deliveryAddressAddress1 = $form->get('delivery_address_address1')->getData();
            $deliveryAddressAddress2 = $form->get('delivery_address_address2')->getData();
            $deliveryAddressZipcode = $form->get('delivery_address_zipcode')->getData();
            $deliveryAddressCity = $form->get('delivery_address_city')->getData();
            $deliveryAddressCountryId = $form->get('delivery_address_country_id')->getData();
            $deliveryAddressPhone = $form->get('delivery_address_phone')->getData();
            $deliveryAddressCellphone = $form->get('delivery_address_cellphone')->getData();

            $orderAddress = (new OrderAddress())
                ->setCustomerTitleId($deliveryAddressTitle)
                ->setAddress1($deliveryAddressAddress1)
                ->setAddress2($deliveryAddressAddress2)
                ->setFirstname($deliveryAddressFirstname)
                ->setLastname($deliveryAddressLastname)
                ->setCity($deliveryAddressCity)
                ->setZipcode($deliveryAddressZipcode)
                ->setCompany($deliveryAddressCompany)
                ->setCountry(
                    CountryQuery::create()->findOneById($deliveryAddressCountryId)
                )
                ->setPhone($deliveryAddressPhone)
                ->setCellphone($deliveryAddressCellphone)
            ;
        }

        if ('create' === $action && !$this->isCompleteAddress($orderAddress)) {
            $form->addError(
                new FormError($this->getTranslator()->trans('Please select a delivery address', [], AdminOrderCreation::DOMAIN_NAME))
            );

            return $this;
        }

        if ($action === 'create') {
            $orderAddress->save();

            $order->setDeliveryOrderAddressId($orderAddress->getId());
        }

        return $this;
    }

    protected function getLang()
    {
        return $this->getSession()->getAdminLang();
    }

    /**
     * A text of the window: in the language of the interface, else in the default language of the shop, a catalog
     * being seldom written in every language the back office speaks.
     */
    private function translatedText(ActiveRecordInterface $model, string $getter, string $locale): string
    {
        return (string) ($model->setLocale($locale)->$getter()
            ?: $model->setLocale(Lang::getDefaultLanguage()->getLocale())->$getter());
    }

    protected function performProducts(
        Order $order,
        Form $form,
        RequestStack $requestStack,
        LoopExecutor $loopExecutor,
    )
    {
        $country = $this->getCountry($form);

        $productIds = $this->pickedProductIds($form);
        $quantities = $form->get('product_quantity')->getData();
        $productSaleElementIds = $form->get('product_sale_element_id')->getData();
        $productPriceWithoutTax = $form->get('product_price_without_tax')->getData();
        $refreshPrice = $form->get('refresh_price')->getData();

        $currency = $this->getCurrency($form);

        foreach ($productIds as $key => $id) {
            if (!isset($quantities[$key])) {
                $quantities[$key] = 1;
            }

            $product = ProductQuery::create()->findOneById($id);

            if (null === $product) {
                continue;
            }

            /** @var ProductI18n $productI18n */
            $productI18n = I18n::forceI18nRetrieving(
                $order->getLang()->getLocale(),
                'Product',
                $product->getId()
            );

            $loopArguments = [
                'currency' => $currency->getId(),
                'product' => $product->getId(),
            ];

            if (isset($productSaleElementIds[$key])
                && null !== ProductSaleElementsQuery::create()
                    ->filterByProductId($product->getId())
                    ->filterById($productSaleElementIds[$key])
                    ->findOne()) {
                $loopArguments = [
                    'id' => $productSaleElementIds[$key],
                    'currency' => $currency->getId(),
                ];
            }

            $results = $loopExecutor->execute('product_sale_elements', $loopArguments);

            /** @var \Thelia\Model\ProductSaleElements $productSaleElement */
            $productSaleElement = $results->getResultDataCollection()[0];

            /** @var TaxRuleI18n $taxRuleI18n */
            $taxRuleI18n = I18n::forceI18nRetrieving(
                $order->getLang()->getLocale(),
                'TaxRule',
                $product->getTaxRuleId()
            );

            if (isset($refreshPrice[$key]) && (int) $refreshPrice[$key]) {
                $price = $productSaleElement->getVirtualColumn('price_PRICE');
                $promoPrice = $productSaleElement->getVirtualColumn('price_PROMO_PRICE');
            } else {
                $price = isset($productPriceWithoutTax[$key]) ? (float) $productPriceWithoutTax[$key] : $productSaleElement->getVirtualColumn('price_PRICE');
                $promoPrice = isset($productPriceWithoutTax[$key]) ? (float) $productPriceWithoutTax[$key] : $productSaleElement->getVirtualColumn('price_PROMO_PRICE');
            }

            $taxDetail = $product->getTaxRule()->getTaxDetail(
                $product,
                $country,
                $price,
                $promoPrice,
                $order->getLang()->getLocale()
            );

            $orderProduct = (new OrderProduct())
                ->setProductRef($product->getRef())
                ->setProductSaleElementsRef($productSaleElement->getRef())
                ->setProductSaleElementsId($productSaleElement->getId())
                ->setTitle($productI18n->getTitle())
                ->setChapo($productI18n->getChapo())
                ->setDescription($productI18n->getDescription())
                ->setPostscriptum($productI18n->getPostscriptum())
                ->setVirtual($product->getVirtual())
                ->setQuantity($quantities[$key])
                ->setWasNew($productSaleElement->getNewness() ?? 0)
                ->setWeight($productSaleElement->getWeight())
                ->setTaxRuleTitle($taxRuleI18n->getTitle())
                ->setTaxRuleDescription($taxRuleI18n->getDescription())
                ->setEanCode($productSaleElement->getEanCode())
                ->setPrice($price)
                ->setPromoPrice($promoPrice)
                ->setWasInPromo($productSaleElement->getPromo() ?? 0)
            ;

            /** @var OrderProductTax $tax */
            foreach ($taxDetail as $tax) {
                $orderProduct->addOrderProductTax($tax);
            }

            foreach ($productSaleElement->getAttributeCombinations() as $attributeCombination) {
                /** @var \Thelia\Model\Attribute $attribute */
                $attribute = I18n::forceI18nRetrieving(
                    $order->getLang()->getLocale(),
                    'Attribute',
                    $attributeCombination->getAttributeId()
                );

                /** @var \Thelia\Model\AttributeAv $attributeAv */
                $attributeAv = I18n::forceI18nRetrieving(
                    $order->getLang()->getLocale(),
                    'AttributeAv',
                    $attributeCombination->getAttributeAvId()
                );

                $orderProduct->addOrderProductAttributeCombination(
                    (new OrderProductAttributeCombination())
                        ->setOrderProductId($orderProduct->getId())
                        ->setAttributeTitle($attribute->getTitle())
                        ->setAttributeChapo($attribute->getChapo())
                        ->setAttributeDescription($attribute->getDescription())
                        ->setAttributePostscriptum($attribute->getPostscriptum())
                        ->setAttributeAvTitle($attributeAv->getTitle())
                        ->setAttributeAvChapo($attributeAv->getChapo())
                        ->setAttributeAvDescription($attributeAv->getDescription())
                        ->setAttributeAvPostscriptum($attributeAv->getPostscriptum())
                );
            }

            $order->addOrderProduct($orderProduct);
        }


        if (!count($order->getOrderProducts()) && 'create' === $form->get('action')->getData()) {
            $form->addError(
                new FormError($this->getTranslator()->trans('Please select a product', [], AdminOrderCreation::DOMAIN_NAME))
            );
        }

        return $this;
    }

    /**
     * A line added to the window is posted with an empty product until one is picked: it is not part of the order.
     * The keys are kept, quantities, prices and combinations are read by the key of the line.
     *
     * @return array<int|string, mixed>
     */
    protected function pickedProductIds(Form $form): array
    {
        return array_filter(
            (array) $form->get('product_id')->getData(),
            static fn ($id): bool => (int) $id > 0,
        );
    }

    protected function getCurrency(Form $form)
    {
        $currencyId = $form->get('currency_id')->getData();
        if (null !== $currencyId) {
            $currency = CurrencyQuery::create()->findPk($currencyId);
            if (null === $currency) {
                throw new \InvalidArgumentException('Cannot found currency id: `' . $currency . '` in product_sale_elements loop');
            }
        } else {
            $currency = $this->getRequest()->getSession()->getCurrency();
        }

        return $currency;
    }

    /**
     * @param ActiveRecordInterface $model
     * @return string
     * @throws \Propel\Runtime\Exception\PropelException
     */
    protected function formatAddress(ActiveRecordInterface $model)
    {
        /** @var Order|Customer $model */
        return implode(' ', [$model->getVirtualColumn('ADDRESS'), $model->getVirtualColumn('ZIPCODE'), $model->getVirtualColumn('CITY')]);
    }
}
