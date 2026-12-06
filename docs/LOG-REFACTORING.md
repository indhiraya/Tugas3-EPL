# Log Refactoring — cafe-pos (Tugas 3 EPL, Kelompok 5, ITS)

Titik pembanding "sebelum": branch `baseline-pre` (commit `4c7919a`). Setiap entri dicatat setelah satu aktivitas refactoring selesai pada branch `refactoring-epl`.

### Aktivitas 1: hapus kode mati pada OrderForm dan OrderStatsCalculator (3a0ed11)

Ringkas dari riwayat commit: menghapus method yang tidak lagi dipakai (dead code) pada `OrderForm` dan `OrderStatsCalculator`.

### Aktivitas 2: satukan konversi sen (magic number/string) pada PaymentSettlementService (4bb2d46)

Ringkas dari riwayat commit: menyatukan logika konversi sen yang berulang menjadi satu tempat di `PaymentSettlementService`.

### Aktivitas 3: satukan logika penyesuaian stok dan perbaiki N+1 pada InventoryService (fbaef92)

Ringkas dari riwayat commit: menyatukan duplikasi logika penyesuaian stok antar beberapa method serta memperbaiki query N+1 pada `InventoryService`.

### Aktivitas 4.a: tes karakterisasi form pesanan (e500d04)

Ringkas dari riwayat commit: menambah tes karakterisasi untuk `OrderForm` sebagai pengaman sebelum refactor 4.b.

### Aktivitas 4.b: rapikan OrderForm (e22b6a3)

Ringkas dari riwayat commit: menambahkan scope `Product::visible`, ekstraksi method, dan konstanta pada `OrderForm`.
- Tes: 86 lulus (seluruh suite setelah Aktivitas 4.b, menjadi titik awal Aktivitas 5).

### Aktivitas 5: rapikan perhitungan statistik dashboard (cde156a, 8ee1983, 508c49c, 78b8926)

- Smell (ditemukan pada kode sebelum refactor, lihat `git show 4c7919a:app/Services/StatsOverviewCalculator.php`):
  - String tabel `'orders'`/`'customers'` memicu percabangan tiga arah: `getSum()` baris 64 (`if ($table === 'orders')`) dan `buildCountQuery()` baris 88 & 97 (`if ($table === 'orders')` / `if ($table === 'customers')` + fallback default baris 103-107).
  - Literal `'cancelled'` berulang: `StatsOverviewCalculator.php:65,94` dan `StatsOverviewWidget.php:165`.
  - `withoutGlobalScopes()` dipanggil berulang pada tiga tempat berbeda (`getSum` baris 61, `buildCountQuery` baris 92 dan 106) alih-alih satu query builder bersama.
  - `whereBetween('created_at', ...)` juga diulang pada keempat method yang sama (baris 62, 93, 100, 107).
  - `$range->previous()` dipanggil dua kali pada `getPreviousValue()` (baris 45-46), membuat objek `DateRange` baru dua kali untuk nilai yang semestinya sama.
- Teknik: Extract Method (satukan `getSum`/`getCount`/`buildCountQuery` menjadi `buildPeriodQuery()` + `getValueForPeriod()` yang dipakai bersama), Replace Magic Literal with Constant/Enum (`TABLE_ORDERS`/`TABLE_CUSTOMERS`, `OrderStatus::Cancelled`), Introduce Scope (`Order::notCancelled()` menggantikan literal `'cancelled'` di dua file), Replace Repeated Calculation with Variable (`$previousRange` dihitung sekali lalu dipakai ulang).
- File berubah: `app/Models/Order.php` (scope baru `notCancelled()` + docblock `@method`), `app/Services/StatsOverviewCalculator.php` (satukan query periode), `app/Filament/Widgets/StatsOverviewWidget.php` (pakai scope baru pada query chart, baris `buildTrendQuery()`).
- Tes: 95 lulus (265 assertion) pada seluruh suite setiap langkah; tes baru: `tests/Unit/StatsOverviewCalculatorTest.php` (6 test) dan `tests/Feature/StatsOverviewWidgetTest.php` (3 test). Ditulis dan dipastikan hijau di kode LAMA (commit `cde156a`) sebelum refactor dimulai, lalu tetap hijau setelah tiap langkah kecil (`8ee1983`, `508c49c`, `78b8926`).
- Sanity check: menonaktifkan sementara pemanggilan `notCancelled()` di `buildPeriodQuery()` membuat 3 tes (1 unit + 2 feature) merah seperti yang diharapkan; perubahan dikembalikan dan suite kembali 95 lulus.
- Bukti angka sebelum -> sesudah (`app/Services/StatsOverviewCalculator.php`, grep manual):
  - Literal `'cancelled'` di kode (bukan komentar SQL): 5 -> 0 (dipindah ke `OrderStatus::Cancelled->value` lewat scope `Order::notCancelled()`; sisa 1 kemunculan `'cancelled'` di file ini hanyalah komentar dokumentasi SQL).
  - Panggilan `withoutGlobalScopes()`: 3 -> 1.
  - Panggilan `whereBetween(...)`: 4 -> 1.
  - Panggilan `previous()`: 2 -> 1.
  - Jumlah method: 8 -> 5.
  - LOC: 132 -> 88.
- Catatan perilaku yang di-pin / risiko:
  - Order yang di-soft-delete tetap ikut dihitung pada statistik `orders` (jumlah order & revenue) karena query memakai `withoutGlobalScopes()`. Sebaliknya, customer yang di-soft-delete TIDAK ikut dihitung pada statistik `new_customers` karena query customers tidak memanggil `withoutGlobalScopes()`. Asimetri ini sudah ada sejak sebelum refactor dan dipertahankan apa adanya; dipin oleh `StatsOverviewCalculatorTest::test_order_count_excludes_cancelled_but_includes_soft_deleted`, `::test_customer_count_respects_soft_delete_scope_unlike_orders`, dan padanannya di `StatsOverviewWidgetTest`.
  - `DateRange::previous()` untuk rentang satu hari (seperti pada widget statistik) mundur **2 hari**, bukan 1 hari, karena `diffInDays()` membulatkan selisih `23:59:59.999999` menjadi 1 hari penuh sebelum ditambah 1 pada rumus `diffInDays()+1`. Perilaku ini dipin oleh `test_trend_comparison_reports_increase_when_current_exceeds_previous` dan `..._decrease_when_current_below_previous`; tidak diperbaiki pada aktivitas ini karena di luar instruksi refactor yang diberikan.
  - Nilai `$table` selain `'orders'`/`'customers'` jatuh ke fallback: dihitung sebagai `Order` tanpa filter `cancelled` (lewat percabangan `Order::query()->withoutGlobalScopes()` ternary di `buildPeriodQuery()`). Perilaku lama dipertahankan dan dipin oleh `test_unknown_table_falls_back_to_counting_orders_without_cancellation_filter`; jalur ini tampak sebagai kode defensif/tidak pernah dipanggil pemanggil saat ini (widget selalu memanggil dengan `'orders'` atau `'customers'`).
  - Ditemukan saat menulis tes karakterisasi (di luar dua file target aktivitas ini, pada `app/Services/DateRangeService.php`): `getCarbonInstancesFromDateString()` mengisi jam yang tidak disebut dalam string tanggal dengan jam SAAT request diproses (bukan 00:00:00/23:59:59). Dampaknya, saat filter dashboard mencakup tepat satu hari (`created_at` start = end), `$from` dan `$to` menjadi hampir sama persis sehingga rentang efektif menyempit menjadi satu instan waktu dan hampir tidak pernah cocok dengan data apa pun; untuk rentang multi-hari (mis. default "bulan ini") dampaknya lebih kecil, hanya memotong sedikit di tepi awal/akhir rentang sesuai jam saat ini. Ini bug fungsional yang berpotensi signifikan tetapi di luar cakupan `StatsOverviewCalculator`/`StatsOverviewWidget`; dicatat sesuai aturan "jangan diperbaiki diam-diam", tidak disentuh pada aktivitas ini. Tes karakterisasi widget menangani ini dengan membekukan waktu (`Carbon::setTestNow()`) agar tidak flaky.
