<?php

namespace Tests;

use App\Http\ProductUnits;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;

final class ProductUnitsTest extends TestCase
{
    private Application $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = require dirname(__DIR__).'/bootstrap/app.php';
        $this->app->make(ConsoleKernel::class)->bootstrap();
        restore_error_handler();
        restore_exception_handler();
    }

    protected function tearDown(): void
    {
        $this->app->flush();
        parent::tearDown();
    }

    public function testPackageQuantitiesConvertToBaseUnits(): void
    {
        $conversions = ['dozen' => 12, 'case' => 24];

        $this->assertSame(1, ProductUnits::factor('piece', 'piece', $conversions, 'unit'));
        $this->assertSame(12.0, ProductUnits::factor('dozen', 'piece', $conversions, 'unit'));
        $this->assertSame(24, ProductUnits::quantity(1, ProductUnits::factor('case', 'piece', $conversions, 'unit')));
        $this->assertSame(12, ProductUnits::quantity(1, ProductUnits::factor('dozen', 'piece', $conversions, 'unit')));
    }

    public function testPieceConversionsRequireWholeUnits(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        ProductUnits::validateConversions(['half_case' => 12.5], 'piece', 'unit_conversions');
    }
}
