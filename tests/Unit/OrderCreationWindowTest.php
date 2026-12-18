<?php

declare(strict_types=1);

namespace AdminOrderCreation\Tests\Unit;

use AdminOrderCreation\Controller\OrderController;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Form;

/**
 * The script of the order creation window was rewritten without jQuery for the Twig back office, and lost three things
 * jQuery and select2 did on their own: adding parameters to an address that already has a query string, leaving an
 * undefined parameter out, and posting nothing for a line whose product is not picked yet. Typing a price with taxes
 * set the line to 0, and a line without product broke the window (HTTP 422 on its price, HTTP 500 on any refresh).
 */
final class OrderCreationWindowTest extends TestCase
{
    private const SCRIPT = '/templates/backOffice/default-twig/admin-order-creation/hook/orders.js.html.twig';

    #[Test]
    public function theScriptNeverGluesAQueryStringToAnAddress(): void
    {
        // path() already ends the address of the price conversion with "?action=...": the route has no placeholder
        // for it. "address + '?' + parameters" sent the price inside the action, and the conversion answered 0.
        self::assertDoesNotMatchRegularExpression('/\+\s*[\'"]\?[\'"]/', $this->script());

        preg_match_all('/\bfetch\(([^,)]+)/', $this->script(), $requests);
        $withoutHelper = array_values(array_filter(
            $requests[1],
            // The window itself is posted to its own address, with a body and no query string.
            static fn (string $address): bool => !str_starts_with($address, 'withQuery(') && 'modal.dataset.ajaxUrl' !== $address,
        ));

        self::assertSame([], $withoutHelper, 'every address read from the markup takes its parameters through withQuery()');
    }

    #[Test]
    public function aPriceWithoutTaxRuleIsNotSentToTheConversion(): void
    {
        // The price fields of a line show before its product is picked, with no tax rule yet: the conversion refuses
        // the request (HTTP 422) and the error replaces the whole window.
        self::assertMatchesRegularExpression(
            '/function calculatePrice\(field, controllerRef, taxRuleId, onResult\) \{\s+if \(!taxRuleId\) \{\s+return;/',
            $this->script(),
        );
    }

    #[Test]
    public function theOrderIsCreatedOnceThePendingConversionsAreWritten(): void
    {
        // The server reads the price without taxes only. Enter right after typing a price with taxes created the order
        // with the previous price, then the refresh the conversion had scheduled put the form back over its
        // confirmation.
        self::assertMatchesRegularExpression(
            '/addEventListener\(\'submit\', function \(event\) \{\s+event\.preventDefault\(\);(?:\s+\/\/[^\n]*)*\s+whenConversionsDone\(function \(\) \{\s+cancelRefresh\(\);\s+loadAjax\(buildBody\(form, \{ \'admin-order-creation-create\[action\]\': \'create\' \}\)\);/',
            $this->script(),
        );
    }

    #[Test]
    public function aLineWithoutProductIsLeftOutOfTheOrder(): void
    {
        $form = $this->createStub(Form::class);
        $form->method('get')->willReturnCallback(function (string $name): Form {
            $field = $this->createStub(Form::class);
            $field->method('getData')->willReturn('product_id' === $name ? [1 => '', 2 => '2796', 3 => null, 4 => '0'] : null);

            return $field;
        });

        $controller = (new \ReflectionClass(OrderController::class))->newInstanceWithoutConstructor();

        self::assertSame(
            [2 => '2796'],
            (new \ReflectionMethod($controller, 'pickedProductIds'))->invoke($controller, $form),
            'the keys are kept: quantities, prices and combinations are read by the key of the line',
        );
    }

    #[Test]
    public function aWindowWithoutLineHasNoProduct(): void
    {
        $form = $this->createStub(Form::class);
        $form->method('get')->willReturnCallback(function (): Form {
            $field = $this->createStub(Form::class);
            $field->method('getData')->willReturn(null);

            return $field;
        });

        $controller = (new \ReflectionClass(OrderController::class))->newInstanceWithoutConstructor();

        self::assertSame([], (new \ReflectionMethod($controller, 'pickedProductIds'))->invoke($controller, $form));
    }

    private function script(): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 2).self::SCRIPT);
    }
}
