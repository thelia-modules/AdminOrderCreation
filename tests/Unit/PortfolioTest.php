<?php

declare(strict_types=1);

namespace AdminOrderCreation\Tests\Unit;

use AdminOrderCreation\Controller\OrderController;
use AdminOrderCreation\Service\CustomerPortfolio;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Symfony\Component\Form\Form;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Model\Map\CustomerTableMap;

/**
 * A sales representative creates orders for the customers of their portfolio only (Thelia 3.5).
 */
final class PortfolioTest extends TestCase
{
    #[Test]
    public function aCoreWithoutPortfoliosRestrictsNothing(): void
    {
        $portfolio = new CustomerPortfolio();
        $query = $this->createMock(ModelCriteria::class);
        $query->expects(self::never())->method(self::anything());

        $portfolio->restrict($query, CustomerTableMap::COL_ID);

        self::assertTrue($portfolio->reaches(42));
    }

    #[Test]
    public function aCustomerOutOfThePortfolioPostedByTheWindowIsNotFound(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->postTheCustomer(42, $this->portfolioReaching(7));
    }

    #[Test]
    public function aCustomerOfThePortfolioIsAccepted(): void
    {
        $this->postTheCustomer(7, $this->portfolioReaching(7));

        $this->addToAssertionCount(1);
    }

    private function portfolioReaching(int $reachedCustomerId): CustomerPortfolio
    {
        if (!class_exists(PortfolioResolver::class)) {
            self::markTestSkipped('Sales representative portfolios need Thelia 3.5.');
        }

        $resolver = $this->createStub(PortfolioResolver::class);
        $resolver->method('reaches')->willReturnCallback(static fn (int $customerId): bool => $customerId === $reachedCustomerId);

        return new CustomerPortfolio($resolver);
    }

    private function postTheCustomer(int $customerId, CustomerPortfolio $portfolio): void
    {
        $form = $this->createStub(Form::class);
        $form->method('get')->willReturnCallback(function (string $name) use ($customerId): Form {
            $field = $this->createStub(Form::class);
            $field->method('getData')->willReturn('customer_id' === $name ? $customerId : null);

            return $field;
        });

        (new \ReflectionMethod(OrderController::class, 'assertWithinPortfolio'))
            ->invoke(new OrderController($portfolio), $form);
    }
}
