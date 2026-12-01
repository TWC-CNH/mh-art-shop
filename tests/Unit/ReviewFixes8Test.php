<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Config;
use App\Http;
use App\View\Render;
use PHPUnit\Framework\TestCase;
use Tests\Support\Stack;

/** Regressionstests zum zweiunddreißigsten Review von PR #1. */
final class ReviewFixes8Test extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER["HTTP_HOST"], $_SERVER["HTTP_ORIGIN"], $_SERVER["HTTPS"]);
        Stack::applyToProcess();
    }

    public function testHerkunftPrueftAuchDasSchema(): void
    {
        putenv("SITE_URL=https://matthiashuebner.art");
        Config::reset();
        $_SERVER["HTTP_HOST"] = "matthiashuebner.art";
        $_SERVER["HTTP_ORIGIN"] = "https://matthiashuebner.art";
        $this->assertTrue(Http::sameOrigin());
        $_SERVER["HTTP_ORIGIN"] = "http://matthiashuebner.art";
        $this->assertFalse(Http::sameOrigin());
    }

    public function testKostenloserVersandIstKeineAbholung(): void
    {
        Stack::applyToProcess();
        $session = ["status" => "complete", "payment_status" => "paid", "shipping_cost" => ["amount_total" => 0], "metadata" => []];
        $paid = ["title" => "Test", "thumb" => null, "shippingEur" => 49, "format" => "mittel"];
        $free = ["shippingEur" => 0] + $paid;
        $this->assertStringContainsString("einen Abholtermin", Render::thanks($session, $paid, false));
        $html = Render::thanks($session, $free, false);
        $this->assertStringNotContainsString("um einen Abholtermin", $html);
        $this->assertStringContainsString("Versand bzw. Ihren Abholtermin", $html);
    }
}