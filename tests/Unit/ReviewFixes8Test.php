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
        $_SERVER["HTTPS"] = "on";
        $_SERVER["HTTP_ORIGIN"] = "https://matthiashuebner.art";
        $this->assertTrue(Http::sameOrigin());
        $_SERVER["HTTP_ORIGIN"] = "http://matthiashuebner.art";
        $this->assertFalse(Http::sameOrigin());
        // Lokal über http mit der Produktions-.env (SITE_URL https): POST bleibt möglich
        unset($_SERVER["HTTPS"]);
        $this->assertTrue(Http::sameOrigin());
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

    /** Sechsunddreißigstes Review: .env mit Byte-Order-Mark verliert den ersten Schlüssel nicht. */
    public function testEnvMitByteOrderMark(): void
    {
        $f = tempnam(sys_get_temp_dir(), "env");
        file_put_contents($f, "\xEF\xBB\xBFMH_BOM_TEST=https://matthiashuebner.art\nMH_BOM_ZWEI=x\n");
        try {
            \App\Env::load($f);
            $this->assertSame("https://matthiashuebner.art", \App\Env::get("MH_BOM_TEST"));
        } finally {
            unlink($f);
            \App\Env::load("");
        }
    }

    /** Siebenunddreißigstes Review: Beleg-Link von vor dem ersten DATA_ENCRYPTION_KEY bleibt gültig. */
    public function testBelegLinkVonVorDemSchluessel(): void
    {
        $key = getenv("DATA_ENCRYPTION_KEY");
        putenv("DATA_ENCRYPTION_KEY=");
        Config::reset();
        $ohne = \App\Crypto::pseudonym("W-20261201-ABCDEF", "widerruf-beleg");
        $this->assertNull(\App\Crypto::pseudonymBeforeKey("W-20261201-ABCDEF", "widerruf-beleg"));
        putenv("DATA_ENCRYPTION_KEY=" . $key);
        Config::reset();
        $this->assertNotSame($ohne, \App\Crypto::pseudonym("W-20261201-ABCDEF", "widerruf-beleg"));
        $this->assertSame($ohne, \App\Crypto::pseudonymBeforeKey("W-20261201-ABCDEF", "widerruf-beleg"));
    }

    /** Dreiundvierzigstes Review: leere Länderliste fällt auf Deutschland zurück. */
    public function testLeereVersandlaenderWerdenDeutschland(): void
    {
        putenv("SHIPPING_COUNTRIES= ");
        Config::reset();
        $this->assertSame(["DE"], Config::get()["shippingCountries"]);
        putenv("SHIPPING_COUNTRIES=de, at,xx1");
        Config::reset();
        $this->assertSame(["DE", "AT"], Config::get()["shippingCountries"]);
        putenv("SHIPPING_COUNTRIES");
    }

    /** Neunundvierzigstes Review: neue 2FA-Einrichtung entfernt die alten (nicht mehr passenden) Notfall-Codes. */
    public function testNeueZweiFaktorEinrichtungLoeschtAlteNotfallCodes(): void
    {
        [$name] = Stack::createUser();
        \App\AtelierAuth::newRecoveryCodes($name);
        \App\AtelierAuth::reset2fa($name);
        $this->assertSame(0, (int) \App\Db::one("SELECT COUNT(*) AS n FROM atelier_notfallcodes n JOIN atelier_benutzer b ON b.id = n.benutzer_id WHERE b.benutzer = ?", [$name])["n"]);
    }

    /** Einundfünfzigstes Review: Anmeldung von vor Migration 005 – der zuletzt benutzte Code gilt nicht noch einmal. */
    public function testLetzterSchrittVonVorMigrationBleibtVerbraucht(): void
    {
        [$name, $secret] = Stack::createUser();
        $step = \App\Totp::currentStep();
        $this->assertNotNull(\App\AtelierAuth::attempt($name, Stack::PASSWORD, \App\Totp::code($secret, $step)));
        \App\Db::run("UPDATE atelier_benutzer SET totp_genutzt = NULL, totp_letzter_schritt = ? WHERE benutzer = ?", [$step, $name]);
        $this->assertNull(\App\AtelierAuth::attempt($name, Stack::PASSWORD, \App\Totp::code($secret, $step)), "derselbe Code nicht noch einmal");
        $this->assertNotNull(\App\AtelierAuth::attempt($name, Stack::PASSWORD, \App\Totp::code($secret, $step + 1)), "nächster Code geht");
    }
}
