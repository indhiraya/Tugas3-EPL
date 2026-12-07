<?php

namespace Tests\Unit;

use App\Services\Reporting\DateRangeService;
use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Tests\TestCase;

/**
 * Karakterisasi DateRangeService::getCarbonInstancesFromDateString() SEBELUM
 * batch 2-D menyentuh PaymentSettlementService/event stok. Perilaku dipin
 * apa adanya, termasuk kuirk yang mungkin terlihat seperti bug (lihat kasus
 * ketiga) -- tidak diperbaiki di sini.
 */
class DateRangeServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_null_date_string_returns_now_for_both_dates_with_day_label(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 10, 30, 0));

        [$from, $to, $label] = app(DateRangeService::class)->getCarbonInstancesFromDateString(null);

        $this->assertTrue($from->equalTo(Carbon::create(2026, 6, 15, 10, 30, 0)));
        $this->assertTrue($to->equalTo(Carbon::create(2026, 6, 15, 10, 30, 0)));
        $this->assertSame('perDay', $label);
    }

    public function test_valid_date_range_string_is_parsed_into_carbon_instances_with_month_label(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 10, 30, 0));

        [$from, $to, $label] = app(DateRangeService::class)->getCarbonInstancesFromDateString('01/01/2026 - 31/01/2026');

        // Komponen jam:menit:detik ikut terbawa dari now() saat parsing
        // (Carbon::createFromFormat mengisi bagian waktu yang tak ada di
        // format 'd/m/Y' dengan waktu saat ini), bukan 00:00:00.
        $this->assertTrue($from->equalTo(Carbon::create(2026, 1, 1, 10, 30, 0)));
        $this->assertTrue($to->equalTo(Carbon::create(2026, 1, 31, 10, 30, 0)));
        $this->assertSame(30.0, $from->diffInDays($to));
        $this->assertSame('perMonth', $label);
    }

    /**
     * Kode memeriksa `$parsedFrom !== null` untuk memutuskan fallback ke
     * now() (baris 21-22, 23-24 DateRangeService), tapi
     * Carbon::createFromFormat() yang gagal mem-parse total TIDAK pernah
     * mengembalikan null -- ia melempar InvalidFormatException. Fallback
     * itu karenanya tidak pernah tercapai lewat jalur ini; dicatat sebagai
     * temuan, bukan diperbaiki (di luar cakupan batch ini).
     */
    public function test_unparseable_date_string_throws_instead_of_falling_back_to_now(): void
    {
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessageMatches('/two digit day/');

        app(DateRangeService::class)->getCarbonInstancesFromDateString('garbage-not-a-date - also-not-a-date');
    }
}
