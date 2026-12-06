<?php

namespace Tests\Unit;

use App\Filament\Resources\Orders\Pages\ListOrders;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Karakterisasi ListOrders::getTabs() sebelum peta warna lokal
 * ('new'=>'info', 'processing'=>'warning', 'completed'=>'success', 'cancelled'=>'danger')
 * diganti dengan OrderStatus::getColor() (Aktivitas 10.b). Kunci dan urutan tab
 * tidak boleh berubah; dipastikan hijau di kode LAMA sebelum refactor.
 *
 * Catatan: diinstansiasi langsung (bukan Livewire::test()) karena getTabs() tidak
 * bergantung pada siklus hidup Livewire, mengikuti pola LatestOrdersQueryTest.
 */
class ListOrdersTabsTest extends TestCase
{
    use RefreshDatabase;

    public function test_tabs_keys_order_and_colors_match_expected_map(): void
    {
        Filament::setCurrentPanel('admin');

        $tabs = (new ListOrders())->getTabs();

        $this->assertSame(['all', 'new', 'processing', 'completed', 'cancelled'], array_keys($tabs));

        $this->assertNull($tabs['all']->getBadgeColor());
        $this->assertSame('info', $tabs['new']->getBadgeColor());
        $this->assertSame('warning', $tabs['processing']->getBadgeColor());
        $this->assertSame('success', $tabs['completed']->getBadgeColor());
        $this->assertSame('danger', $tabs['cancelled']->getBadgeColor());
    }
}
