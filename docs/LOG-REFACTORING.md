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

### Aktivitas 4.c: pecah Large Class OrderForm (75f7fdb, 46f8ed0, b67c211)

- Smell: Large Class. `app/Filament/Resources/Orders/Components/OrderForm.php` (pada commit `e22b6a3`, sebelum aktivitas ini) berisi 474 baris dan 26 method statis yang menangani empat tanggung jawab sekaligus: field detail pesanan (`getNumberField` baris 108-117, `getCustomerField` 124-144, `getStatusField` 146-153, `getNotesField` 155-160), repeater item beserta aksi reset/format state/validasi (`getResetItemsAction` 162-187, `getItemsRepeater` 189-233, `itemsAreLocked` 238-241, `keepItemWithQuantity` 249-252, `validateItemsRepeater` 254-259, `validateInventoryAvailability` 261-266, `getProductIdField`..`getUnitPriceField` 268-327, `getItemsRepeaterExtraItemActions` 330-363, `formatItemsState`/`buildProductQuery`/`mapProductToItemUsingIndex` 369-413), repeater pembayaran (`getPaymentFormSchema` 415-432, `getPaymentMethodField`..`getPaymentReferenceField` 434-474), dan layout (`getSchema` 49-95).
- Teknik: Extract Class — tiga kelas baru di folder yang sama (`App\Filament\Resources\Orders\Components`):
  - `OrderDetailsForm` (field detail pesanan),
  - `OrderItemsRepeater` (repeater item + aksi reset/format state/validasi),
  - `OrderPaymentsRepeater` (repeater pembayaran).
  `OrderForm` kini hanya memegang layout (`getSchema()`) dan tiga method delegasi tipis untuk menjaga API publik yang dipakai pemanggil eksternal: `getDetailsFormSchema()`, `getItemsRepeater()`, `getResetItemsAction()` (dipanggil dari `OrderResource.php:52` dan `CreateOrder.php:49,56`). Ketiga kelas baru memegang logiknya sendiri (bukan Middle Man); hanya tiga method pada `OrderForm` yang sekadar meneruskan panggilan, dan itu disengaja untuk menjaga kontrak publik.
- File berubah/baru: `app/Filament/Resources/Orders/Components/OrderForm.php` (diperkecil), `OrderDetailsForm.php` (baru), `OrderItemsRepeater.php` (baru), `OrderPaymentsRepeater.php` (baru).
- Tes: 95 lulus (265 assertion) pada seluruh suite setiap langkah ekstraksi (satu kelas per commit: `75f7fdb`, `46f8ed0`, `b67c211`). Tidak ada tes baru ditambahkan — lihat catatan di bawah soal action `reset` yang diinvestigasi tapi diputuskan tidak diuji lewat Livewire karena rapuh/ambigu akibat temuan collision nama. Sanity check dilakukan dengan memeriksa suite penuh tetap hijau di setiap langkah kecil (tidak ada perubahan perilaku yang disengaja untuk dirusak-lalu-dikembalikan pada aktivitas ini, karena murni pemindahan kode/Extract Class).
- Bukti angka sebelum -> sesudah:
  - `OrderForm.php`: 474 baris / 26 method (pola `(public|protected) static function`) -> 84 baris / 4 method.
  - Total 4 file hasil pemisahan: 84 (OrderForm) + 86 (OrderDetailsForm) + 279 (OrderItemsRepeater) + 77 (OrderPaymentsRepeater) = 526 baris, 4+6+14+5 = 29 method. Kenaikan dari 26 ke 29 method murni karena 3 method publik (`getDetailsFormSchema`, `getItemsRepeater`, `getResetItemsAction`) kini ada dua kali: sekali sebagai delegasi tipis di `OrderForm` (wajib dipertahankan sebagai API publik) dan sekali sebagai implementasi nyata di kelas barunya.
  - `lizard app/Filament/Resources/Orders/Components -l php`: NLOC `OrderForm.php` sebelum 388, sesudah per-file 73 (OrderDetailsForm) / 67 (OrderForm) / 218 (OrderItemsRepeater) / 77 (OrderPaymentsRepeater). CCN tertinggi tetap pada `OrderForm::getSchema` (CCN 10, tidak berubah — logika layout-nya memang tidak disentuh aktivitas ini), tapi kini terisolasi di file 67-baris, bukan tenggelam di file 474-baris.
- Catatan perilaku yang di-pin / risiko:
  - Ditemukan saat menyelidiki cakupan tes untuk `getResetItemsAction()` (aksi "reset" pada header Section Items): `EditOrder::getHeaderActions()` (`app/Filament/Resources/Orders/Pages/EditOrder.php:19`) mendefinisikan action HALAMAN bernama `'reset'` sendiri (`fn () => $this->fillForm()`), nama yang **sama** dengan action `'reset'` milik `OrderForm`/`OrderItemsRepeater` yang terdaftar sebagai header action Section Items pada `OrderResource::form()`. Temuannya adalah **nama action ganda (duplikasi nama)**; dampaknya terhadap halaman Edit **tidak terbukti** — koreksi dari entri sebelumnya: klaim bahwa action reset-item "shadowed/tidak pernah tercapai" dicabut karena uji manual menunjukkan KEDUA action tetap berfungsi (dengan perilaku berbeda), bukan satu action yang sepenuhnya menggantikan yang lain seperti diklaim semula lewat probe otomatis. Di halaman Create, action ini tetap tidak terdaftar sama sekali karena `CreateOrder::getSteps()` memanggil `OrderForm::getDetailsFormSchema()`/`getItemsRepeater()` langsung, bukan `getSchema()` (yang menempelkan header action tersebut). Nama action ganda ini sudah ada sejak sebelum aktivitas ini (bukan diperkenalkan oleh Extract Class); tidak diperbaiki sesuai aturan "jangan diperbaiki diam-diam" — perilaku dipertahankan apa adanya karena kode closure-nya dipindah verbatim.
  - Karena temuan di atas, action per-item `resetQuantity` dan `openProduct` (pada `getExtraItemActions()`) serta action reset-item juga tidak diberi tes Livewire tersendiri (pengujian action Filament bersarang dalam repeater cukup rapuh dan langsung menabrak temuan collision nama). Keamanan pemindahannya bersandar pada: (a) kode closure dipindah verbatim tanpa diubah, dan (b) suite penuh (95 tes) tetap hijau di setiap langkah commit.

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

### Aktivitas 6: pindahkan logika siklus hidup Order ke OrderObserver (34e4d17, bd035bf)

- Smell: Inverted Dependency — model memanggil service langsung dari `Order::booted()` (`app/Models/Order.php:84-97` pada commit `5fc36cf`, sebelum aktivitas ini): `static::saving()` memanggil `OrderCalculationService::calculateTotalPrice()` (baris 86-88), `static::saved()` memanggil `InventoryService::adjustForOrderSaved()` (baris 90-92), `static::deleting()` memanggil `OrderCalculationService::handleOrderDeletion()` (baris 94-96). Logika siklus hidup tercampur dengan definisi model alih-alih berada di kelas pengamat (observer) sendiri.
- Teknik: Extract Class / Observer — buat `app/Observers/OrderObserver.php` dengan method `saving()`, `saved()`, `deleting()` yang memanggil service yang sama persis (urutan dan kondisi tidak diubah), didaftarkan pada `Order` lewat atribut `#[ObservedBy(OrderObserver::class)]`; `booted()` dihapus dari `Order.php`.
- File berubah: `app/Models/Order.php` (hapus `booted()`, tambah atribut `#[ObservedBy]`), `app/Observers/OrderObserver.php` (baru), `tests/Feature/OrderLifecycleEventsTest.php` (baru).
- Tes: 99 lulus (278 assertion) pada seluruh suite, baik sebelum maupun sesudah ekstraksi; tes baru: `OrderLifecycleEventsTest` (4 test) — ditulis dan dipastikan hijau di kode LAMA (commit `5fc36cf`) sebelum refactor, lalu tetap hijau setelah `booted()` dipindah ke Observer (`bd035bf`).
- Sanity check: menonaktifkan sementara isi `OrderObserver::deleting()` membuat tes "deleting an order also deletes its payments" merah seperti diharapkan (payment tidak ikut soft-deleted); perubahan dikembalikan dan suite kembali 99 lulus.
- Bukti angka sebelum -> sesudah (`app/Models/Order.php`):
  - LOC: 127 -> 113.
  - Jumlah method (pola `(public|protected|private) (static )?function`): 6 -> 5 (method `booted()` dihapus; tidak ada method lain yang berubah).
  - Isi `booted()`: 14 baris closure (`saving`/`saved`/`deleting`) -> 0 baris (dihapus seluruhnya, dipindah apa adanya ke `OrderObserver`).
- Catatan perilaku yang di-pin / risiko:
  - `saveQuietly()` (dipakai `MultiPaymentTest::createOrderWithTotalPrice()`) tetap melewati Observer sama seperti sebelumnya melewati closure `booted()`, karena keduanya memakai mekanisme event Eloquent yang sama — tidak ada perubahan perilaku pada jalur ini.
  - `OrderCalculationService::handleOrderDeletion()` menghapus `payments()` milik order, tetapi karena `Payment` juga memakai `SoftDeletes`, "terhapus" di sini berarti soft-delete, bukan hilang dari tabel `payments`. Perilaku ini sudah ada sejak sebelum aktivitas ini (bukan diperkenalkan oleh pemindahan ke Observer) dan dipin oleh `OrderLifecycleEventsTest::test_deleting_an_order_also_deletes_its_payments`.
  - Transisi status yang sama-sama mengonsumsi stok (Processing -> Completed) tidak memicu deduksi stok kedua kali, karena `InventoryService::handleStatusChange()` membandingkan `consumesStock()` status lama vs baru. Perilaku ini tidak diubah, hanya dipin ulang lewat `OrderLifecycleEventsTest::test_saved_deducts_stock_once_when_order_starts_consuming_and_restores_on_cancellation`.

### Aktivitas 7: hilangkan literal status yang tersisa pada LatestOrders dan OrderStatsCalculator (45d50a9, 298bed4, c5259d9)

- Smell: Magic String — literal status diketik ulang sebagai string lepas di dua tempat: `app/Filament/Widgets/LatestOrders.php:26` (`->where('status', '!=', 'cancelled')`, padahal scope `Order::notCancelled()` yang menyatukan literal ini sudah ada sejak Aktivitas 5) dan `app/Services/OrderStatsCalculator.php:23` (`SUM(CASE WHEN status IN ('new', 'processing') THEN 1 ELSE 0 END)` pada SQL mentah, bukan dari `OrderStatus::value`).
- Teknik: Introduce/Reuse Scope (`LatestOrders` memakai `Order::notCancelled()`), Replace Magic Literal with Binding (literal `'new'`/`'processing'` pada SQL mentah diganti binding `?` berisi `OrderStatus::New->value` dan `OrderStatus::Processing->value`, bukan interpolasi string langsung, agar aman dari SQL injection dan tetap satu sumber kebenaran dengan enum).
- File berubah: `app/Filament/Widgets/LatestOrders.php`, `app/Services/OrderStatsCalculator.php`.
- Tes: 101 lulus (284 assertion) pada seluruh suite di tiap langkah; tes baru: `tests/Unit/LatestOrdersQueryTest.php` (1 test, membangun `Table` widget langsung tanpa Livewire karena `Livewire::test()` gagal me-mount `TableWidget` murni di lingkungan test proyek ini — instance komponen kembali `null` tanpa exception) dan `tests/Unit/OrderStatsCalculatorTest.php` (1 test). Ditulis dan dipastikan hijau di kode LAMA (commit `45d50a9`) sebelum refactor, tetap hijau setelah tiap langkah (`298bed4`, `c5259d9`).
- Sanity check: menghapus `->notCancelled()` dari `LatestOrders` (order cancelled kembali muncul) dan menukar binding `OrderStatsCalculator` menjadi `[Completed, Cancelled]` secara bersamaan membuat kedua tes baru merah seperti diharapkan (`openOrders` 2 vs ekspektasi 3; order cancelled ikut muncul di query); perubahan dikembalikan dan suite kembali 101 lulus dengan `git status` bersih.
- Bukti angka sebelum -> sesudah (grep manual, `45d50a9` -> `c5259d9`):
  - `LatestOrders.php`: literal `'cancelled'` di kode (bukan komentar) 1 -> 0 (satu kemunculan tersisa hanyalah komentar dokumentasi SQL).
  - `OrderStatsCalculator.php`: literal `'new'`/`'processing'` di SQL mentah 2 -> 0 (diganti binding parameter).
- Catatan perilaku yang di-pin / risiko: tidak ada perubahan perilaku yang disengaja; kedua literal diganti satu-satu dengan nilai yang sama persis (scope dan enum yang sudah ada), tidak ada bug baru ditemukan pada aktivitas ini.

### Aktivitas 8: hilangkan Middle Man OrderForm dan literal tabel pada StatsOverviewWidget (fe02f3b, 5409ea3)

- Smell:
  - Middle Man — `OrderForm` (sebelum aktivitas ini, `app/Filament/Resources/Orders/Components/OrderForm.php:70-84`) memiliki tiga method (`getDetailsFormSchema()`, `getResetItemsAction()`, `getItemsRepeater()`) yang isinya cuma satu baris `return Kelas::method()`, meneruskan panggilan ke `OrderDetailsForm`/`OrderItemsRepeater` tanpa logika tambahan. Dipanggil dari dalam kelas sendiri (`getSchema()`, baris 28/32/35) maupun dari luar di `app/Filament/Resources/Orders/Pages/CreateOrder.php:49` dan `:56`.
  - Magic String — literal `'orders'`/`'customers'` diketik ulang lepas di `app/Filament/Widgets/StatsOverviewWidget.php:36,43,49` (argumen `$table` ke `createStats()`) dan pada ternary baris 164 (`$model === 'orders'`), padahal konstanta `StatsOverviewCalculator::TABLE_ORDERS`/`TABLE_CUSTOMERS` yang menyatukan nilai ini sudah ada di `app/Services/StatsOverviewCalculator.php:12,14`.
- Teknik:
  - Remove Middle Man — pemanggil (`CreateOrder.php:49,56` dan `OrderForm::getSchema()`) diubah memanggil `OrderDetailsForm::getSchema()` dan `OrderItemsRepeater::getRepeater()`/`::getResetAction()` langsung; tiga method delegasi di `OrderForm` dihapus.
  - Replace Magic Literal with Constant — literal `'orders'`/`'customers'` di `StatsOverviewWidget` diganti `StatsOverviewCalculator::TABLE_ORDERS`/`TABLE_CUSTOMERS`.
- File berubah: `app/Filament/Resources/Orders/Components/OrderForm.php`, `app/Filament/Resources/Orders/Pages/CreateOrder.php`, `app/Filament/Widgets/StatsOverviewWidget.php`.
- Tes: 101 lulus (284 assertion) pada seluruh suite sebelum dan setelah kedua langkah; tidak ada tes baru (instruksi eksplisit: jangan menambah tes yang mengunci method delegasi yang justru akan dihapus, dan jangan ubah tes untuk langkah b). Tes pelindung existing: `OrderFormTest` (langkah a) dan `StatsOverviewWidgetTest` (langkah b).
- Sanity check:
  - Langkah a: mengosongkan schema detail yang dipanggil `CreateOrder` (`Section::make()->schema([])` menggantikan `OrderDetailsForm::getSchema()`) membuat 2 test `OrderFormTest` merah seperti diharapkan (field `number` tidak ditemukan karena seluruh step "details" kosong, dan constraint NOT NULL `orders.number`/customer gagal saat `create()`); perubahan dikembalikan.
  - Langkah b: mengganti kondisi `$model === StatsOverviewCalculator::TABLE_ORDERS` dengan string yang tidak mungkin cocok (`'wrong-table-for-sanity-check'`) membuat 3 test `StatsOverviewWidgetTest` merah seperti diharapkan (query trend salah target: order dihitung lewat jalur `Trend::model(Customer::class)` sehingga SQL mencari kolom pada tabel `customers` yang tidak ada); perubahan dikembalikan.
  - Suite penuh kembali 101 lulus setelah kedua sanity check dikembalikan.
- Bukti angka sebelum -> sesudah (grep manual, commit `ed7b8d9` -> `5409ea3`):
  - `OrderForm.php`: jumlah method `public static function get...` (pola `public static function get`) 4 -> 1 (hanya `getSchema()` yang tersisa; tiga method delegasi dihapus).
  - `StatsOverviewWidget.php`: literal `'orders'`/`'customers'` di kode (pola `'orders'\|'customers'`) 4 -> 0.
- Catatan perilaku yang di-pin / risiko: tidak ada perubahan perilaku yang disengaja; kedua langkah murni memindahkan/menyatukan rujukan ke nilai dan kelas yang sama persis, tidak ada bug baru ditemukan pada aktivitas ini.
- Keputusan tidak dikerjakan (rekomendasi):
  - Enum penuh untuk `$table` pada `StatsOverviewCalculator`/`StatsOverviewWidget` (mis. `enum StatsTable: string { case Orders = 'orders'; case Customers = 'customers'; }` menggantikan konstanta string `TABLE_ORDERS`/`TABLE_CUSTOMERS`) tidak dikerjakan karena jalur `$table` di luar dua nilai ini (fallback "hitung sebagai order tanpa filter cancelled") sudah di-pin tes karakterisasi (`StatsOverviewCalculatorTest::test_unknown_table_falls_back_to_counting_orders_without_cancellation_filter`, dicatat di Aktivitas 5); enum penuh akan menutup jalur fallback itu (nilai di luar enum mustahil diteruskan) dan mengubah perilaku yang sudah sengaja dipertahankan, bukan sekadar refactoring struktural.
  - Relasi `Order::payment()` (singular, bentuk lama sebelum model multi-payment) tidak dihapus walau tampak sebagai dead code di jalur produksi saat ini, karena masih dipakai dan di-pin eksplisit oleh `tests/Feature/MultiPaymentTest.php:181` (`$order->payment->id`, komentar "Should work with both old payment() and new payments() relationships"). Menghapusnya butuh keputusan terpisah (apakah kompatibilitas mundur relasi lama ini masih perlu dipertahankan), bukan sekadar refactoring.
  - Duplikasi menurut `jscpd` (82 klon terdeteksi, 11,98%) tidak digarap lebih jauh pada aktivitas ini: sisa klon setelah Aktivitas 1-7 adalah boilerplate struktural Filament (pola `Section::make()->schema([...])`, `TextInput::make('...')->required()`, dsb. yang berulang di berbagai Resource/Widget karena memang bentuk wajar API Filament) bukan logika bisnis yang bisa disatukan tanpa menambah abstraksi/coupling baru yang tidak diminta.
  - Inkonsistensi fallback antara `StatsOverviewCalculator` (fallback ke `Order::query()->withoutGlobalScopes()` tanpa filter cancelled untuk `$table` tak dikenal, lihat catatan Aktivitas 5) dan `StatsOverviewWidget::buildTrendQuery()` (fallback ke `Trend::model(Customer::class)` untuk `$model` apa pun selain `'orders'`/sekarang `TABLE_ORDERS`) tidak diselaraskan: kedua fallback punya nilai default yang BERBEDA (order vs customer) untuk kasus "bukan orders". Menyelaraskannya adalah perubahan perilaku (bukan refactoring) karena saat ini tidak ada tes yang menjangkau widget dengan `$table` tak dikenal — perlu keputusan eksplisit dari pengembang dulu, dicatat di sini sesuai aturan "jangan diperbaiki diam-diam".
