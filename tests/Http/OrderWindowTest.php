<?php

declare(strict_types=1);

namespace AdminOrderCreation\Tests\Http;

use CreditNote\Model\CreditNote;
use CreditNote\Model\CreditNoteAddress;
use CreditNote\Model\CreditNoteQuery;
use CreditNote\Model\CreditNoteStatusQuery;
use CreditNote\Model\CreditNoteTypeQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\Address;
use Thelia\Model\Country;
use Thelia\Model\CountryQuery;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderAddressQuery;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\Product;
use Thelia\Model\TaxRuleQuery;
use Thelia\Module\BaseModule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The order an administrator creates from the window: its language is the one of the customer, whatever language the
 * administrator reads the back office or edits the catalog in, and its amounts do not depend on any of the three.
 */
final class OrderWindowTest extends WebIntegrationTestCase
{
    private const WINDOW_URL = '/admin/admin-order-creation/ajax/modal/create';
    private const FORM = 'admin-order-creation-create';

    private FixtureFactory $factory;
    private AdminSessionInjector $injector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = new FixtureFactory($this->getPropelConnection());
        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        $admin = $this->factory->admin(['locale' => 'en_US']);
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    protected function tearDown(): void
    {
        $this->injector->clear();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function languages(): iterable
    {
        yield 'English customer, catalog edited in French' => ['en_US', 'fr_FR'];
        yield 'French customer, catalog edited in English' => ['fr_FR', 'en_US'];
        yield 'French customer, catalog edited in French' => ['fr_FR', 'fr_FR'];
    }

    #[DataProvider('languages')]
    public function testTheOrderIsInTheLanguageOfTheCustomer(string $customerLocale, string $editionLocale): void
    {
        $this->editTheCatalogIn($editionLocale);
        $order = $this->createOrder($customerLocale);

        self::assertSame($customerLocale, $order->getLang()->getLocale());

        /** @var OrderProduct $line */
        $line = $order->getOrderProducts()->getFirst();
        self::assertSame('fr_FR' === $customerLocale ? 'Chaise' : 'Chair', $line->getTitle());

        // The amounts, the taxes and the invoice number of the same order, whatever the languages are.
        self::assertEqualsWithDelta(200.0, (float) $line->getPrice() * $line->getQuantity(), 0.000001);
        $tax = 0.0;
        self::assertEqualsWithDelta(240.0 + 12.0 - 10.0, $order->getTotalAmount($tax), 0.01);
        self::assertEqualsWithDelta(12.0, (float) $order->getPostage(), 0.000001);
        self::assertEqualsWithDelta(2.0, (float) $order->getPostageTax(), 0.000001);
        self::assertEqualsWithDelta(10.0, (float) $order->getDiscount(), 0.000001);
        self::assertSame('paid', $order->getOrderStatus()->getCode());
        self::assertNotEmpty($order->getInvoiceRef());
    }

    #[DataProvider('languages')]
    public function testTheWindowIsInTheLanguageOfTheInterface(string $customerLocale, string $editionLocale): void
    {
        $this->editTheCatalogIn($editionLocale);
        $customer = $this->customer($customerLocale);

        $window = $this->post($this->fields($customer, $this->product()) + ['action' => 'refresh']);

        self::assertStringContainsString('Not paid', $window->filter('select.js-select-status')->text());
        self::assertStringContainsString('Chair', $window->filter('body')->text());
        self::assertStringNotContainsString('Chaise', $window->filter('body')->text());
        self::assertStringContainsString('This order uses the currency', $window->filter('body')->text());
    }

    public function testNoPaymentModuleIsChosenForTheAdministrator(): void
    {
        $window = $this->post(['action' => 'refresh']);
        $select = $window->filter('select.js-select-payment-module');

        self::assertSame('', $select->filter('option')->first()->attr('value'));
        self::assertSame(0, $select->filter('option[selected]')->count());
        self::assertNotNull($select->attr('required'));
    }

    public function testThePaymentModuleChosenIsKeptWhenTheWindowIsRefreshed(): void
    {
        $id = $this->moduleId(BaseModule::PAYMENT_MODULE_TYPE);
        $window = $this->post(['action' => 'refresh', 'payment_module_id' => $id]);

        self::assertSame((string) $id, $window->filter('select.js-select-payment-module option[selected]')->attr('value'));
    }

    public function testAnOrderWithoutPaymentModuleIsRefused(): void
    {
        $customer = $this->customer('en_US');
        $fields = ['payment_module_id' => ''] + $this->fields($customer, $this->product());

        $window = $this->create($fields);

        self::assertStringContainsString('Please select a payment module', $window->filter('.alert-danger')->text());
        self::assertSame(0, OrderQuery::create()->filterByCustomerId($customer->getId())->count());
    }

    #[DataProvider('languages')]
    public function testTheRefundOfTheDifferenceIsInTheLanguageOfTheCustomer(string $customerLocale, string $editionLocale): void
    {
        if (!class_exists(CreditNote::class) || !ModuleQuery::create()->findOneByCode('CreditNote')?->getActivate()) {
            self::markTestSkipped('The CreditNote module is not installed.');
        }

        $this->editTheCatalogIn($editionLocale);
        $customer = $this->customer($customerLocale);
        $address = $customer->getAddresses()->getFirst();
        $status = CreditNoteStatusQuery::create()->filterByInvoiced(true)->filterByUsed(false)->findOne();
        $type = CreditNoteTypeQuery::create()->findOne();

        // The order is worth 242: 58 are left on a credit note of 300.
        $creditNote = (new CreditNote())
            ->setCreditNoteAddress((new CreditNoteAddress())
                ->setCustomerTitleId($customer->getTitleId())
                ->setFirstname('Jane')
                ->setLastname('Doe')
                ->setAddress1('1 Main Street')
                ->setZipcode('63000')
                ->setCity('Clermont-Ferrand')
                ->setCountryId($address->getCountryId()))
            ->setCustomerId($customer->getId())
            ->setTypeId($type->getId())
            ->setStatusId($status->getId())
            ->setCurrencyId(Currency::getDefaultCurrency()->getId())
            ->setTotalPrice('250.000000')
            ->setTotalPriceWithTax('300.000000');
        $creditNote->save();

        $answer = $this->create($this->fields($customer, $this->product()) + [
            'credit_note_id' => $creditNote->getId(),
            'credit_note_status_id' => $status->getId(),
            'credit_note_type_id' => $type->getId(),
        ]);

        $refund = CreditNoteQuery::create()->findOneByParentId($creditNote->getId());
        self::assertInstanceOf(CreditNote::class, $refund, $answer->filter('body')->text());
        self::assertEqualsWithDelta(58.0, (float) $refund->getTotalPriceWithTax(), 0.01);
        self::assertSame(
            'fr_FR' === $customerLocale ? 'Remboursement différence' : 'Refund of the difference',
            $refund->getCreditNoteDetails()->getFirst()->getTitle(),
        );
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function incompleteAddresses(): iterable
    {
        yield 'nothing typed' => [[]];
        yield 'the last name only' => [['lastname' => 'Doe']];
        yield 'no city' => [['firstname' => 'Jane', 'lastname' => 'Doe', 'address1' => '1 Main Street', 'zipcode' => '63000']];
    }

    /**
     * @param array<string, string> $typed
     */
    #[DataProvider('incompleteAddresses')]
    public function testAnOrderWithoutCompleteAddressIsRefusedWithAMessage(array $typed): void
    {
        $customer = $this->customer('en_US');
        $addresses = OrderAddressQuery::create()->count();
        $fields = ['invoice_address_id' => '', 'delivery_address_id' => ''] + $this->fields($customer, $this->product());

        foreach (['invoice_address', 'delivery_address'] as $address) {
            $fields += [$address.'_title' => $customer->getTitleId(), $address.'_country_id' => $this->country()->getId()];
            foreach (['firstname', 'lastname', 'address1', 'zipcode', 'city'] as $field) {
                $fields[$address.'_'.$field] = $typed[$field] ?? '';
            }
        }

        $errors = $this->create($fields)->filter('.alert-danger')->text();

        self::assertStringContainsString('Please select an invoice address', $errors);
        self::assertStringContainsString('Please select a delivery address', $errors);
        self::assertSame(0, OrderQuery::create()->filterByCustomerId($customer->getId())->count());
        self::assertSame($addresses, OrderAddressQuery::create()->count(), 'no address is left behind');
    }

    public function testAnAddressTypedInTheWindowIsUsed(): void
    {
        $customer = $this->customer('en_US');
        $fields = ['invoice_address_id' => ''] + $this->fields($customer, $this->product()) + [
            'invoice_address_title' => $customer->getTitleId(),
            'invoice_address_firstname' => 'Jane',
            'invoice_address_lastname' => 'Typed',
            'invoice_address_address1' => '1 Main Street',
            'invoice_address_zipcode' => '63000',
            'invoice_address_city' => 'Clermont-Ferrand',
            'invoice_address_country_id' => $this->country()->getId(),
        ];

        $this->create($fields);

        $order = OrderQuery::create()->findOneByCustomerId($customer->getId());
        self::assertInstanceOf(Order::class, $order);
        self::assertSame('Typed', OrderAddressQuery::create()->findPk($order->getInvoiceOrderAddressId())?->getLastname());
    }

    public function testTheErrorsAreInTheLanguageOfTheInterface(): void
    {
        $this->client->request('GET', '/admin/home?lang=fr');

        // Two addresses typed by hand, and nothing else.
        $country = $this->country()->getId();
        $title = $this->factory->customerTitle()->getId();
        $fields = [];
        foreach (['invoice_address', 'delivery_address'] as $address) {
            $fields += [$address.'_title' => $title, $address.'_country_id' => $country];
            foreach (['firstname', 'lastname', 'address1', 'zipcode', 'city'] as $field) {
                $fields[$address.'_'.$field] = 'x';
            }
        }

        $errors = $this->create($fields)->filter('.alert-danger')->text();

        foreach (['un client', 'un produit', 'un module de paiement'] as $wanted) {
            self::assertStringContainsString('Veuillez choisir '.$wanted, $errors);
        }
        self::assertStringNotContainsString('Please select', $errors);
    }

    private function createOrder(string $customerLocale): Order
    {
        $customer = $this->customer($customerLocale);
        $answer = $this->create($this->fields($customer, $this->product()));

        $orders = OrderQuery::create()->filterByCustomerId($customer->getId())->find();
        self::assertCount(1, $orders, $answer->filter('body')->text());

        return $orders->getFirst();
    }

    private function editTheCatalogIn(string $locale): void
    {
        $this->client->request('GET', '/admin/home?edit_language_id='.$this->lang($locale)->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function create(array $fields): Crawler
    {
        $token = $this->post(['action' => 'refresh'])->filter('input[name="_token"]')->attr('value');

        return $this->post(['action' => 'create'] + $fields, ['_token' => $token]);
    }

    /**
     * @param array<string, mixed>  $fields
     * @param array<string, string> $extra
     */
    private function post(array $fields, array $extra = []): Crawler
    {
        $crawler = $this->client->request('POST', self::WINDOW_URL, [self::FORM => $fields] + $extra);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $crawler->filter('title')->text(''));

        return $crawler;
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(Customer $customer, Product $product): array
    {
        $address = $customer->getAddresses()->getFirst();
        self::assertInstanceOf(Address::class, $address);

        return [
            'customer_id' => $customer->getId(),
            'status_id' => OrderStatusQuery::getPaidStatus()->getId(),
            'currency_id' => Currency::getDefaultCurrency()->getId(),
            'country_id' => $address->getCountryId(),
            'invoice_address_id' => $address->getId(),
            'delivery_address_id' => $address->getId(),
            'delivery_module_id' => $this->moduleId(BaseModule::DELIVERY_MODULE_TYPE),
            'payment_module_id' => $this->moduleId(BaseModule::PAYMENT_MODULE_TYPE),
            'product_id' => [1 => $product->getId()],
            'product_quantity' => [1 => 2],
            'product_price_without_tax' => [1 => '100'],
            'shipping_price' => '10',
            'shipping_price_with_tax' => '12',
            'reduction' => '10',
            'reduction_type' => '2',
        ];
    }

    private function customer(string $locale): Customer
    {
        $title = $this->factory->customerTitle();
        $customer = $this->factory->customer($title, ['langId' => $this->lang($locale)->getId()]);
        $customer->setLangId($this->lang($locale)->getId())->save($this->getPropelConnection());
        $this->factory->address($customer, $this->country(), $title);

        return $customer;
    }

    private function product(): Product
    {
        $product = $this->factory->product(
            $this->factory->category(),
            TaxRuleQuery::create()->findOneByIsDefault(1),
            Currency::getDefaultCurrency(),
            ['basePrice' => 100.0, 'baseQuantity' => 50],
        );
        $product->setLocale('en_US')->setTitle('Chair')->setLocale('fr_FR')->setTitle('Chaise')->save($this->getPropelConnection());

        return $product;
    }

    /**
     * The country of the shop: the seeded tax rule has a 20% tax there.
     */
    private function country(): Country
    {
        $country = CountryQuery::create()->findOneByByDefault(1);
        self::assertInstanceOf(Country::class, $country);

        return $country;
    }

    private function lang(string $locale): Lang
    {
        $lang = LangQuery::create()->findOneByLocale($locale);
        self::assertInstanceOf(Lang::class, $lang);

        return $lang;
    }

    private function moduleId(int $type): int
    {
        return (int) ModuleQuery::create()->filterByType($type)->filterByActivate(1)->orderByPosition()->findOne()?->getId();
    }
}
